<?php

namespace App\Services;

use App\Models\CallRecording;
use App\Models\CustomerLink;
use App\Models\DeliveredOrder;
use App\Models\DoNotText;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\SmsPromo;
use App\Models\SmsReply;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Support\NicheRules;
use App\Support\SmsAiFlowSettings;
use App\Support\SmsHoldout;
use App\Support\SmsSettings;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Who gets a restock text on a reminder day, and what it says. The texts are the CRAs' own tracker lists: on a real day,
 * every lead on each CRA's Segmentation Tracker or Exclusive Lead Tracker list for its lead day (WorkingDate), one text a
 * customer, from the CRA whose list it is, so a text can take the place of a call. A lead is texted once; customers who
 * reordered the product since or opted out are skipped. Texts not sent on their day (the phone's daily cap, no phone
 * yet, sending off) carry over to the next days until they go out.
 */
class RestockReminders
{
    /** The error of a text cancelled because the customer is on the do-not-text list. */
    public const OPTED_OUT = 'Opted out';

    /** Why a list text is skipped when its customer is on no CRA's tracker list. */
    public const NOT_ON_A_LIST = 'Not on a list any more';

    /** How far back a reorder of the product is looked for. */
    private const LOOKBACK_DAYS = 400;

    /** A recorded call this long or longer means the CRA talked to the customer. */
    public const TALK_SECONDS = 10;

    /** @var Collection<int, SmsTemplate>|null */
    private ?Collection $templates = null;

    /** @var array<string, Collection<int, SmsPromo>> CRA:product => promos in effect */
    private array $promos = [];

    public function __construct(private ProductCatalog $catalog) {}

    /**
     * Saves $remindOn's reminders: one per customer (merged numbers once) on a CRA's tracker list for $remindOn's lead day,
     * for that CRA, covering their leads on it. A lead already in an earlier text (or left out by the CRA) isn't texted
     * again, nor a product reordered (same product delivered or ordered after the lead's delivery); earlier days' texts
     * still to send are combined into today's, so a customer gets one text (unticked when the CRA unticked the earlier one or it failed:
     * they say when it goes). Ones already left out, queued or sent stay as
     * they are; a pending one whose customer has since reordered, opted out or was already texted is skipped.
     *
     * With $craIds, only those CRAs' lists: after the backlog fill topped them up (BacklogFill), so the customers it added
     * are on the text list too.
     *
     * Every CRA's list is built one CRA at a time, so only one list's leads are in memory at once: all of them together
     * (13,000+ with the carried-over leftovers) ran past PHP's memory limit and no list texts were saved from Dec 9.
     *
     * @param  list<int>|null  $craIds
     * @return array{due: int, skipped: int}
     */
    public function build(CarbonImmutable $remindOn, ?array $craIds = null): array
    {
        if ($craIds !== null) {
            $built = $this->buildLists($remindOn, $craIds);
            $this->skipOffTheLists($remindOn, $built['saved'], $craIds);

            return ['due' => $built['due'], 'skipped' => $built['skipped']];
        }

        $due = 0;
        $skipped = 0;
        $saved = [];
        foreach (LeadGenerator::cras()->pluck('id') as $craId) {
            $built = $this->buildLists($remindOn, [(int) $craId], builtNow: array_flip($saved));
            $due += $built['due'];
            $skipped += $built['skipped'];
            $saved = [...$saved, ...$built['saved']];
            unset($built);
        }

        $this->skipOffTheLists($remindOn, $saved, null);
        $this->refreshCarriedOver($remindOn, $saved);

        return ['due' => $due, 'skipped' => $skipped];
    }

    /**
     * build() for these CRAs' lists. A customer whose text for the day belongs to another CRA keeps it: with $builtNow
     * (the main numbers whole-day builds already saved this run) only when it was saved this run, so a text from an
     * earlier run still moves to the CRA whose list the customer is on now.
     *
     * @param  list<int>  $craIds
     * @param  array<string, int>|null  $builtNow  main number => anything; null when only $craIds' lists are built
     * @return array{due: int, skipped: int, saved: list<string>}
     */
    private function buildLists(CarbonImmutable $remindOn, array $craIds, ?array $builtNow = null): array
    {
        $leads = $this->listedLeads(WorkingDate::leadDayFor($remindOn), $craIds)
            ->filter(fn (Lead $lead) => self::isMobile(LeadGenerator::normalizePhone((string) $lead->phone_number)));

        // One customer per main number (Customer Database merge).
        $phoneOf = $leads->mapWithKeys(fn (Lead $lead) => [$lead->id => LeadGenerator::normalizePhone((string) $lead->phone_number)]);
        $primaryOf = $this->primaries($phoneOf->unique()->values()->all());
        $customers = $leads->groupBy(fn (Lead $lead) => $primaryOf[$phoneOf[$lead->id]])->all();
        $members = $this->members(array_map('strval', array_keys($customers)));

        $allNumbers = array_values(array_unique(array_merge(...array_values($members ?: [[]]))));
        $since = $remindOn->subDays(self::LOOKBACK_DAYS);
        $orderedSince = $this->lastPancakeOrder($allNumbers, $since);
        $deliveredSince = $this->latestDeliveries($allNumbers, $since);
        $optedOut = DoNotText::whereIn('phone_key', $allNumbers)->pluck('phone_key')->flip();
        $types = $this->customerTypes(array_map('strval', array_keys($customers)), $members, $this->deliveryCounts($allNumbers));
        [$textedOn, $carried] = $this->earlierTexts(array_map('strval', array_keys($customers)), $remindOn);

        $saved = [];
        $skipped = 0;
        foreach ($customers as $primary => $customerLeads) {
            $primary = (string) $primary;
            $numbers = $members[$primary] ?? [$primary];
            $productOf = fn (Lead $lead) => $this->catalog->match((string) $lead->product_name, $lead->delivered_date?->toDateString());
            // A lead's product counts as restocked when the same product was delivered or ordered (Pancake POS, not
            // canceled) after the lead's delivery; another product doesn't count.
            $stillDue = $customerLeads->reject(function (Lead $lead) use ($numbers, $productOf, $orderedSince, $deliveredSince) {
                $product = $productOf($lead);
                $delivered = $lead->delivered_date?->toDateString() ?? '';

                return $product && collect($numbers)->contains(fn (string $number) => ($deliveredSince[$number][$product->id] ?? '') > $delivered
                    || ($orderedSince[$number][$product->id] ?? '') > $delivered);
            });
            $toText = $stillDue->reject(fn (Lead $lead) => isset($textedOn[$lead->id]));
            $opted = collect($numbers)->contains(fn (string $number) => isset($optedOut[$number]));
            $first = $customerLeads->sortByDesc('delivered_date')->first();

            $reason = match (true) {
                $opted => self::OPTED_OUT,
                $stillDue->isEmpty() => 'Already reordered',
                $toText->isEmpty() => 'Already texted on '.CarbonImmutable::parse($textedOn[$stillDue->first()->id])->format('M j'),
                default => null,
            };

            $forLeads = $reason ? $customerLeads : $toText;
            $covers = $forLeads->map(fn (Lead $lead) => ['product_id' => $productOf($lead)?->id, 'name' => $productOf($lead)?->name ?? (string) $lead->product_name,
                'run_out_on' => $lead->est_out_of_stock_date->toDateString()])->sortBy('run_out_on')->unique('name')->values();
            $leadIds = $forLeads->pluck('id')->all();
            if (! $reason) {
                foreach ($carried[$primary] ?? [] as $earlier) {
                    $covers = $covers->concat($earlier->coveredItems());
                    $leadIds = [...$leadIds, ...($earlier->lead_ids ?? [])];
                }
                $covers = $covers->sortBy('run_out_on')->unique('name')->values();
            }

            $attributes = [
                'phone_number' => $first->phone_number,
                'customer_name' => $first->customer_name,
                'product_id' => $covers->first()['product_id'],
                'products' => $covers->pluck('name')->implode(' + '),
                'covers' => $covers->all(),
                'lead_ids' => array_values(array_unique($leadIds)),
                'customer_type' => $types[$primary],
                'run_out_on' => $covers->min('run_out_on'),
                // The CRA whose list the customer is on.
                'user_id' => $first->assigned_to,
            ];
            $reminder = RestockReminder::where('phone_key', $primary)->whereDate('remind_on', $remindOn->toDateString())->first();
            $skipped += $reason ? 1 : 0;
            $saved[] = $primary;

            $unticked = ! $reason && collect($carried[$primary] ?? [])->contains(fn (RestockReminder $earlier) => $earlier->isHeld());
            // A customer also on the list of a CRA not built now keeps that CRA's text.
            if ($reminder && ! in_array($reminder->user_id, $craIds, true) && ($builtNow === null || isset($builtNow[$primary]))) {
                continue;
            }

            $status = match (true) {
                $reason !== null => ['status' => RestockReminder::SKIPPED, 'error' => $reason],
                $unticked => ['status' => RestockReminder::EXCLUDED, 'excluded_reason' => RestockReminder::UNTICKED, 'error' => null],
                // The comparison group (SmsHoldout): no text, so their orders show what the texts bring in.
                SmsHoldout::holds($primary, $remindOn) => ['status' => RestockReminder::SKIPPED, 'error' => SmsHoldout::REASON],
                default => ['status' => RestockReminder::PENDING, 'error' => null],
            };

            if (! $reminder) {
                RestockReminder::create([...$attributes, ...$status, 'phone_key' => $primary, 'remind_on' => $remindOn->toDateString()]);
            } elseif (in_array($reminder->status, [RestockReminder::PENDING, RestockReminder::SKIPPED], true)) {
                // A follow-up due the same day becomes this text, keeping its products and its place in the follow-ups.
                if ($reminder->isFollowUp() && $reminder->status === RestockReminder::PENDING) {
                    $attributes['covers'] = collect($attributes['covers'])->concat($reminder->coveredItems())->sortBy('run_out_on')->unique('name')->values()->all();
                    $attributes['products'] = collect($attributes['covers'])->pluck('name')->implode(' + ');
                    $attributes['lead_ids'] = array_values(array_unique([...$attributes['lead_ids'], ...($reminder->lead_ids ?? [])]));
                }
                // On the day's own list: an ordinary text, no longer one back from the backlog.
                $reminder->update([...$attributes, ...$status, 'kind' => RestockReminder::REMINDER, 'recycled_from_id' => null, 'recycle_number' => 0]);
            }

            if (! $reason) {
                RestockReminder::whereIn('id', collect($carried[$primary] ?? [])->pluck('id'))
                    ->update(['status' => RestockReminder::SKIPPED, 'error' => 'Combined into the '.$remindOn->format('M j').' text']);
            }
        }

        return ['due' => count($customers) - $skipped, 'skipped' => $skipped, 'saved' => $saved];
    }

