<?php

namespace App\Services;

use App\Models\DoNotText;
use App\Models\ExclusivePageLead;
use App\Models\ExclusiveRemovedLead;
use App\Models\ExclusiveReservedLead;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Free buddy accounts (config exclusive_leads.shared_buddies.accounts, e.g. FRANCIS GONZALES): FSD accounts no single CRA
 * has. Their customers are dealt out evenly to the active exclusive CRAs and set aside for that CRA (ExclusivePageLead,
 * page id "buddy:<account>"), whose list takes them through the daily share of set-aside leads (ExclusiveLeads::SHARED).
 *
 * A customer is dealt out when the free buddy sold their latest order, on a CRA page, no CRA account ever sold to them, no
 * CRA claimed them and they aren't anyone's High AOV / VIP, they haven't opted out, and none of their leads is with a CRA
 * (on a list, held, set aside or taken off a list): those stay where they are. Only their open leads in the pool are set
 * aside, never one a CRA has. Customers are dealt newest delivery first, each to the CRA with the fewest so far, so the
 * shares stay even (and each gets the same mix of fresh ones). A customer already dealt keeps their CRA for new leads.
 */
class SharedBuddySplit
{
    /** Customers read at a time. */
    private const CHUNK = 250;

    public function __construct(
        private ExclusiveLeads $exclusive,
        private ExclusiveFsaCustomers $buddies,
        private CustomerOwners $owners,
        private HighValueCustomers $highValue,
    ) {}

    /**
     * Free buddy account names, upper-cased.
     *
     * @return list<string>
     */
    public static function accounts(): array
    {
        return collect((array) config('exclusive_leads.shared_buddies.accounts', []))
            ->map(fn (string $name) => mb_strtoupper(trim($name)))->filter()->unique()->values()->all();
    }

    /**
     * What a split would set aside now, without writing anything.
     *
     * @return array{
     *     cras: Collection<int, User>,
     *     deal: array<int, array{cra: int, page_id: string}>,
     *     before: array<int, int>,
     *     dealt: array<int, int>,
     *     added_to_earlier: int,
     *     skipped: array{with_a_cra: int, high_value_or_claimed: int, opted_out: int, reordered: int, no_open_lead: int}
     * }
     */
    public function plan(CarbonImmutable $day): array
    {
        $cras = $this->exclusive->cras()->filter(fn (User $cra) => $cra->isExclusiveOn($day))->sortBy('id')->values();
        $plan = ['cras' => $cras, 'deal' => [], 'before' => [], 'dealt' => [], 'added_to_earlier' => 0,
            'skipped' => ['with_a_cra' => 0, 'high_value_or_claimed' => 0, 'opted_out' => 0, 'reordered' => 0, 'no_open_lead' => 0]];
        $accounts = self::accounts();
        if ($cras->isEmpty() || $accounts === []) {
            return $plan;
        }

        $customers = $this->freeBuddyCustomers($accounts);

        // Earlier splits: each dealt customer's CRA, and how many customers each CRA has.
        $earlier = ExclusivePageLead::where('page_id', 'like', ExclusiveLeads::SHARED_PREFIX.'%')->pluck('user_id', 'lead_id')->all();
        $earlierCra = [];
        foreach (array_chunk(array_keys($earlier), 1000) as $ids) {
            foreach (Lead::whereIn('id', $ids)->get(['id', 'phone_number']) as $lead) {
                $earlierCra[LeadGenerator::normalizePhone((string) $lead->phone_number)] = (int) $earlier[$lead->id];
            }
        }
        $perCra = array_count_values($earlierCra);
        $counts = $cras->mapWithKeys(fn (User $cra) => [$cra->id => $perCra[$cra->id] ?? 0])->all();
        $plan['before'] = $counts;

        $held = ExclusiveReservedLead::pluck('lead_id')->flip()->all();
        $setAside = ExclusivePageLead::pluck('page_id', 'lead_id')->all();
        $removed = ExclusiveRemovedLead::pluck('lead_id')->flip()->all();
        $toDeal = [];

        foreach (array_chunk(array_keys($customers), self::CHUNK) as $phones) {
            $phones = array_map('strval', $phones);
            $claimed = $this->owners->claimed($phones);
            $highValue = rescue(fn () => $this->highValue->crasFor($phones), [], false);
            $optedOut = DoNotText::whereIn('phone_key', $phones)->pluck('phone_key')->flip()->all();
            $formats = collect($phones)->flatMap(fn (string $key) => [$key, '0'.$key, '63'.$key, '+63'.$key])->all();
            $leadsOf = Lead::whereIn('phone_number', $formats)
                ->get(['id', 'phone_number', 'assigned_to', 'status', 'contact_date', 'processed_at', 'delivered_date', 'listed_on', 'order_id'])
                ->groupBy(fn (Lead $lead) => LeadGenerator::normalizePhone((string) $lead->phone_number));

            foreach ($phones as $phone) {
                $leads = $leadsOf[$phone] ?? collect();
                $dealtTo = $earlierCra[$phone] ?? null;
                $dealtTo = $dealtTo !== null && isset($counts[$dealtTo]) ? $dealtTo : null;
                $isOurs = fn (Lead $lead) => isset($setAside[$lead->id]) && str_starts_with((string) $setAside[$lead->id], ExclusiveLeads::SHARED_PREFIX);

                // Any lead another CRA has (or had taken off them): the customer stays out, all of their leads where they
                // are. A customer dealt earlier keeps their CRA, whose list may have their earlier leads.
                $withCra = $leads->contains(fn (Lead $lead) => ($lead->assigned_to !== null && $lead->assigned_to !== $dealtTo)
                    || isset($held[$lead->id]) || isset($removed[$lead->id]) || (isset($setAside[$lead->id]) && ! $isOurs($lead)));
                if ($withCra) {
                    $plan['skipped']['with_a_cra']++;

                    continue;
                }
                if (isset($claimed[$phone]) || isset($highValue[$phone])) {
                    $plan['skipped']['high_value_or_claimed']++;

                    continue;
                }
                if (isset($optedOut[$phone])) {
                    $plan['skipped']['opted_out']++;

                    continue;
                }

                // Open leads in the pool: nobody's, never worked, not a POS sale, not held, set aside or taken off a list.
                $open = $leads->filter(fn (Lead $lead) => $lead->assigned_to === null && $lead->status === null && $lead->contact_date === null
                    && $lead->processed_at === null && ! str_starts_with((string) $lead->order_id, Lead::POS_PREFIX)
                    && ! isset($held[$lead->id]) && ! isset($setAside[$lead->id]) && ! isset($removed[$lead->id]));
                if ($open->isEmpty()) {
                    $plan['skipped']['no_open_lead']++;

                    continue;
                }

                $toDeal[$phone] = ['leads' => $open, 'account' => $customers[$phone], 'cra' => $dealtTo];
            }
        }

        // Customers who bought again since a lead's delivery leave it out (as every list does).
        $openLeads = collect($toDeal)->flatMap(fn (array $customer) => $customer['leads'])->values();
        $stillDue = app(BacklogFill::class)->withoutReordered($openLeads, fn (Lead $lead) => LeadGenerator::normalizePhone((string) $lead->phone_number))
            ->pluck('id')->flip()->all();

        $newCustomers = [];
        foreach ($toDeal as $phone => $customer) {
            $leads = $customer['leads']->filter(fn (Lead $lead) => isset($stillDue[$lead->id]));
            if ($leads->isEmpty()) {
                $plan['skipped']['reordered']++;
                unset($toDeal[$phone]);

                continue;
            }
            $toDeal[$phone]['leads'] = $leads;
            if ($customer['cra'] === null) {
                $newCustomers[$phone] = (string) $leads->max(fn (Lead $lead) => $lead->delivered_date?->toDateString());
            }
        }

        // Newest delivery first, each to the CRA with the fewest customers (the lowest id on a tie).
        uksort($newCustomers, fn ($a, $b) => [$newCustomers[$b], (string) $a] <=> [$newCustomers[$a], (string) $b]);
        $dealt = array_fill_keys(array_keys($counts), 0);
        foreach (array_keys($newCustomers) as $phone) {
            $cra = collect($counts)->sortBy(fn (int $n, int $id) => [$n, $id])->keys()->first();
            $counts[$cra]++;
            $dealt[$cra]++;
            $toDeal[$phone]['cra'] = $cra;
        }

        foreach ($toDeal as $phone => $customer) {
            if (! isset($newCustomers[$phone])) {
                $plan['added_to_earlier']++;
            }
            foreach ($customer['leads'] as $lead) {
                $plan['deal'][$lead->id] = ['cra' => (int) $customer['cra'], 'page_id' => ExclusiveLeads::SHARED_PREFIX.$customer['account']];
            }
        }
        $plan['dealt'] = $dealt;

        return $plan;
    }