    /**
     * Pending reminders no longer on a list (e.g. the lead moved to another day or was taken off) are skipped; with
     * $craIds, only those CRAs'.
     *
     * @param  list<string>  $saved  main numbers on the lists just built
     * @param  list<int>|null  $craIds
     */
    private function skipOffTheLists(CarbonImmutable $remindOn, array $saved, ?array $craIds): void
    {
        RestockReminder::whereDate('remind_on', $remindOn->toDateString())->where('status', RestockReminder::PENDING)
            ->where('kind', RestockReminder::REMINDER)->whereNotIn('phone_key', $saved ?: [''])
            ->when($craIds !== null, fn (Builder $query) => $query->whereIn('user_id', $craIds))
            ->update(['status' => RestockReminder::SKIPPED, 'error' => self::NOT_ON_A_LIST]);
    }

    /**
     * The SMS badge of each tracker row: its text's latest state (to be texted, sending, texted on a day, failed) or the
     * customer's reply (YES, or STOP until they're allowed texts again). Rows with no text are left out.
     *
     * @param  iterable<Lead>  $leads
     * @return array<int, array{label: string, classes: string, title: string, state: string, short: string, reminder_id: int, phone_key: string, cra_id: ?int, ticked: bool, changeable: bool}> lead id => badge
     */
    public function badgesFor(iterable $leads): array
    {
        $leads = collect($leads);
        if ($leads->isEmpty()) {
            return [];
        }

        $primaries = array_values(array_unique($this->primaries($leads->map(fn (Lead $lead) => LeadGenerator::normalizePhone((string) $lead->phone_number))->unique()->values()->all())));
        $wanted = $leads->pluck('id')->flip();
        $optedOut = DoNotText::whereIn('phone_key', $primaries)->pluck('reason', 'phone_key');
        $texts = RestockReminder::whereIn('phone_key', $primaries)->whereNotNull('lead_ids')
            ->where(fn ($q) => $q->whereIn('status', [RestockReminder::PENDING, RestockReminder::QUEUED, RestockReminder::SENT, RestockReminder::FAILED, RestockReminder::EXCLUDED])
                ->orWhere(fn ($q) => $q->where('status', RestockReminder::SKIPPED)->where('error', self::OPTED_OUT)->whereIn('phone_key', $optedOut->keys())))
            ->orderBy('remind_on')->orderBy('id')->get(['id', 'lead_ids', 'status', 'sent_at', 'phone_key', 'user_id']);
        // A YES wins over any other reply to the same text.
        $replies = SmsReply::whereIn('restock_reminder_id', $texts->modelKeys())->where('kind', '!=', SmsReply::STOP)
            ->orderByRaw('case when kind = ? then 0 else 1 end', [SmsReply::YES])->get(['restock_reminder_id', 'kind'])
            ->unique('restock_reminder_id')->pluck('kind', 'restock_reminder_id');
        $tz = config('segmentation.timezone');

        $badges = [];
        foreach ($texts as $text) {
            // [label, classes, title, state, short label for the tracker's pill]
            $badge = match (true) {
                isset($optedOut[$text->phone_key]) => [str_starts_with((string) $optedOut[$text->phone_key], 'Replied') ? 'Replied STOP' : 'Asked not to be texted',
                    'bg-[#fde0e0] text-[#a3271f]', 'Gets no texts until ticked again in their conversation or Today\'s texts', 'stop', 'STOP'],
                ($replies[$text->id] ?? null) === SmsReply::YES => ['Replied YES', 'bg-[#d4edbc] text-[#11734b]', 'Replied YES to the text: wants to reorder', 'yes', 'YES'],
                isset($replies[$text->id]) => ['Replied', 'bg-[#fff4cc] text-[#5c4100]', 'Replied to the text: answer them in the conversation', 'replied', 'Replied'],
                $text->status === RestockReminder::SENT => ['Texted '.$text->sent_at?->timezone($tz)->format('M j'), 'bg-[#dde9f7] text-[#1a4f8c]', 'Texted '.$text->sent_at?->timezone($tz)->format('M j, g:i A').', no reply yet', 'sent', 'Sent'],
                $text->status === RestockReminder::FAILED => ['Text failed', 'bg-[#fde0e0] text-[#a3271f]', 'The text didn\'t go out', 'failed', 'Failed'],
                $text->status === RestockReminder::QUEUED => ['Sending text', 'bg-[#fbeccd] text-[#7a4d00]', 'Queued on the CRA\'s phone', 'sending', 'Sending'],
                $text->status === RestockReminder::EXCLUDED => ['Left out', 'bg-[#e6e6e6] text-[#3d3d3d]', 'Left out of the text; stays on the call list', 'unticked', 'Unticked'],
                default => ['To be texted', 'bg-[#fbeccd] text-[#7a4d00]', 'On SMS Reminders, not sent yet', 'to-text', 'To text'],
            };
            foreach ($text->lead_ids ?? [] as $leadId) {
                if (isset($wanted[$leadId])) {
                    $badges[$leadId] = [
                        'label' => $badge[0], 'classes' => $badge[1], 'title' => $badge[2], 'state' => $badge[3], 'short' => $badge[4],
                        'reminder_id' => $text->id, 'phone_key' => $text->phone_key, 'cra_id' => $text->user_id,
                        // Ticked = goes out (or went); changeable = the CRA can still tick or untick it.
                        'ticked' => in_array($text->status, [RestockReminder::PENDING, RestockReminder::QUEUED, RestockReminder::SENT], true),
                        'changeable' => in_array($text->status, [RestockReminder::PENDING, RestockReminder::QUEUED, RestockReminder::EXCLUDED, RestockReminder::FAILED], true),
                    ];
                }
            }
        }

        return $badges;
    }