    /**
     * Set the planned leads aside for their CRAs. A lead set aside meanwhile is skipped, so running it again adds nothing twice.
     *
     * @param  array<int, array{cra: int, page_id: string}>  $deal  from plan()
     * @return int leads set aside
     */
    public function apply(array $deal): int
    {
        $now = now();
        $added = 0;

        foreach (array_chunk($deal, 500, true) as $chunk) {
            $added += DB::table('exclusive_page_leads')->insertOrIgnore(collect($chunk)->map(fn (array $row, int $leadId) => [
                'lead_id' => $leadId, 'user_id' => $row['cra'], 'page_id' => $row['page_id'], 'created_at' => $now, 'updated_at' => $now,
            ])->values()->all());
        }

        Log::info('Free buddy customers set aside for the CRAs', ['leads' => $added]);

        return $added;
    }

    /**
     * Customers whose latest counted order a free buddy sold on a CRA page, that no CRA account ever sold to.
     *
     * @param  list<string>  $accounts
     * @return array<string, string> phone key => the free buddy's account
     */
    private function freeBuddyCustomers(array $accounts): array
    {
        $phones = PancakeOrder::counted()->whereNotNull('phone_key')->whereIn(DB::raw('upper(seller_name)'), $accounts)
            ->distinct()->pluck('phone_key')->map(fn ($key) => (string) $key)->all();
        $crdAccounts = PancakeOrder::crdAccounts();
        $isCraPage = $this->buddies->craPageMatcher();
        $customers = [];

        foreach (array_chunk($phones, 1000) as $chunk) {
            $latest = [];
            $soldByCrd = [];
            foreach (PancakeOrder::counted()->whereIn('phone_key', $chunk)->toBase()->get(['id', 'phone_key', 'seller_name', 'ordered_on', 'page_id', 'page_name']) as $order) {
                $phone = (string) $order->phone_key;
                if (PancakeOrder::isCrdAccount($order->seller_name, $crdAccounts)) {
                    $soldByCrd[$phone] = true;
                }
                $when = [(string) $order->ordered_on, (int) $order->id];
                if (! isset($latest[$phone]) || $when > $latest[$phone][0]) {
                    $latest[$phone] = [$when, mb_strtoupper(trim((string) $order->seller_name)), $isCraPage($order->page_id, $order->page_name)];
                }
            }

            foreach ($latest as $phone => [, $seller, $onCraPage]) {
                if (! isset($soldByCrd[$phone]) && $onCraPage && in_array($seller, $accounts, true)) {
                    $customers[(string) $phone] = $seller;
                }
            }
        }

        return $customers;
    }
}