    /**
     * Undo a STOP (or "Asked not to be texted"): the customer may be texted again. Their texts it cancelled that are for
     * today or later, or were cancelled today, go back on the list unless one of their products was reordered since.
     *
     * @return int texts back on the list
     */
    public function allowAgain(string $phoneKey, User $by): int
    {
        $today = WorkingDate::realToday();
        $numbers = $this->members([$phoneKey])[$phoneKey] ?? [$phoneKey];
        DoNotText::whereIn('phone_key', array_unique([$phoneKey, ...$numbers]))->delete();

        $texts = RestockReminder::where('phone_key', $phoneKey)
            ->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('status', RestockReminder::SKIPPED)->where('error', self::OPTED_OUT))
                ->orWhere(fn (Builder $q) => $q->where('status', RestockReminder::EXCLUDED)->where('excluded_reason', RestockReminder::ASKED_NOT_TO_BE_TEXTED)))
            ->where(fn (Builder $q) => $q->whereDate('remind_on', '>=', $today->toDateString())
                ->orWhere('updated_at', '>=', CarbonImmutable::parse($today->toDateString(), config('segmentation.timezone'))->utc()))
            ->get();

        return $this->restore($texts, $numbers, $by);
    }

    /**
     * Undo Mark reordered: the follow-ups and texts it cancelled that are for today or later, or were cancelled today, go
     * back on the list, and the customer is back on No response if it took them off.
     *
     * @return int texts back on the list
     */
    public function undoReordered(RestockReminder $latest, User $by): int
    {
        $today = WorkingDate::realToday();
        $phoneKey = $latest->phone_key;
        $markedAt = CarbonImmutable::parse($latest->reordered_at);
        $latest->update(['reordered_at' => null]);
        RestockReminder::where('phone_key', $phoneKey)->whereNotNull('no_response_at')
            ->whereBetween('resolved_at', [$markedAt, $markedAt->addMinute()])->update(['resolved_at' => null]);

        $numbers = $this->members([$phoneKey])[$phoneKey] ?? [$phoneKey];
        if (DoNotText::whereIn('phone_key', [$phoneKey, ...$numbers])->exists()) {
            return 0;
        }

        $texts = RestockReminder::where('phone_key', $phoneKey)->where('status', RestockReminder::SKIPPED)->where('error', RestockReminder::MARKED_REORDERED)
            ->where('updated_at', '>=', $markedAt)
            ->where(fn (Builder $q) => $q->whereDate('remind_on', '>=', $today->toDateString())
                ->orWhere('updated_at', '>=', CarbonImmutable::parse($today->toDateString(), config('segmentation.timezone'))->utc()))
            ->get();

        return $this->restore($texts, $numbers, $by);
    }

    /**
     * Put cancelled texts back on the list, except those whose product was reordered since.
     *
     * @param  Collection<int, RestockReminder>  $texts
     * @param  list<string>  $numbers  the customer's numbers
     */
    private function restore(Collection $texts, array $numbers, User $by): int
    {
        if ($texts->isEmpty()) {
            return 0;
        }

        $since = WorkingDate::realToday()->subDays(self::LOOKBACK_DAYS);
        $ordered = $this->lastPancakeOrder($numbers, $since);
        $delivered = $this->latestDeliveries($numbers, $since);
        $deliveredOn = Lead::whereIn('id', $texts->flatMap(fn (RestockReminder $text) => $text->lead_ids ?? [])->unique())->pluck('delivered_date', 'id');
        $restored = 0;

        foreach ($texts as $text) {
            // A list text: after its leads' deliveries; a follow-up: from the text it follows.
            $after = $text->isFollowUp()
                ? $text->remind_on->subDays(RestockReminder::followUpGap($text->follow_up_number) + 1)->toDateString()
                : (string) collect($text->lead_ids ?? [])->map(fn (int $id) => $deliveredOn[$id] ?? null)->filter()->max()?->toDateString();
            $products = collect($text->coveredItems())->pluck('product_id')->filter();
            $reordered = $after !== '' && collect($numbers)->contains(fn (string $number) => $products->contains(
                fn (int $id) => ($ordered[$number][$id] ?? '') > $after || ($delivered[$number][$id] ?? '') > $after));

            $text->update($reordered
                ? ['status' => RestockReminder::SKIPPED, 'error' => 'Already reordered']
                : ['status' => RestockReminder::PENDING, 'error' => null, 'excluded_reason' => null, 'queued_at' => null, 'status_updated_by' => $by->id]);
            $restored += $reordered ? 0 : 1;
        }

        return $restored;
    }

    /**
     * A real day's texts by state, for one CRA or all (null).
     *
     * @return array{toSend: int, queued: int, sent: int, excluded: int, skipped: int, failed: int, all: int, followUps: int}
     */
    public function dayCounts(CarbonImmutable $day, ?int $craId): array
    {
        $base = RestockReminder::shownOn($day)->when($craId, fn (Builder $query) => $query->where('user_id', $craId));
        $counts = (clone $base)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');

        return [
            'toSend' => (int) (($counts[RestockReminder::PENDING] ?? 0) + ($counts[RestockReminder::QUEUED] ?? 0)),
            'queued' => (int) ($counts[RestockReminder::QUEUED] ?? 0),
            'sent' => (int) ($counts[RestockReminder::SENT] ?? 0),
            'excluded' => (int) ($counts[RestockReminder::EXCLUDED] ?? 0),
            'skipped' => (int) ($counts[RestockReminder::SKIPPED] ?? 0),
            'failed' => (int) ($counts[RestockReminder::FAILED] ?? 0),
            'all' => (int) $counts->sum(),
            'followUps' => (clone $base)->where('kind', RestockReminder::FOLLOW_UP)->whereIn('status', [RestockReminder::PENDING, RestockReminder::QUEUED])->count(),
        ];
    }

    /**
     * Every lead on an active CRA's tracker list for $leadDay: the Segmentation Tracker's (assigned, listed that day) and
     * each exclusive CRA's Exclusive Lead Tracker list for the day. With $craIds, only those CRAs'.
     *
     * @param  list<int>|null  $craIds
     * @return Collection<int, Lead>
     */
    public function listedLeads(CarbonImmutable $leadDay, ?array $craIds = null): Collection
    {
        $columns = ['id', 'order_id', 'assigned_to', 'customer_name', 'phone_number', 'product_name', 'delivered_date', 'est_out_of_stock_date', 'listed_on'];
        $active = LeadGenerator::cras()->when($craIds !== null, fn (Collection $cras) => $cras->whereIn('id', $craIds))->keyBy('id');
        $exclusive = app(ExclusiveLeads::class);

        return Lead::inSegmentationTracker()->withoutCarriedIn()->whereDate('listed_on', $leadDay->toDateString())->whereIn('assigned_to', $active->keys())
            ->orderBy('id')->get($columns)
            ->concat($active->filter(fn (User $cra) => $cra->isExclusiveOn($leadDay))
                ->flatMap(fn (User $cra) => $exclusive->leadsFor($cra, $leadDay)->orderBy('id')->get($columns)))
            ->unique('id')->values();
    }

    /**
     * These customers' texts from before $remindOn: the day each lead was texted or left out (lead id => remind day),
     * and their reminders still to send on $remindOn, unticked or failed (combined into it).
     *
     * @param  list<string>  $primaries
     * @return array{0: array<int, string>, 1: array<string, list<RestockReminder>>}
     */
    private function earlierTexts(array $primaries, CarbonImmutable $remindOn): array
    {
        $textedOn = [];
        $carried = [];

        foreach (array_chunk($primaries, 1000) as $chunk) {
            RestockReminder::whereIn('phone_key', $chunk)->whereDate('remind_on', '<', $remindOn->toDateString())
                ->whereIn('status', [...RestockReminder::COVERING, RestockReminder::FAILED])
                ->get(['id', 'phone_key', 'product_id', 'products', 'covers', 'lead_ids', 'run_out_on', 'remind_on', 'status', 'excluded_reason', 'kind'])
                ->each(function (RestockReminder $reminder) use (&$textedOn, &$carried) {
                    if (($reminder->status === RestockReminder::PENDING || $reminder->isHeld()) && ! $reminder->isFollowUp()) {
                        // Still to send: combined into today's text rather than counted as texted.
                        $carried[$reminder->phone_key][] = $reminder;

                        return;
                    }
                    if ($reminder->status === RestockReminder::FAILED) {
                        return;
                    }
                    foreach ($reminder->lead_ids ?? [] as $leadId) {
                        $textedOn[$leadId] = min($textedOn[$leadId] ?? '9999', $reminder->remind_on->toDateString());
                    }
                });
        }

        return [$textedOn, $carried];
    }

    /**
     * The 10:05 PM check (reminders:follow-up): every customer texted on $day (their latest text that day) who hasn't
     * reordered since gets the next follow-up its gap later (RestockReminder::followUpGap: day 3, 7 and 14 after the
     * first text), for the same products, with their CRA now, unless one is already waiting. After the last automatic
     * follow-up (MAX_FOLLOW_UPS, one for a lapsed customer) they go on No response instead. A follow-up
     * the CRA scheduled doesn't use up one of the automatic ones. A customer who, after the text, replied that they
     * already ordered or aren't interested, or talked to a CRA on the phone, gets none (stopped).
     *
     * @return array{follow_ups: int, no_response: int, stopped: int}
     */
    public function scheduleFollowUps(CarbonImmutable $day): array
    {
        $tz = config('segmentation.timezone');
        $start = CarbonImmutable::parse($day->toDateString(), $tz)->utc();
        $texted = RestockReminder::where('status', RestockReminder::SENT)->where('sent_at', '>=', $start)->where('sent_at', '<', $start->addDay())
            ->orderByDesc('sent_at')->get()->unique('phone_key')->values();

        if ($texted->isEmpty()) {
            return ['follow_ups' => 0, 'no_response' => 0, 'stopped' => 0];
        }

        $reordered = $this->reorderedSince($texted);
        $stopped = $this->stoppedSince($texted, fn (RestockReminder $text) => CarbonImmutable::parse($text->sent_at));
        $waiting = RestockReminder::whereIn('phone_key', $texted->pluck('phone_key'))->whereIn('status', [RestockReminder::PENDING, RestockReminder::QUEUED])
            ->whereDate('remind_on', '>', $day->toDateString())->pluck('phone_key')->flip();
        $optedOut = DoNotText::whereIn('phone_key', $texted->pluck('phone_key'))->pluck('phone_key')->flip();
        $craFor = $this->craPicker($texted->pluck('phone_key')->all(), $day->addDays(RestockReminder::followUpGap(1)));
        $counts = ['follow_ups' => 0, 'no_response' => 0, 'stopped' => 0];

        foreach ($texted as $text) {
            if (isset($reordered[$text->id]) || isset($waiting[$text->phone_key]) || isset($optedOut[$text->phone_key]) || $text->no_response_at) {
                continue;
            }

            if (isset($stopped[$text->id])) {
                $counts['stopped']++;

                continue;
            }

            if ($text->follow_up_number >= $text->maxFollowUpsOn($day)) {
                $text->update(['no_response_at' => now()]);
                $counts['no_response']++;

                continue;
            }

            $on = $day->addDays(RestockReminder::followUpGap($text->follow_up_number + 1))->toDateString();
            if (RestockReminder::where('phone_key', $text->phone_key)->whereDate('remind_on', $on)->exists()) {
                continue;
            }

            RestockReminder::create([
                ...$text->only(['phone_key', 'phone_number', 'customer_name', 'product_id', 'products', 'covers', 'customer_type', 'run_out_on']),
                'remind_on' => $on,
                'kind' => RestockReminder::FOLLOW_UP,
                'follow_up_number' => $text->follow_up_number + 1,
                'user_id' => $craFor($text->phone_key, $text->coveredItems()[0]['name'] ?? null, $text->user_id),
                'status' => RestockReminder::PENDING,
            ]);
            $counts['follow_ups']++;
        }

        return $counts;
    }

    /**
     * Back to the backlog (follow-ups off; run by the 10:05 PM check): customers whose last text (first text or follow-up) went out
     * recycle.after_days days before $day, or whose backlog text went out recycle.again_after_days days before (at most
     * recycle.times times), get a new first text in their CRA's backlog on $day (RestockReminders::queueListTexts sends
     * them after the never-texted ones). Only when, since that text, they never texted back or talked to a CRA on the
     * phone, didn't reorder, aren't opted out, high RTS or in the comparison group, and have no newer text of their own.
     *
     * @return array{recycled: int, checked: int}
     */
    public function recycleUnordered(CarbonImmutable $day): array
    {
        $tz = config('segmentation.timezone');
        $settings = config('sms_reminders.recycle');
        $sentOn = fn (int $daysBefore) => [CarbonImmutable::parse($day->subDays($daysBefore)->toDateString(), $tz)->utc(),
            CarbonImmutable::parse($day->subDays($daysBefore - 1)->toDateString(), $tz)->utc()];
        [$firstFrom, $firstTo] = $sentOn((int) $settings['after_days']);
        [$againFrom, $againTo] = $sentOn((int) $settings['again_after_days']);

        // Their last text: a first text, or a follow-up sent before follow-ups were turned off (Dec 26); not a reserve text.
        $texts = RestockReminder::where('status', RestockReminder::SENT)->whereNull('sms_reservation_id')
            ->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('recycle_number', 0)->where('sent_at', '>=', $firstFrom)->where('sent_at', '<', $firstTo))
                ->orWhere(fn (Builder $q) => $q->whereBetween('recycle_number', [1, max(0, (int) $settings['times'] - 1)])
                    ->where('sent_at', '>=', $againFrom)->where('sent_at', '<', $againTo)))
            ->orderByDesc('sent_at')->get()->unique('phone_key')->values();

        if ($texts->isEmpty()) {
            return ['recycled' => 0, 'checked' => 0];
        }

        $phoneKeys = $texts->pluck('phone_key')->all();
        $members = $this->members($phoneKeys);
        $numbersOf = fn (RestockReminder $text) => $members[$text->phone_key] ?? [$text->phone_key];
        $since = CarbonImmutable::parse($texts->min('sent_at'));
        $sentDay = fn (RestockReminder $text) => CarbonImmutable::parse($text->sent_at)->timezone($tz)->toDateString();

        $reordered = $this->reorderedSince($texts, $sentDay);
        $replied = SmsReply::whereIn('phone_key', $phoneKeys)->where('received_at', '>=', $since)
            ->selectRaw('phone_key, max(received_at) as last')->groupBy('phone_key')->pluck('last', 'phone_key');
        $called = CallRecording::whereIn('phone_key', $texts->flatMap($numbersOf)->unique()->values())->where('called_at', '>=', $since)
            ->where('duration_seconds', '>=', self::TALK_SECONDS)->selectRaw('phone_key, max(called_at) as last')->groupBy('phone_key')->pluck('last', 'phone_key');
        $optedOut = DoNotText::whereIn('phone_key', $texts->flatMap($numbersOf)->unique()->values())->pluck('phone_key')->flip();
        $highRts = RestockReminder::whereIn('id', $texts->pluck('id'))->highRts()->pluck('phone_key')->flip();
        // A newer text of theirs (on a list, queued, sent, left out or failed) means they're already being handled.
        $newer = RestockReminder::whereIn('phone_key', $phoneKeys)->whereNotIn('id', $texts->pluck('id'))
            ->whereIn('status', [...RestockReminder::COVERING, RestockReminder::FAILED])
            ->selectRaw('phone_key, max(remind_on) as last')->groupBy('phone_key')->pluck('last', 'phone_key');
        $onDay = RestockReminder::whereIn('phone_key', $phoneKeys)->whereDate('remind_on', $day->toDateString())->pluck('phone_key')->flip();
        // A follow-up keeps no tracker leads: they come from the customer's latest first text, so the new text stays on a list.
        $leadIdsOf = [];
        RestockReminder::whereIn('phone_key', $texts->filter(fn (RestockReminder $text) => empty($text->lead_ids))->pluck('phone_key')->unique()->values())
            ->where('kind', RestockReminder::REMINDER)->whereNotNull('lead_ids')->orderBy('remind_on')->get(['phone_key', 'lead_ids'])
            ->each(function (RestockReminder $first) use (&$leadIdsOf) {
                if (! empty($first->lead_ids)) {
                    $leadIdsOf[$first->phone_key] = $first->lead_ids;
                }
            });
        $craFor = $this->craPicker($phoneKeys, $day);
        $after = fn (?string $moment, RestockReminder $text) => $moment !== null && CarbonImmutable::parse($moment)->gte($text->sent_at);

        $recycled = 0;
        foreach ($texts as $text) {
            $numbers = $numbersOf($text);
            $skip = isset($reordered[$text->id]) || isset($highRts[$text->phone_key]) || isset($onDay[$text->phone_key])
                || $after($replied[$text->phone_key] ?? null, $text)
                || collect($numbers)->contains(fn (string $number) => isset($optedOut[$number]) || $after($called[$number] ?? null, $text))
                || substr((string) ($newer[$text->phone_key] ?? ''), 0, 10) > $text->remind_on->toDateString()
                || SmsHoldout::holds($text->phone_key, $day);
            if ($skip) {
                continue;
            }

            RestockReminder::create([
                ...$text->only(['phone_key', 'phone_number', 'customer_name', 'product_id', 'products', 'covers', 'lead_ids', 'customer_type', 'run_out_on']),
                'lead_ids' => empty($text->lead_ids) ? ($leadIdsOf[$text->phone_key] ?? null) : $text->lead_ids,
                'remind_on' => $day->toDateString(),
                'kind' => RestockReminder::REMINDER,
                'user_id' => $craFor($text->phone_key, $text->coveredItems()[0]['name'] ?? null, $text->user_id),
                'status' => RestockReminder::PENDING,
                'recycled_from_id' => $text->id,
                'recycle_number' => $text->recycle_number + 1,
            ]);
            $recycled++;
        }

        return ['recycled' => $recycled, 'checked' => $texts->count()];
    }

    /**
     * Which of these texts' customers reordered on or after the text's day (or $afterOf's day, Y-m-d): a Pancake order or
     * delivery of a product it covers, a tracker lead of theirs marked Repeat Purchase = Yes, or marked reordered by the CRA.
     *
     * @param  Collection<int, RestockReminder>  $texts
     * @param  (Closure(RestockReminder): string)|null  $afterOf
     * @return array<int, true> text id => true
     */
    public function reorderedSince(Collection $texts, ?Closure $afterOf = null): array
    {
        if ($texts->isEmpty()) {
            return [];
        }

        $members = $this->members($texts->pluck('phone_key')->unique()->values()->all());
        $numbersOf = fn (RestockReminder $text) => $members[$text->phone_key] ?? [$text->phone_key];
        $numbers = $texts->flatMap($numbersOf)->unique()->values()->all();
        $afterOf ??= fn (RestockReminder $text) => $text->remind_on->toDateString();
        $since = CarbonImmutable::parse($texts->map($afterOf)->min());
        $ordered = $this->lastPancakeOrder($numbers, $since);
        $delivered = $this->latestDeliveries($numbers, $since);
        $markedReordered = RestockReminder::whereIn('phone_key', $texts->pluck('phone_key'))->whereNotNull('reordered_at')
            ->selectRaw('phone_key, max(reordered_at) as last')->groupBy('phone_key')->pluck('last', 'phone_key');
        $formats = collect($numbers)->flatMap(fn (string $key) => [$key, '0'.$key, '63'.$key, '+63'.$key])->all();
        $repeat = [];
        foreach (array_chunk($formats, 1000) as $chunk) {
            Lead::whereIn('phone_number', $chunk)->where('repeat_purchase', 'yes')->whereNotNull('repeat_purchase_on')
                ->toBase()->get(['phone_number', 'repeat_purchase_on'])
                ->each(function (object $lead) use (&$repeat) {
                    $key = LeadGenerator::normalizePhone((string) $lead->phone_number);
                    $repeat[$key] = max($repeat[$key] ?? '', substr((string) $lead->repeat_purchase_on, 0, 10));
                });
        }

        $reordered = [];
        foreach ($texts as $text) {
            $after = $afterOf($text);
            $products = collect($text->coveredItems())->pluck('product_id')->filter()->all();
            $hit = collect($numbersOf($text))->contains(fn (string $number) => ($repeat[$number] ?? '') >= $after
                || collect($products)->contains(fn (int $id) => ($ordered[$number][$id] ?? '') >= $after || ($delivered[$number][$id] ?? '') >= $after))
                || substr((string) ($markedReordered[$text->phone_key] ?? ''), 0, 10) >= $after;
            if ($hit) {
                $reordered[$text->id] = true;
            }
        }

        return $reordered;
    }

    /**
     * Texts whose customer, after $sinceOf (a moment), replied that they already ordered or aren't interested, or said YES
     * (Ready to order: the CRA calls them) or complained with no answer from the CRA yet, with no "still has stock" or
     * "later" reply after it, or talked to a CRA on the
     * phone (a recorded call of TALK_SECONDS or more, on any of their numbers): no automatic follow-up.
     *
     * @param  Collection<int, RestockReminder>  $texts
     * @param  Closure(RestockReminder): CarbonImmutable  $sinceOf
     * @return array<int, string> text id => why ("Said they already ordered", "Talked on the phone Dec 3")
     */
    public function stoppedSince(Collection $texts, Closure $sinceOf): array
    {
        if ($texts->isEmpty()) {
            return [];
        }

        $members = $this->members($texts->pluck('phone_key')->unique()->values()->all());
        $numbersOf = fn (RestockReminder $text) => $members[$text->phone_key] ?? [$text->phone_key];
        $since = $texts->map($sinceOf)->min();
        $replies = SmsReply::whereIn('phone_key', $texts->pluck('phone_key')->unique())
            ->where(fn ($query) => $query->whereIn('kind', [...SmsReply::STOPS_FOLLOW_UPS, SmsReply::HAS_STOCK, SmsReply::LATER])
                ->orWhere(fn ($q) => $q->where('ai_category', 'complaint')->whereNull('handled_at')))
            ->where('received_at', '>=', $since)->orderBy('received_at')->orderBy('id')->get(['phone_key', 'kind', 'received_at']);
        $calls = CallRecording::whereIn('phone_key', $texts->flatMap($numbersOf)->unique())->where('called_at', '>=', $since)
            ->where('duration_seconds', '>=', self::TALK_SECONDS)->get(['phone_key', 'called_at']);
        $tz = config('segmentation.timezone');

        $stopped = [];
        foreach ($texts as $text) {
            $after = $sinceOf($text);
            $numbers = $numbersOf($text);
            $theirs = $replies->filter(fn (SmsReply $reply) => $reply->phone_key === $text->phone_key && $reply->received_at->gte($after));
            $reply = $theirs->first(fn (SmsReply $reply) => in_array($reply->kind, [SmsReply::ORDERED, SmsReply::NOT_INTERESTED], true))
                ?? (in_array($theirs->last()?->kind, [SmsReply::YES, SmsReply::OTHER], true) ? $theirs->last() : null);
            $call = $calls->first(fn (CallRecording $call) => in_array($call->phone_key, $numbers, true) && $call->called_at->gte($after));

            $why = match (true) {
                $reply?->kind === SmsReply::ORDERED => 'Said they already ordered',
                $reply?->kind === SmsReply::YES => SmsReplyFollowUps::SAID_YES,
                $reply?->kind === SmsReply::OTHER => 'Complaint waiting for the CRA\'s answer',
                $reply !== null => 'Said they\'re not interested',
                $call !== null => 'Talked on the phone '.$call->called_at->timezone($tz)->format('M j'),
                default => null,
            };
            if ($why) {
                $stopped[$text->id] = $why;
            }
        }

        return $stopped;
    }

    /**
     * Checked right before a text goes to the phone: why it shouldn't go out any more, or null. Skipped when the customer
     * reordered since the text before it (a follow-up) or since its day (a list text); an automatic follow-up also when,
     * since the text before it, they replied that they already ordered or aren't interested, or talked to a CRA on the
     * phone; a list text when a CRA already talked to them on the phone that day or after.
     */
    /**
     * Queue the CRA's ticked texts still to send, up to $room (what's left of her daily limit less what's already waiting in
     * the queue), never more: follow-ups first, then list texts; within each, today's before the last carry_days days'
     * carried over, then by how likely the customer is to reorder (RestockReminder::scopeOrderByPriority).
     * Older list texts stay ticked on the list for her to send by hand; late follow-ups (due before that) still go, after
     * the follow-ups due, in the room their half leaves.
     *
     * Follow-ups due always get a place: when list texts fill the queue, the lowest of them (oldest day, last queued) go
     * back to ticked to make room. $sendsFrom (the AI agent's oldest day) puts queued list texts from before it back to
     * ticked too, since its phone never sends them and they would only hold the queue.
     *
     * $shared (automatic sending): while list texts are waiting, follow-ups get at most half the daily limit (those
     * handed today count) and list texts the rest, so new customers keep getting their first text; a kind with
     * nothing waiting leaves its half to the other.
     *
     * @return int texts queued
     */
    public function queueFor(User $cra, int $limit, ?int $most = null, ?string $sendsFrom = null, bool $shared = false): int
    {
        return RestockReminder::followUpsOn()
            ? $this->queueWithFollowUps($cra, $limit, $most, $sendsFrom, $shared)
            : $this->queueListTexts($cra, $limit, $most);
    }

    /**
     * Follow-ups off (sms_reminders.follow_ups): queue the CRA's texts still to send, up to $most and what's left of her
     * daily limit less what's already waiting. Reserve texts due first; then the current list (today's and the last
     * carry_days days'), most likely to reorder first, in the limit less backlog_per_day; then the backlog (older list texts
     * never sent, then customers back after a text with no reply or reorder: recycleUnordered) in backlog_per_day. Either one takes the other's room when it has nothing left. Sundays only reserve
     * texts: the phones send the week's surveys instead (SmsSurveys), and list texts queued before go back to waiting.
     *
     * @return int texts queued
     */
    private function queueListTexts(User $cra, int $limit, ?int $most): int
    {
        $today = WorkingDate::realToday();
        $carryFrom = RestockReminder::carryFrom($today);
        $mine = fn () => RestockReminder::where('user_id', $cra->id);
        $waiting = fn () => $mine()->where('status', RestockReminder::QUEUED)->whereNull('handed_at');
        $pending = fn () => RestockReminder::toSendOn($today)->where('user_id', $cra->id)->where('status', RestockReminder::PENDING);
        $current = fn ($query) => $query->where('kind', RestockReminder::REMINDER)->whereDate('remind_on', '>=', $carryFrom)->whereNull('recycled_from_id');
        // Never texted first, then those back in the backlog after a text with no reply or reorder (recycleUnordered).
        $backlog = fn ($query) => $query->where('kind', RestockReminder::REMINDER)
            ->where(fn ($q) => $q->whereDate('remind_on', '<', $carryFrom)->orWhereNotNull('recycled_from_id'));
        $backlogInTurn = fn ($query) => $backlog($query)->orderByRaw('case when recycled_from_id is null then 0 else 1 end');
        $unqueue = fn ($query) => $query->update(['status' => RestockReminder::PENDING, 'queued_at' => null]);

        // Follow-ups from before they were turned off never go out from the queue.
        $unqueue($waiting()->where('kind', RestockReminder::FOLLOW_UP)->whereNull('sms_reservation_id'));
        if (SmsSettings::now()->isSunday()) {
            $unqueue($waiting()->where('kind', RestockReminder::REMINDER));
        }

        $room = min($most ?? PHP_INT_MAX, $limit - SmsSettings::sentToday($cra->id) - $waiting()->count());
        if ($room <= 0) {
            return 0;
        }

        $pick = fn ($query, int $count, array $except = []) => $count <= 0 ? collect()
            : $query->whereNotIn('id', $except)->orderByPriorityFor($today, $cra)->orderBy('customer_name')->orderBy('id')->limit($count)->pluck('id');

        $ids = $pick($pending()->whereNotNull('sms_reservation_id'), $room);
        if (! SmsSettings::now()->isSunday()) {
            // What each part already used today: handed to the phone or waiting in the queue.
            $dayStart = SmsSettings::now()->startOfDay()->utc();
            $used = fn ($part) => $part($mine())->where(fn ($q) => $q->where('handed_at', '>=', $dayStart)->orWhere('sent_at', '>=', $dayStart)
                ->orWhere(fn ($q) => $q->where('status', RestockReminder::QUEUED)->whereNull('handed_at')))->count();
            $backlogShare = min($limit, (int) config('sms_reminders.backlog_per_day'));
            $currentRoom = max(0, $limit - $backlogShare - $used($current));
            $backlogRoom = max(0, $backlogShare - $used($backlog));

            $askCurrent = min($room - $ids->count(), $currentRoom);
            $first = $pick($current($pending()), $askCurrent);
            $askBacklog = min($room - $ids->count() - $first->count(), $backlogRoom);
            $old = $pick($backlogInTurn($pending()), $askBacklog);
            $ids = $ids->merge($first)->merge($old);
            // A part with nothing left to send leaves its room to the other.
            if ($old->count() < $askBacklog) {
                $ids = $ids->merge($pick($current($pending()), $room - $ids->count(), $ids->all()));
            }
            if ($first->count() < $askCurrent) {
                $ids = $ids->merge($pick($backlogInTurn($pending()), $room - $ids->count(), $ids->all()));
            }
        }

        return $ids->isEmpty() ? 0 : RestockReminder::whereIn('id', $ids->all())->where('status', RestockReminder::PENDING)
            ->update(['status' => RestockReminder::QUEUED, 'queued_at' => now()]);
    }

    /**
     * Follow-ups on: the queue as it was before Dec 2026 (half for follow-ups, half for list texts).
     */
    private function queueWithFollowUps(User $cra, int $limit, ?int $most = null, ?string $sendsFrom = null, bool $shared = false): int
    {
        $today = WorkingDate::realToday();
        $waiting = fn () => RestockReminder::where('user_id', $cra->id)->where('status', RestockReminder::QUEUED)->whereNull('handed_at');
        // List texts from the last carry_days days; follow-ups however late (late ones come after today's: orderByPriority).
        $toQueue = fn () => RestockReminder::toSendOn($today)->where('user_id', $cra->id)->where('status', RestockReminder::PENDING)
            ->where(fn (Builder $query) => $query->whereDate('remind_on', '>=', RestockReminder::carryFrom($today))->orWhere('kind', RestockReminder::FOLLOW_UP));
        $unqueue = fn (array $ids) => RestockReminder::whereIn('id', $ids)->where('status', RestockReminder::QUEUED)->whereNull('handed_at')
            ->update(['status' => RestockReminder::PENDING, 'queued_at' => null]);

        if ($sendsFrom !== null) {
            $unqueue($waiting()->where('kind', '!=', RestockReminder::FOLLOW_UP)->whereDate('remind_on', '<', $sendsFrom)->pluck('id')->all());
        }

        $left = $limit - SmsSettings::sentToday($cra->id);
        $followUpRoom = $left - $waiting()->where('kind', RestockReminder::FOLLOW_UP)->count();
        $listTextsWaiting = $shared && ($toQueue()->where('kind', RestockReminder::REMINDER)->exists()
            || $waiting()->where('kind', RestockReminder::REMINDER)->exists());
        if ($listTextsWaiting) {
            $followUpRoom = min($followUpRoom, intdiv($limit, 2) - SmsSettings::sentToday($cra->id, RestockReminder::FOLLOW_UP)
                - $waiting()->where('kind', RestockReminder::FOLLOW_UP)->count());
        }
        $followUpsDue = min($most ?? PHP_INT_MAX, $toQueue()->where('kind', RestockReminder::FOLLOW_UP)->count(), max(0, $followUpRoom));
        $short = $followUpsDue - max(0, $left - $waiting()->count());
        if ($short > 0) {
            $unqueue($waiting()->where('kind', RestockReminder::REMINDER)->orderBy('remind_on')->orderByDesc('queued_at')->orderByDesc('id')
                ->limit($short)->pluck('id')->all());
        }

        // Follow-ups queued past their half (queued before the split, or the limit lowered) go back to ticked, as many as
        // there are list texts to take their place: they carry over and go out in a later turn.
        if ($listTextsWaiting) {
            $overHalf = SmsSettings::sentToday($cra->id, RestockReminder::FOLLOW_UP) + $waiting()->where('kind', RestockReminder::FOLLOW_UP)->count()
                - intdiv($limit, 2);
            $overHalf = min($overHalf, $toQueue()->where('kind', RestockReminder::REMINDER)->count());
            if ($overHalf > 0) {
                $unqueue($waiting()->where('kind', RestockReminder::FOLLOW_UP)->orderBy('remind_on')->orderByDesc('queued_at')->orderByDesc('id')
                    ->limit($overHalf)->pluck('id')->all());
            }
        }

        $room = min($most ?? PHP_INT_MAX, $left - $waiting()->count());
        if ($room <= 0) {
            return 0;
        }

        $pick = fn ($query, int $count) => $count <= 0 ? collect()
            : $query->orderByPriorityFor($today, $cra)->orderBy('customer_name')->orderBy('id')->limit($count)->pluck('id');

        if ($listTextsWaiting) {
            // Follow-ups up to their half, list texts in the rest; follow-ups again only once no list text is left.
            $ids = $pick($toQueue()->where('kind', RestockReminder::FOLLOW_UP), min($room, $followUpsDue));
            $ids = $ids->merge($pick($toQueue()->where('kind', RestockReminder::REMINDER), $room - $ids->count()));
            $ids = $ids->merge($pick($toQueue()->where('kind', RestockReminder::FOLLOW_UP)->whereNotIn('id', $ids->all()), $room - $ids->count()));
        } else {
            $ids = $pick($toQueue(), $room);
        }

        return $ids->isEmpty() ? 0 : RestockReminder::whereIn('id', $ids->all())->where('status', RestockReminder::PENDING)
            ->update(['status' => RestockReminder::QUEUED, 'queued_at' => now()]);
    }

    public function reasonNotToSend(RestockReminder $text): ?string
    {
        $tz = config('segmentation.timezone');
        $previous = $text->isFollowUp()
            ? RestockReminder::where('phone_key', $text->phone_key)->where('status', RestockReminder::SENT)->whereKeyNot($text->id)
                ->whereNotNull('sent_at')->latest('sent_at')->first(['id', 'sent_at'])
            : null;
        $since = $previous
            ? CarbonImmutable::parse($previous->sent_at)
            : CarbonImmutable::parse($text->remind_on->toDateString(), $tz)->utc();
        $texts = collect([$text]);

        if (isset($this->reorderedSince($texts, fn () => $since->timezone($tz)->toDateString())[$text->id])) {
            return 'Already reordered';
        }

        if ($text->scheduled_by) {
            return null;
        }

        return $this->stoppedSince($texts, fn () => $since)[$text->id] ?? null;
    }

    /**
     * Earlier days' texts still to send on $remindOn (queued ones not handed to a phone too), unticked or failed, and follow-ups due on it (RestockReminder::scopeToSendOn),
     * are checked again: skipped when it's a list text with no tracker lead (built before Nov 24), the customer has since reordered the product (for a follow-up: since the text before it),
     * opted out or is on $remindOn's own list (one text a customer), and otherwise given the customer's CRA now: the CRA
     * whose list its lead is on, else the CRA the customer's latest lead is assigned to (a follow-up has no lead of its own,
     * so it follows the customer to their CRA), else the ownership rules (none when nobody has them). A queued one whose customer is another CRA's now leaves the queue: it goes out only when that
     * CRA sends it.
     *
     * @param  list<string>  $today  main numbers on $remindOn's own list
     */
    private function refreshCarriedOver(CarbonImmutable $remindOn, array $today): void
    {
        $carried = RestockReminder::whereDate('remind_on', '<=', $remindOn->toDateString())
            ->where(fn ($q) => $q->where('status', RestockReminder::PENDING)->orWhere(fn ($q) => $q->held())
                ->orWhere(fn ($q) => $q->where('status', RestockReminder::QUEUED)->whereNull('handed_at')))
            ->where(fn ($q) => $q->whereDate('remind_on', '<', $remindOn->toDateString())->orWhere('kind', RestockReminder::FOLLOW_UP))
            ->get(['id', 'phone_key', 'product_id', 'covers', 'lead_ids', 'products', 'run_out_on', 'remind_on', 'user_id', 'kind', 'status', 'follow_up_number']);

        if ($carried->isEmpty()) {
            return;
        }

        $members = $this->members($carried->pluck('phone_key')->unique()->values()->all());
        $numbersOf = fn (RestockReminder $reminder) => $members[$reminder->phone_key] ?? [$reminder->phone_key];
        $allNumbers = $carried->flatMap($numbersOf)->unique()->values()->all();
        $optedOut = DoNotText::whereIn('phone_key', $allNumbers)->pluck('phone_key')->flip();
        $afterOf = fn (RestockReminder $reminder) => $reminder->isFollowUp() ? $reminder->remind_on->subDays(RestockReminder::followUpGap($reminder->follow_up_number)) : $reminder->remind_on;
        $since = $carried->map($afterOf)->min();
        $ordered = $this->lastPancakeOrder($allNumbers, $since);
        $delivered = $this->latestDeliveries($allNumbers, $since);
        $craFor = $this->craPicker($carried->pluck('phone_key')->unique()->values()->all(), $remindOn);
        // A list text stays with the CRA whose list its lead is on now (moved with the lead).
        $active = LeadGenerator::cras()->pluck('id')->flip();
        $leadOwners = Lead::whereIn('id', $carried->flatMap(fn (RestockReminder $reminder) => $reminder->lead_ids ?? [])->unique()->values())->pluck('assigned_to', 'id');
        $listCra = fn (RestockReminder $reminder) => collect($reminder->lead_ids ?? [])->map(fn (int $id) => $leadOwners[$id] ?? null)
            ->first(fn (?int $craId) => $craId !== null && isset($active[$craId]));
        // The CRA each customer's latest lead is with, any of their numbers.
        $customerCra = $this->latestLeadCras($carried->flatMap($numbersOf)->unique()->values()->all(), $active->keys()->all());
        $leadCraOf = fn (RestockReminder $reminder) => collect($numbersOf($reminder))->map(fn (string $number) => $customerCra[$number] ?? null)->filter()->first();
        $onToday = array_flip($today);

        foreach ($carried as $reminder) {
            $numbers = $numbersOf($reminder);
            $after = $afterOf($reminder)->toDateString();
            $products = collect($reminder->coveredItems())->pluck('product_id')->filter();
            $reason = match (true) {
                // A list text with no tracker lead was built before the texts followed the tracker lists (Nov 24): it's on
                // nobody's list, so it isn't sent. Follow-ups are scheduled from a conversation and keep going.
                $reminder->kind === RestockReminder::REMINDER && empty($reminder->lead_ids) => self::NOT_ON_A_LIST,
                // A queued one isn't combined into today's text (earlierTexts), so it stays.
                $reminder->status !== RestockReminder::QUEUED && isset($onToday[$reminder->phone_key]) && ! $reminder->remind_on->isSameDay($remindOn) => 'In a later reminder',
                collect($numbers)->contains(fn (string $number) => isset($optedOut[$number])) => self::OPTED_OUT,
                collect($numbers)->contains(fn (string $number) => $products->contains(fn (int $id) => ($ordered[$number][$id] ?? '') >= $after
                    || ($delivered[$number][$id] ?? '') >= $after)) => 'Already reordered',
                default => null,
            };

            if ($reason) {
                $reminder->update(['status' => RestockReminder::SKIPPED, 'error' => $reason]);

                continue;
            }

            $craId = $listCra($reminder) ?? $leadCraOf($reminder) ?? $craFor($reminder->phone_key, $reminder->coveredItems()[0]['name'] ?? null, $reminder->user_id);
            $leavesQueue = $reminder->status === RestockReminder::QUEUED && $craId !== $reminder->user_id;
            $reminder->update(['user_id' => $craId, ...($leavesQueue ? ['status' => RestockReminder::PENDING, 'queued_at' => null] : [])]);
        }
    }

    /**
     * Who texts each customer, the way the Segmentation Tracker hands out leads (LeadGenerator::assign()): the customer's
     * own CRA (High AOV / VIP, then the CRA who handled the most of their orders, then the exclusive CRA of their FSA,
     * within niches: LeadGenerator::ownerFor()); else the CRA they already have on a reminder, so a rebuild doesn't move
     * them; else (when $share) the tracker CRA with the fewest texts on $day whose niche has the product, ties to the
     * earliest. The returned picker counts each customer it hands out, so the split stays even.
     *
     * @param  list<string>  $primaries  the customers' main numbers
     * @return Closure(string $primary, ?string $product, ?int $current, bool $share = true): ?int
     */
    public function craPicker(array $primaries, CarbonImmutable $day): Closure
    {
        $active = LeadGenerator::cras()->pluck('id')->flip();
        $owners = app(LeadGenerator::class)->ownersFor($primaries);
        $niches = NicheRules::current();
        // Oldest account first: ties go to the earliest CRA, as on the tracker.
        $splitCras = LeadGenerator::segmentationCras()->sortBy('id')->pluck('id');
        // Texts on $day that a rebuild leaves alone (left out, queued or sent) already count towards each CRA's share.
        $counted = RestockReminder::whereDate('remind_on', $day->toDateString())->whereNotIn('status', [RestockReminder::PENDING, RestockReminder::SKIPPED])
            ->whereIn('user_id', $splitCras)->selectRaw('user_id, count(*) as total')->groupBy('user_id')->pluck('total', 'user_id');
        $load = $splitCras->mapWithKeys(fn (int $craId) => [$craId => (int) ($counted[$craId] ?? 0)])->all();

        return function (string $primary, ?string $product, ?int $current, bool $share = true) use ($active, $owners, $niches, &$load): ?int {
            $owner = LeadGenerator::ownerFor($owners, $primary, $product, $niches);
            $craId = match (true) {
                $owner !== null && isset($active[$owner]) => $owner,
                $current !== null && isset($active[$current]) => $current,
                default => null,
            };

            if ($craId === null && $share) {
                $open = array_filter($load, fn (int $total, int $id) => $niches->allows($id, $product), ARRAY_FILTER_USE_BOTH);
                $craId = $open === [] ? null : array_search(min($open), $open, true);
            }

            if ($craId !== null && $share && array_key_exists($craId, $load)) {
                $load[$craId]++;
            }

            return $craId;
        };
    }

    /**
     * The latest delivery day of each product per number since $since (Shecom or Pancake POS deliveries).
     *
     * @param  list<string>  $phoneKeys
     * @return array<string, array<int, string>> number => product id => Y-m-d
     */
    private function latestDeliveries(array $phoneKeys, CarbonImmutable $since): array
    {
        $latest = [];
        // Delivered orders keep numbers as entered: 9…, 09…, 639… or +639….
        $formats = collect($phoneKeys)->flatMap(fn (string $key) => [$key, '0'.$key, '63'.$key, '+63'.$key])->all();
        foreach (array_chunk($formats, 1000) as $chunk) {
            DeliveredOrder::whereIn('phone_number', $chunk)->whereDate('delivered_date', '>=', $since->toDateString())
                ->get(['phone_number', 'product_raw', 'delivered_date'])
                ->each(function (DeliveredOrder $order) use (&$latest) {
                    $day = $order->delivered_date->toDateString();
                    $product = $this->catalog->match((string) $order->product_raw, $day);
                    if ($product) {
                        $number = LeadGenerator::normalizePhone((string) $order->phone_number);
                        $latest[$number][$product->id] = max($latest[$number][$product->id] ?? '', $day);
                    }
                });
        }

        return $latest;
    }

    /**
     * The template a text gets: for a reserve text her Reserve text (sms_reminders.reserve_body when none fits); for a follow-up the one its CRA picked when scheduling it; for a list text to a first-time
     * buyer or a lapsed customer (ran out lapsed_days or more ago), her first text with promos for the product, else one
     * for any product; else her active one for the purpose (restock reminder or follow-up) that fits most closely
     * (product + customer type, then product, then customer type, then any), the newest when two fit as closely; null
     * when none fits (another CRA's never does). A text with {promos} only fits while one of its promos is in effect.
     */
    public function templateFor(RestockReminder $reminder): ?SmsTemplate
    {
        $this->templates ??= SmsTemplate::where('is_active', true)->orderByDesc('id')->get();

        $mine = $this->templates
            ->filter(fn (SmsTemplate $template) => $reminder->user_id !== null && (int) $template->user_id === (int) $reminder->user_id
                && ($template->customer_type === null || $template->customer_type === $reminder->customer_type))
            ->filter(fn (SmsTemplate $template) => ! $template->hasPromos() || $this->promosFor($template, $reminder)->isNotEmpty());
        $closest = fn (Collection $templates) => $templates->sortByDesc(fn (SmsTemplate $template) => $template->customer_type ? 1 : 0)->first();

        // A reserve text: her Reserve text for one of the customer's products, else one for any product.
        if ($reminder->isReserveText()) {
            $reserve = $mine->where('purpose', SmsTemplate::RESERVE);
            foreach (collect($reminder->coveredItems())->pluck('product_id')->prepend($reminder->product_id)->filter()->unique() as $productId) {
                if ($template = $closest($reserve->where('product_id', (int) $productId))) {
                    return $template;
                }
            }

            return $closest($reserve->whereNull('product_id'));
        }

        // A follow-up the CRA scheduled with a template of theirs uses it.
        if ($reminder->isFollowUp() && $reminder->sms_template_id && $reminder->status !== RestockReminder::SENT) {
            $picked = $this->templates->firstWhere('id', $reminder->sms_template_id);
            if ($picked && (int) $picked->user_id === (int) $reminder->user_id) {
                return $picked;
            }
        }

        if (! $reminder->isFollowUp() && ($reminder->customer_type === 'first' || $reminder->isLapsedOn(WorkingDate::realToday()))) {
            $firstTime = $mine->where('purpose', SmsTemplate::FIRST_TIME);
            $template = $closest($firstTime->where('product_id', $reminder->product_id)) ?? $closest($firstTime->whereNull('product_id'));
            if ($template) {
                return $template;
            }
        }

        $fitting = $mine->where('purpose', $reminder->isFollowUp() ? SmsTemplate::FOLLOW_UP : SmsTemplate::REMINDER);

        // A follow-up goes by the products of the customer's last order: the first of them with a follow-up text of
        // its own (Templates → Follow-up text by product), else one for any product.
        if ($reminder->isFollowUp()) {
            foreach (collect($reminder->coveredItems())->pluck('product_id')->prepend($reminder->product_id)->filter()->unique() as $productId) {
                if ($template = $closest($fitting->where('product_id', (int) $productId))) {
                    return $template;
                }
            }

            return $closest($fitting->whereNull('product_id'));
        }

        return $fitting
            ->filter(fn (SmsTemplate $template) => $template->product_id === null || $template->product_id === $reminder->product_id)
            ->sortByDesc(fn (SmsTemplate $template) => ($template->product_id ? 2 : 0) + ($template->customer_type ? 1 : 0))
            ->first();
    }

    /**
     * The promos a template's {promos} lists for this customer: its CRA's promos in effect for the template's product (the
     * customer's for a template for any product), only the ticked ones when some are ticked, numbered as SmsPromos does.
     *
     * @return Collection<int, SmsPromo>
     */
    public function promosFor(SmsTemplate $template, RestockReminder $reminder): Collection
    {
        $productId = $template->product_id ?? $reminder->product_id;
        if (! $template->hasPromos() || ! $productId) {
            return collect();
        }

        $key = $template->user_id.':'.$productId;
        $this->promos[$key] ??= SmsPromo::inEffect()->where('user_id', $template->user_id)->where('product_id', $productId)->orderBy('price')->orderBy('id')->get();
        $ticked = array_map('intval', $template->promo_ids ?? []);

        return $ticked === [] ? $this->promos[$key] : $this->promos[$key]->whereIn('id', $ticked)->values();
    }

    /**
     * The promos a list text or follow-up offers when it goes out (none when its text lists none), numbered as the
     * customer sees them: the AI follow-up agent takes their pick ("1") from there.
     *
     * @return list<array{number: int, promo_id: int, name: string, price: int, quantity: int}>
     */
    public function offeredIn(RestockReminder $reminder): array
    {
        $template = $this->templateFor($reminder);
        $builtIn = $this->firstPromosFor($reminder);
        if ($builtIn->isNotEmpty()) {
            return $builtIn->values()
                ->map(fn (SmsPromo $promo, int $index) => ['number' => $index + 1, 'promo_id' => $promo->id, 'name' => $promo->name, 'price' => $promo->price, 'quantity' => $promo->quantity])
                ->all();
        }

        return $template ? $this->promosFor($template, $reminder)->values()
            ->map(fn (SmsPromo $promo, int $index) => ['number' => $index + 1, 'promo_id' => $promo->id, 'name' => $promo->name, 'price' => $promo->price, 'quantity' => $promo->quantity])
            ->all() : [];
    }

    /**
     * Whether a list text's product already ran out before today (real date): the tracker lists run about a month behind,
     * leftovers more, so the built-in "malapit na maubos" and its date would be wrong. Such texts get the general text
     * (Settings → SMS Reminders) in place of the built-in default; a CRA's own reminder template is still used.
     */
    public static function isOverdue(RestockReminder $reminder): bool
    {
        return ! $reminder->isFollowUp() && $reminder->run_out_on !== null
            && $reminder->run_out_on->toDateString() < WorkingDate::realToday()->toDateString();
    }

    /**
     * The promos the built-in first text lists (sms_reminders.first_promo_body): for a list text to a first-time buyer or
     * a lapsed customer whose CRA has no "First text with promos" for them, all her promos in effect for the product,
     * cheapest first, so the customer can pick any by number. None when she has none, or when the AI conversation flow
     * limits promos by delivery area (the area isn't known before the text goes out).
     *
     * @return Collection<int, SmsPromo>
     */
    public function firstPromosFor(RestockReminder $reminder): Collection
    {
        if ($reminder->isFollowUp() || $reminder->isReserveText() || ! $reminder->product_id || ! $reminder->user_id
            || ! ($reminder->customer_type === 'first' || $reminder->isLapsedOn(WorkingDate::realToday()))
            || $this->templateFor($reminder)?->purpose === SmsTemplate::FIRST_TIME) {
            return collect();
        }

        $rules = SmsAiFlowSettings::current()['promo_rules']['rules'] ?? [];
        if (collect($rules)->contains('field', 'area')
            || ! SmsAiFlowSettings::promosAllowed(fn () => '', $reminder->product_id, $reminder->user_id, SmsSettings::now())) {
            return collect();
        }

        $key = $reminder->user_id.':'.$reminder->product_id;

        return $this->promos[$key] ??= SmsPromo::inEffect()->where('user_id', $reminder->user_id)->where('product_id', $reminder->product_id)->orderBy('price')->orderBy('id')->get();
    }

    /**
     * The template a text is sent with: none when it goes as the built-in first text with promos (firstPromosFor).
     */
    public function sentTemplateFor(RestockReminder $reminder): ?SmsTemplate
    {
        return $this->firstPromosFor($reminder)->isNotEmpty() ? null : $this->templateFor($reminder);
    }

    /**
     * The text the customer gets: their CRA's template, else the built-in default (or the general text for a product
     * that already ran out), filled in, with the opt-out line. A first-time or lapsed customer whose CRA has a promo in
     * effect but no first text of her own gets the built-in first text listing them (firstPromosFor).
     */
    public function messageFor(RestockReminder $reminder, ?User $cra = null): string
    {
        $builtIn = $this->firstPromosFor($reminder);
        if ($builtIn->isNotEmpty()) {
            return $this->fill(SmsSettings::firstPromoBody(), $reminder, $cra ?? $reminder->cra, promos: $builtIn);
        }

        $default = match (true) {
            $reminder->isReserveText() => config('sms_reminders.reserve_body'),
            $reminder->isFollowUp() => config('sms_reminders.follow_up_body'),
            self::isOverdue($reminder) => SmsSettings::overdueBody(),
            default => config('sms_reminders.default_body'),
        };

        $template = $this->templateFor($reminder);

        return $this->fill($template?->body ?? $default, $reminder, $cra ?? $reminder->cra, promos: $template ? $this->promosFor($template, $reminder) : null);
    }

    /**
     * A template's text for this customer. {promos} becomes the numbered $promos (nothing when none are given).
     *
     * @param  Collection<int, SmsPromo>|null  $promos
     */
    public function fill(string $body, RestockReminder $reminder, ?User $cra, bool $withOptOut = true, ?Collection $promos = null): string
    {
        $text = strtr($body, [
            '{first_name}' => $reminder->firstName() ?: 'po',
            '{product}' => $reminder->productsPhrase(),
            '{run_out_date}' => $reminder->runOutPhrase(),
            '{cra_name}' => $cra?->smsName() ?? 'ang CRA mo',
            '{promos}' => SmsPromos::lines($promos ?? collect()),
            '{reserved_on}' => $reminder->isReserveText() ? (string) $reminder->reservation?->created_at->timezone(config('segmentation.timezone'))->format('M j') : '',
        ]);
        $optOut = config('sms_reminders.opt_out_line');

        return trim($withOptOut && ! str_contains(strtoupper($text), 'STOP') ? $text.' '.$optOut : $text);
    }

    /**
     * Delivered orders on record per number (a customer with 2+ is a repeat customer, customerTypes()).
     *
     * @param  list<string>  $phoneKeys
     * @return array<string, int>
     */
    private function deliveryCounts(array $phoneKeys): array
    {
        $formats = collect($phoneKeys)->flatMap(fn (string $key) => [$key, '0'.$key, '63'.$key, '+63'.$key])->all();
        $counts = [];
        foreach (array_chunk($formats, 1000) as $chunk) {
            DeliveredOrder::whereIn('phone_number', $chunk)->toBase()->get(['phone_number'])
                ->each(function (object $order) use (&$counts) {
                    $key = LeadGenerator::normalizePhone((string) $order->phone_number);
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                });
        }

        return $counts;
    }

    public static function isMobile(string $phoneKey): bool
    {
        return strlen($phoneKey) === 10 && str_starts_with($phoneKey, '9');
    }

    /**
     * @param  list<string>  $phoneKeys
     * @return array<string, string> phone key => main number
     */
    private function primaries(array $phoneKeys): array
    {
        $links = [];
        foreach (array_chunk($phoneKeys, 1000) as $chunk) {
            $links += CustomerLink::whereIn('phone_key', $chunk)->pluck('primary_phone_key', 'phone_key')->all();
        }

        return collect($phoneKeys)->mapWithKeys(fn (string $key) => [$key => (string) ($links[$key] ?? $key)])->all();
    }

    /**
     * @param  list<string>  $primaries
     * @return array<string, list<string>> main number => every number of the customer
     */
    /**
     * The active CRA each number's latest assigned lead is with (lead numbers are stored as entered: 9…, 09…, 639…, +639…).
     *
     * @param  list<string>  $phoneKeys
     * @param  list<int>  $craIds
     * @return array<string, int> phone key => CRA id
     */
    private function latestLeadCras(array $phoneKeys, array $craIds): array
    {
        $found = [];
        foreach (array_chunk($phoneKeys, 500) as $chunk) {
            $formats = collect($chunk)->flatMap(fn (string $key) => [$key, '0'.$key, '63'.$key, '+63'.$key])->all();
            Lead::whereIn('phone_number', $formats)->whereIn('assigned_to', $craIds)->orderBy('listed_on')->orderBy('id')
                ->toBase()->get(['phone_number', 'assigned_to'])
                ->each(function ($lead) use (&$found) {
                    $found[LeadGenerator::normalizePhone((string) $lead->phone_number)] = (int) $lead->assigned_to;
                });
        }

        return $found;
    }

    private function members(array $primaries): array
    {
        $members = collect($primaries)->mapWithKeys(fn (string $primary) => [$primary => [$primary]])->all();
        foreach (array_chunk($primaries, 1000) as $chunk) {
            CustomerLink::whereIn('primary_phone_key', $chunk)->get(['phone_key', 'primary_phone_key'])
                ->each(function (CustomerLink $link) use (&$members) {
                    $members[$link->primary_phone_key][] = (string) $link->phone_key;
                });
        }

        return $members;
    }

    /**
     * Each number's latest counted Pancake POS order day of each product: an order placed but not yet delivered is a
     * reorder too.
     *
     * @param  list<string>  $phoneKeys
     * @return array<string, array<int, string>> phone key => product id => day
     */
    private function lastPancakeOrder(array $phoneKeys, CarbonImmutable $since): array
    {
        $last = [];
        foreach (array_chunk($phoneKeys, 1000) as $chunk) {
            PancakeOrder::counted()->whereIn('phone_key', $chunk)->whereDate('ordered_on', '>=', $since->toDateString())
                ->get(['id', 'phone_key', 'ordered_on', 'items'])
                ->each(function (PancakeOrder $order) use (&$last) {
                    $day = $order->ordered_on->toDateString();
                    foreach ($order->items ?? [] as $item) {
                        $product = $this->catalog->match((string) ($item['name'] ?? ''), $day);
                        if ($product) {
                            $last[$order->phone_key][$product->id] = max($last[$order->phone_key][$product->id] ?? '', $day);
                        }
                    }
                });
        }

        return $last;
    }

    /**
     * High AOV / VIP first, then Cold (their lead is tagged cold), then Repeat (two or more deliveries), else First reorder.
     *
     * @param  list<string>  $primaries
     * @param  array<string, list<string>>  $members
     * @param  array<string, int>  $deliveries
     * @return array<string, string>
     */
    private function customerTypes(array $primaries, array $members, array $deliveries): array
    {
        try {
            $highValue = app(HighValueCustomers::class)->flagsForNumbers($primaries);
        } catch (Throwable $e) {
            report($e);
            $highValue = [];
        }

        $cold = Lead::whereIn('customer_tag', config('segmentation.cold_tags'))->pluck('phone_number')
            ->map(fn (string $phone) => LeadGenerator::normalizePhone($phone))->flip();

        return collect($primaries)->mapWithKeys(function (string $primary) use ($members, $deliveries, $highValue, $cold) {
            $numbers = $members[$primary] ?? [$primary];
            $flags = $highValue[$primary] ?? [];

            return [$primary => match (true) {
                ($flags['high_aov'] ?? false) || ($flags['vip'] ?? false) => 'vip',
                collect($numbers)->contains(fn (string $number) => isset($cold[$number])) => 'cold',
                collect($numbers)->sum(fn (string $number) => $deliveries[$number] ?? 0) >= 2 => 'repeat',
                default => 'first',
            }];
        })->all();
    }
}
