<?php

namespace App\Services;

use App\Models\BacklogHandout;
use App\Models\CustomerClaim;
use App\Models\CustomerLink;
use App\Models\ExclusiveLeadTag;
use App\Models\ExclusiveListLead;
use App\Models\ExclusivePageLead;
use App\Models\ExclusiveRemovedLead;
use App\Models\ExclusiveReservedLead;
use App\Models\Lead;
use App\Models\LeadMove;
use App\Models\PancakeOrder;
use App\Models\User;
use App\Support\DutyGoals;
use App\Support\ExclusiveLimits;
use App\Support\NicheRules;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Exclusive Lead Tracker: CRAs moved out of the Segmentation Tracker (users.exclusive_from) get their own daily list.
 *
 * Days before exclusive_leads.build_from only record the leads the CRA already had. From then on each day fills up to
 * its quota in priority order: what they didn't cater on their last list day, High AOV / VIP customers, customers who are
 * theirs by orders handled (CustomerOwners), then random leads (the day's and the pool's unassigned FSD leads no other
 * CRA owns). It never takes a lead another CRA holds. A lead listed for them stays theirs: nothing else moves it
 * (LeadGenerator, BacklogFill). Only this class does, each day before the leftovers carry over: an untouched leftover
 * goes to the CRA who owns the customer, and a CRD lead with no reason to be theirs goes back to the pool (releaseLeftovers).
 *
 * From exclusive_leads.flat_month_from the month is a flat target of different leads: each day hands out up to its quota of
 * new leads until the target is reached, leftovers carry on top without using it, and the leads that qualify for the rest of
 * the month are held for the CRA (ExclusiveReservedLead) so no other CRA gets them. It may end short when too few qualify.
 *
 * The list's leads are ordinary rows of the leads table, assigned to the CRA and listed on the day (a carried lead moves
 * as the backlog fill's do, LeadMove). That is how every other module reads them: CVR Tracker, Segmentation Productivity,
 * Dashboard, Repeat Purchases and Segmentation Summary by assigned_to and listed_on; PC Report and Daily I.S. through the
 * CVR Tracker's orders. Only the Segmentation Tracker pages leave them out (Lead::scopeInSegmentationTracker).
 *
 * A supervisor steers the list with the POS order tag (ExclusiveLeadTagging): a lead whose order she tags joins the day's
 * list on top of the quota (addTagged, TAGGED), and one she takes off leaves it for good and another lead takes its place
 * the same day, so the month still reaches its target (takeOff, ExclusiveRemovedLead).
 *
 * Leads from an unpublished page's old orders (ExclusivePageLead) are each set aside for one CRA, split evenly: up to the
 * daily share of each day's new leads come from the CRA's own (PAGE), and nothing else hands them out or moves them.
 */
class ExclusiveLeads
{
    public const LEFTOVER = 'leftover';

    public const HIGH_VALUE = 'high_value';

    public const HANDLED = 'handled';

    /** A customer no CRA has sold to whose latest order one of her FSA accounts sold (ExclusiveFsaCustomers): hers alone. */
    public const FSA = 'fsa';

    public const RANDOM = 'random';

    /** A lead a supervisor gave her by tagging its POS order (ExclusiveLeadTagging): hers whatever the rules say. */
    public const TAGGED = 'tagged';

    /** A CRA's own POS sale (PosLeads): shown on the day, never part of the quota. */
    public const POS = 'pos';

    /**
     * A lead from an unpublished page's old orders set aside for the CRA (ExclusivePageLead, leads:import-page): up to the
     * daily share of the day's new leads, ahead of the rest. Hers whatever the ownership rules say.
     */
    public const PAGE = 'page';

    /**
     * A free buddy account's customer dealt out to the CRA (SharedBuddySplit, leads:split-shared-buddy): set aside like a
     * page lead (ExclusivePageLead with a SHARED_PREFIX page id), through the same daily share, newest delivery first.
     */
    public const SHARED = 'shared';

    /** ExclusivePageLead page id prefix of a free buddy's split, e.g. "buddy:FRANCIS GONZALES". */
    public const SHARED_PREFIX = 'buddy:';

    /** recheck()'s groups: another CRA owns the customer, and the lead is untouched or already contacted. */
    public const OWNED_UNTOUCHED = 'owned_untouched';

    public const OWNED_CONTACTED = 'owned_contacted';

    /** recheck()'s groups: CRD leads with no reason to be theirs, on their current list or held from before it. */
    public const CRD_ON_LIST = 'crd_on_list';

    public const CRD_OLDER = 'crd_older';

    /**
     * recheck()'s groups from fsd_accounts_only_from: untouched FSD leads she holds, and FSD leads held for her days ahead,
     * whose customer isn't hers (not her buddy accounts' customer on a CRA page, ExclusiveFsaCustomers).
     */
    public const FSD_NOT_BUDDY = 'fsd_not_buddy';

    public const FSD_HELD_NOT_BUDDY = 'fsd_held_not_buddy';

    /** Pool leads hold() reads at a time. */
    private const HOLD_BATCH = 2000;

    /** Priority order of a day's list. */
    public const PRIORITY = [self::LEFTOVER, self::TAGGED, self::SHARED, self::PAGE, self::HIGH_VALUE, self::HANDLED, self::FSA, self::RANDOM];

    public function __construct(private HighValueCustomers $highValue) {}

    /**
     * Bring every exclusive CRA's lists up to date through $day.
     *
     * @return array<string, int> CRA name => leads added to $day
     */
    public function sync(CarbonImmutable $day): array
    {
        // A CRA whose stint ended (moved back to the Segmentation Tracker) holds nothing for days ahead any more.
        ExclusiveReservedLead::whereNotIn('user_id', User::exclusiveOn($day)->select('id'))->delete();

        return LeadGenerator::cras()
            ->filter(fn (User $cra) => $cra->isExclusiveOn($day))
            ->mapWithKeys(fn (User $cra) => [$cra->displayName() => $this->syncCra($cra, $day)])
            ->all();
    }

    /**
     * Record the month's earlier days as the CRA had them, then build $day. Running it again only adds what is missing.
     *
     * @return int leads added to $day
     */
    public function syncCra(User $cra, CarbonImmutable $day): int
    {
        $day = $day->startOfDay();

        if (! $cra->isExclusiveOn($day)) {
            return 0;
        }

        return Cache::lock("exclusive-leads-{$cra->id}", 300)->get(function () use ($cra, $day) {
            for ($past = $day->startOfMonth()->max($cra->exclusive_from); $past->lessThan($day); $past = $past->addDay()) {
                $this->recordExisting($cra, $past);
            }

            return $this->build($cra, $day);
        }) ?: 0;
    }

    /**
     * @return int leads added to $day
     */
    private function build(User $cra, CarbonImmutable $day): int
    {
        $added = $this->recordExisting($cra, $day);

        if ($day->lessThan(self::buildFrom())) {
            return $added;
        }

        $isFlat = ! $day->lessThan(self::flatMonthFrom());
        $room = max(0, $isFlat ? $this->newLeadsRoom($cra, $day) : self::quotaFor($day) - $this->listedOn($cra, $day)->count());
        $onToday = $this->listedOn($cra, $day)->pluck('lead_id');
        $hasWork = $room > 0
            || ($isFlat && ($this->leftovers($cra, $day)->whereNotIn('id', $onToday)->exists()
                || Cache::add("exclusive-reserved-{$cra->id}-{$day->toDateString()}", true, now()->addDay())));

        if (! $hasWork) {
            return $added;
        }

        if ($isFlat) {
            $this->capLeftovers($cra, $day);
        }
        $this->releaseLeftovers($cra, $day);

        // From fsd_accounts_only_from, FSD leads come only from the CRA's FSD accounts: random leads held earlier go back.
        if (self::fsdFromAccountsOnly($day)) {
            ExclusiveReservedLead::where('user_id', $cra->id)->where('source', self::RANDOM)->delete();
        }

        // The day's new leads come from those held for her: hold up to autoHold() first.
        if ($isFlat) {
            $this->hold($cra, $day, self::autoHold() - ExclusiveReservedLead::where('user_id', $cra->id)->count());
            // Once a day: it reads the CRA's fresh pool leads, and the list builds every hour.
            if (self::freshestFirst($cra) && Cache::add("exclusive-fresh-swap-{$cra->id}-{$day->toDateString()}", true, now()->addDay())) {
                $this->swapInFresh($cra, $day);
            }
        }

        ['picks' => $picks, 'upcoming' => $upcoming, 'looked' => $looked] = $this->pick($cra, $day, $room, $isFlat);
        $this->hand($cra, $day, $picks);

        if ($isFlat) {
            $this->reserve($cra, $day, $upcoming, $looked);
            // Keep autoHold() leads held for the days ahead; a supervisor holds more with hold() (Load 500 more).
            $this->hold($cra, $day, self::autoHold() - ExclusiveReservedLead::where('user_id', $cra->id)->count());
            $this->releaseExcessHeld($cra, $day);
        }

        return $added + $picks->count();
    }

    /**
     * The day's list, POS sales left out.
     *
     * @return Builder<ExclusiveListLead>
     */
    private function listedOn(User $cra, CarbonImmutable $day): Builder
    {
        return ExclusiveListLead::where('user_id', $cra->id)->whereDate('list_date', $day)->where('source', '!=', self::POS);
    }

    /**
     * How many new leads the day can still hand out: its quota less the new leads it has, within what's left of the month's target.
     */
    private function newLeadsRoom(User $cra, CarbonImmutable $day): int
    {
        $newToday = $this->listedOn($cra, $day)->where('source', '!=', self::LEFTOVER)->count();
        $remaining = $this->monthRemaining($cra, $day);

        if (! self::splitsLeftovers($day)) {
            return min(self::quotaFor($day) - $newToday, $remaining);
        }

        // The month's new leads spread evenly over its days left, today included, at most the quota a day.
        return min(self::quotaFor($day), $this->dayShare($remaining + $newToday, $day)) - $newToday;
    }

    /**
     * A day's even share of $newLeft new leads over the month's days left from $day (today included).
     */
    private function dayShare(int $newLeft, CarbonImmutable $day): int
    {
        [, $to] = $this->leadDaysOfMonth($day);

        return (int) ceil(max(0, $newLeft) / max(1, (int) $day->diffInDays($to) + 1));
    }

    /**
     * What's left of the month's target of different leads, by the leads still theirs on the month's lists. From
     * leftover_split_from, what's left of its new leads: the target less the leftover share (leftoverShare) and the new
     * leads listed so far.
     */
    private function monthRemaining(User $cra, CarbonImmutable $day): int
    {
        [$from, $to] = $this->leadDaysOfMonth($day);
        $target = ExclusiveLimits::on(WorkingDate::realDayFor($day))['month_target'];
        $different = ExclusiveListLead::where('user_id', $cra->id)
            ->whereNotIn('source', self::splitsLeftovers($day) ? [self::POS, self::LEFTOVER] : [self::POS])
            ->whereDate('list_date', '>=', $from)->whereDate('list_date', '<=', $to)
            ->whereIn('lead_id', Lead::where('assigned_to', $cra->id)->select('id'))
            ->distinct()->count('lead_id');

        return $target - (self::splitsLeftovers($day) ? $this->leftoverShare($cra, $day) : 0) - $different;
    }

    /**
     * How much of the month's target the leftovers carried into its first day fill: all of them, up to
     * leftover_share_percent of the target.
     */
    private function leftoverShare(User $cra, CarbonImmutable $day): int
    {
        [$from] = $this->leadDaysOfMonth($day);
        $carried = ExclusiveListLead::where('user_id', $cra->id)->whereDate('list_date', $from)->where('source', self::LEFTOVER)->count();

        return min($carried, self::leftoverCap($day));
    }

    /** The most of the month's target leftovers fill (leftover_share_percent of it). */
    public static function leftoverCap(CarbonImmutable $leadDay): int
    {
        return (int) floor(ExclusiveLimits::on(WorkingDate::realDayFor($leadDay))['month_target'] * (int) config('exclusive_leads.leftover_share_percent') / 100);
    }

    /** Whether lead day $leadDay's month splits its target between leftovers and new leads (leftover_split_from). */
    public static function splitsLeftovers(CarbonImmutable $leadDay): bool
    {
        $from = config('exclusive_leads.leftover_split_from');

        return $from !== null && WorkingDate::realDayFor($leadDay)->toDateString() >= $from;
    }

    /**
     * The leftovers carried into the month's first day past its leftover share: the oldest on her lists stay hers, the
     * rest that nobody has worked go back to the pool (to the CRA who owns the customer, if another) and stay off her for
     * the month. Her High AOV / VIP and handled customers, leads a supervisor tagged in and her page leads stay. Their
     * POS tag comes off with the tag sync (ExclusiveLeadTagging::untagLeft).
     *
     * @return int leads let go
     */
    public function capLeftovers(User $cra, CarbonImmutable $day): int
    {
        if (! self::splitsLeftovers($day)) {
            return 0;
        }

        [$from] = $this->leadDaysOfMonth($day);
        $carried = ExclusiveListLead::where('user_id', $cra->id)->whereDate('list_date', $from)->where('source', self::LEFTOVER)->pluck('lead_id');
        $cap = self::leftoverCap($day);
        if ($carried->count() <= $cap) {
            return 0;
        }

        // Oldest first: the first day each was on her lists.
        $extra = $carried->chunk(1000)->flatMap(fn (Collection $ids) => ExclusiveListLead::where('user_id', $cra->id)->whereIn('lead_id', $ids->all())
            ->groupBy('lead_id')->selectRaw('lead_id, min(list_date) as first_day')->get())
            ->sortBy(fn ($row) => [(string) $row->first_day, (int) $row->lead_id])
            ->slice($cap)->pluck('lead_id');

        $leads = $extra->chunk(1000)->flatMap(fn (Collection $ids) => Lead::whereIn('id', $ids->all())->where('assigned_to', $cra->id)->untouched()
            ->whereNotIn('id', $this->taggedIn($cra))->whereNotIn('id', $this->pageLeadsOf($cra))
            ->get(['id', 'assigned_to', 'phone_number', 'product_name', 'listed_on', 'est_out_of_stock_date', 'lead_type']));
        if ($leads->isEmpty()) {
            return 0;
        }

        $classify = $this->classifier($cra, $day, $leads);
        $moves = $leads->map(fn (Lead $lead) => ['lead' => $lead, 'classified' => $classify($lead)])
            ->reject(fn (array $move) => in_array($move['classified']['source'], [self::HIGH_VALUE, self::HANDLED], true))
            ->map(fn (array $move) => ['lead' => $move['lead'], 'to' => $move['classified']['owner'] !== $cra->id ? $move['classified']['owner'] : null])
            ->values();
        $now = now();

        DB::transaction(function () use ($cra, $day, $moves, $now) {
            $this->release($cra, $day, $moves);
            foreach ($moves->chunk(500) as $chunk) {
                $ids = $chunk->map(fn (array $move) => $move['lead']->id)->values()->all();
                ExclusiveReservedLead::where('user_id', $cra->id)->whereIn('lead_id', $ids)->delete();
                ExclusiveRemovedLead::insertOrIgnore(array_map(fn (int $id) => [
                    'user_id' => $cra->id, 'lead_id' => $id, 'removed_by' => null, 'via' => ExclusiveRemovedLead::VIA_CAP, 'created_at' => $now, 'updated_at' => $now,
                ], $ids));
            }
        });

        return $moves->count();
    }

    /**
     * The leads taken off the CRA for good, and those let go past the leftover share in $day's month (capLeftovers).
     *
     * @return Builder<ExclusiveRemovedLead>
     */
    private function removedFrom(User $cra, CarbonImmutable $day): Builder
    {
        $monthStart = CarbonImmutable::parse(WorkingDate::realDayFor($day)->startOfMonth()->toDateString(), config('segmentation.timezone'));

        return ExclusiveRemovedLead::where('user_id', $cra->id)
            ->where(fn (Builder $q) => $q->where('via', '!=', ExclusiveRemovedLead::VIA_CAP)->orWhere('created_at', '>=', $monthStart->utc()))
            ->select('lead_id');
    }

    /**
     * How far the leads in the tracker fall short of the month's target of different leads, once $day's list and what can
     * be held for the days ahead are counted.
     */
    public function monthShortfall(User $cra, CarbonImmutable $day): int
    {
        ['picks' => $picks, 'upcoming' => $upcoming] = $this->pick($cra, $day, max(0, $this->newLeadsRoom($cra, $day)), true);

        return max(0, $this->monthRemaining($cra, $day) - $picks->where('source', '!=', self::LEFTOVER)->count() - $upcoming->count());
    }

    /**
     * The first and last lead days of the real month $leadDay is worked in.
     *
     * @return array{CarbonImmutable, CarbonImmutable}
     */
    private function leadDaysOfMonth(CarbonImmutable $leadDay): array
    {
        $real = WorkingDate::realDayFor($leadDay);

        return [WorkingDate::leadDayFor($real->startOfMonth()->startOfDay()), WorkingDate::leadDayFor($real->endOfMonth()->startOfDay())];
    }

    /**
     * Hold these leads for the days ahead, in place of what was held among $looked (the held leads pick() read): those
     * picked for the day or no longer qualifying go free; held leads it didn't read stay held.
     *
     * @param  Collection<int, array{lead: Lead, source: string}>  $upcoming
     * @param  list<int>  $looked  lead ids
     */
    private function reserve(User $cra, CarbonImmutable $day, Collection $upcoming, array $looked): void
    {
        $month = WorkingDate::realDayFor($day)->startOfMonth()->toDateString();
        $now = now();
        $held = $upcoming->pluck('lead.id')->flip();

        DB::transaction(function () use ($cra, $month, $now, $held, $upcoming, $looked) {
            $gone = ExclusiveReservedLead::where('user_id', $cra->id)->whereIn('lead_id', $looked)->get(['id', 'lead_id'])
                ->reject(fn (ExclusiveReservedLead $reserved) => isset($held[$reserved->lead_id]))->pluck('id');
            foreach ($gone->chunk(500) as $ids) {
                ExclusiveReservedLead::whereIn('id', $ids->all())->delete();
            }

            foreach ($upcoming->chunk(500) as $chunk) {
                ExclusiveReservedLead::insertOrIgnore($chunk->map(fn (array $pick) => [
                    'user_id' => $cra->id, 'month' => $month, 'lead_id' => $pick['lead']->id, 'source' => $pick['source'],
                    'created_at' => $now, 'updated_at' => $now,
                ])->values()->all());
            }

            // Only rows on another month: the rest already say this month (rewriting them was millions of updates).
            ExclusiveReservedLead::where('user_id', $cra->id)
                ->where('month', '!=', $month)
                ->update(['month' => $month]);
        });
    }

    /**
     * The month's lists and the leads held for its days ahead never add up to more than its target: held leads past what's
     * left of it are let go, the latest held first. Only FSD leads in the pool that nobody has catered and whose customer
     * isn't hers (no High AOV / VIP or handled customer of hers): leads rightfully hers stay held, even past the target.
     * A lead let go goes back to the pool, and its POS tag comes off (ExclusiveLeadTagging::untagLeft).
     *
     * @return int leads let go
     */
    private function releaseExcessHeld(User $cra, CarbonImmutable $day): int
    {
        $excess = ExclusiveReservedLead::where('user_id', $cra->id)->count() - max(0, $this->monthRemaining($cra, $day));
        if ($excess <= 0) {
            return 0;
        }

        $candidates = Lead::whereIn('id', ExclusiveReservedLead::where('user_id', $cra->id)->select('lead_id'))
            ->whereNull('assigned_to')->where('lead_type', Lead::TYPE_FSD)->unprocessed()->whereNull('contact_time')
            ->get(['id', 'assigned_to', 'phone_number', 'product_name', 'lead_type']);
        $classify = $this->classifier($cra, $day, $candidates);
        $notHers = $candidates->filter(fn (Lead $lead) => $classify($lead)['source'] === self::RANDOM)->pluck('id')->flip();

        $ids = ExclusiveReservedLead::where('user_id', $cra->id)->orderByDesc('id')->get(['id', 'lead_id'])
            ->filter(fn (ExclusiveReservedLead $held) => isset($notHers[$held->lead_id]))
            ->take($excess)->pluck('id');

        foreach ($ids->chunk(500) as $chunk) {
            ExclusiveReservedLead::whereIn('id', $chunk->all())->delete();
        }

        return $ids->count();
    }

    /** Leads kept held for an exclusive CRA's days ahead without anyone asking (config exclusive_leads.auto_hold). */
    public static function autoHold(): int
    {
        return (int) config('exclusive_leads.auto_hold');
    }

    /** Leads one "Load more" holds (config exclusive_leads.hold_step). */
    public static function holdStep(): int
    {
        return (int) config('exclusive_leads.hold_step');
    }

    /**
     * A supervisor's "Load more": hold up to $count more pool leads for the CRA's days ahead (hold()), one run at a time.
     *
     * @return int|null leads held, null when the CRA's list is being built right now
     */
    public function holdMore(User $cra, CarbonImmutable $day, int $count): ?int
    {
        $held = Cache::lock("exclusive-leads-{$cra->id}", 300)->get(fn () => $this->hold($cra, $day->startOfDay(), $count));

        return $held === false ? null : (int) $held;
    }

    /**
     * How many leads are held for the CRA's days ahead, and the most there can be: what's left of the month's target.
     *
     * @return array{held: int, most: int}
     */
    public function holding(User $cra, CarbonImmutable $day): array
    {
        $held = ExclusiveReservedLead::where('user_id', $cra->id)->count();

        return ['held' => $held, 'most' => max($held, $this->monthRemaining($cra, $day->startOfDay()))];
    }

    /**
     * Hold up to $count more unassigned pool leads for the CRA's days ahead, never past what's left of the month's target.
     * The pool is read HOLD_BATCH leads at a time, oldest delivery first, until enough qualify, so it never has to fit in
     * memory at once. As pick() takes them: the CRA's own customers, else FSD leads of her niche's products whose customer
     * no CRA owns; never one held for another CRA, already on her lists this month, or whose customer bought again.
     *
     * @return int leads held
     */
    private function hold(User $cra, CarbonImmutable $day, int $count): int
    {
        if ($day->lessThan(self::flatMonthFrom())) {
            return 0;
        }

        $count = min($count, $this->monthRemaining($cra, $day) - ExclusiveReservedLead::where('user_id', $cra->id)->count());
        if ($count <= 0) {
            return 0;
        }

        $columns = ['id', 'assigned_to', 'phone_number', 'product_name', 'delivered_date', 'listed_on', 'est_out_of_stock_date', 'lead_type', 'customer_tag'];
        $phoneOf = fn (Lead $lead) => LeadGenerator::normalizePhone((string) $lead->phone_number);
        [$monthStart] = $this->leadDaysOfMonth($day);
        $listedThisMonth = ExclusiveListLead::where('user_id', $cra->id)
            ->whereDate('list_date', '>=', $monthStart)->whereDate('list_date', '<=', $day)->pluck('lead_id')->flip();
        $niches = NicheRules::current();
        $pool = Lead::withoutPosSales()->whereNull('assigned_to')->unprocessed()->whereDate('listed_on', '<=', $day)
            ->whereNotIn('id', ExclusiveReservedLead::select('lead_id'))
            ->whereNotIn('id', ExclusivePageLead::select('lead_id'))
            ->whereNotIn('id', $this->removedFrom($cra, $day));
        // A freshest-first CRA's held leads fill newest delivery first; everyone else's oldest first.
        $pool = self::freshestFirst($cra) ? $pool->orderByDesc('delivered_date')->orderBy('id') : $pool->orderBy('delivered_date')->orderBy('id');
        $found = [];

        // Her own customers first (High AOV / VIP, handled, her FSA accounts' customers: nobody else gets those), then
        // random FSD leads. The second pass runs only when the first leaves room, and not from fsd_accounts_only_from.
        foreach (self::fsdFromAccountsOnly($day) ? [false] : [false, true] as $isRandomPass) {
            for ($offset = 0; count($found) < $count; $offset += self::HOLD_BATCH) {
                $batch = (clone $pool)->offset($offset)->limit(self::HOLD_BATCH)->get($columns);
                $leads = app(BacklogFill::class)->withoutReordered($batch, $phoneOf);
                $classify = $this->classifier($cra, $day, $leads);

                foreach ($leads as $lead) {
                    ['owner' => $owner, 'source' => $source] = $classify($lead);
                    $skip = isset($found[$lead->id]) || isset($listedThisMonth[$lead->id]) || ($owner !== null && $owner !== $cra->id)
                        || ($source === self::RANDOM) !== $isRandomPass
                        || ($source === self::RANDOM && ($lead->lead_type !== Lead::TYPE_FSD || ! $niches->allows($cra->id, $lead->product_name)));

                    if (! $skip && count($found) < $count) {
                        $found[$lead->id] = $source;
                    }
                }

                if ($batch->count() < self::HOLD_BATCH) {
                    break;
                }
            }
        }

        $month = WorkingDate::realDayFor($day)->startOfMonth()->toDateString();
        $now = now();
        foreach (array_chunk($found, 500, true) as $chunk) {
            ExclusiveReservedLead::insertOrIgnore(array_map(fn (int $leadId, string $source) => [
                'user_id' => $cra->id, 'month' => $month, 'lead_id' => $leadId, 'source' => $source, 'created_at' => $now, 'updated_at' => $now,
            ], array_keys($chunk), $chunk));
        }

        return count($found);
    }

    /**
     * Put on the day's list the leads the CRA holds for it, and those moved off it since (LeadMove), which the day keeps.
     *
     * @return int rows added
     */
    private function recordExisting(User $cra, CarbonImmutable $day): int
    {
        $onList = ExclusiveListLead::where('user_id', $cra->id)->whereDate('list_date', $day)->pluck('lead_id');
        $columns = ['id', 'order_id', 'phone_number', 'product_name'];

        $leads = Lead::where('assigned_to', $cra->id)->whereDate('listed_on', $day)->whereNotIn('id', $onList)->get($columns)
            ->concat(Lead::whereIn('id', LeadMove::where('assigned_to', $cra->id)->whereDate('listed_on', $day)->select('lead_id'))->whereNotIn('id', $onList)->get($columns))
            ->unique('id');

        // Once she also caters Pancake leads, her own POS sales are normal sales and stay off her exclusive list.
        if (! WorkingDate::realDayFor($day)->lessThan(self::pancakeLeadsFrom())) {
            $leads = $leads->reject(fn (Lead $lead) => str_starts_with($lead->order_id, Lead::POS_PREFIX));
        }

        // Another CRA's High AOV / VIP customers stay theirs: even the CRA's own sale to one doesn't go on the list.
        $highValueCras = rescue(fn () => $this->highValue->crasFor(
            $leads->map(fn (Lead $lead) => LeadGenerator::normalizePhone((string) $lead->phone_number))->filter()->unique()->values()->all(),
        ), []);
        $leads = $leads->reject(fn (Lead $lead) => ($highValueCras[LeadGenerator::normalizePhone((string) $lead->phone_number)] ?? $cra->id) !== $cra->id);

        if ($leads->isEmpty()) {
            return 0;
        }

        $classify = $this->classifier($cra, $day, $leads);

        $this->addToList($cra, $day, $leads->mapWithKeys(fn (Lead $lead) => [
            $lead->id => str_starts_with($lead->order_id, Lead::POS_PREFIX) ? self::POS : $classify($lead)['source'],
        ])->all());

        return $leads->count();
    }

    /**
     * The day's leads in priority order: $room in all, or on a flat month every leftover plus $room new ones, and the
     * qualifying leads after those, up to what's left of the month's target, for the days ahead.
     *
     * @return array{picks: Collection<int, array{lead: Lead, source: string}>, upcoming: Collection<int, array{lead: Lead, source: string}>, looked: list<int>}
     */
    private function pick(User $cra, CarbonImmutable $day, int $room, bool $isFlat): array
    {
        $columns = ['id', 'assigned_to', 'phone_number', 'product_name', 'delivered_date', 'listed_on', 'est_out_of_stock_date', 'lead_type', 'customer_tag'];
        $phoneOf = fn (Lead $lead) => LeadGenerator::normalizePhone((string) $lead->phone_number);
        $backlog = app(BacklogFill::class);

        // Already on a list this month: only the leftover step lists a lead again.
        [$monthStart] = $this->leadDaysOfMonth($day);
        $listedThisMonth = ExclusiveListLead::where('user_id', $cra->id)
            ->whereDate('list_date', '>=', $monthStart)->whereDate('list_date', '<=', $day)
            ->pluck('lead_id')->flip();
        $onToday = ExclusiveListLead::where('user_id', $cra->id)->whereDate('list_date', $day)->pluck('lead_id');

        $leftovers = $backlog->withoutReordered($this->leftovers($cra, $day)->whereNotIn('id', $onToday)->orderBy('listed_on')->orderBy('id')->get($columns), $phoneOf);
        $leftoverIds = $leftovers->pluck('id')->flip();

        // Waiting: the unassigned leads held for the CRA (hold()) and the day's own unassigned leads not held for another
        // exclusive CRA, and the CRA's own untouched backlog of earlier days. The rest of the pool is read only by hold(),
        // a batch at a time: it holds tens of thousands of leads, too many for one run. A lead another CRA holds is never taken.
        // Only the first autoHold() of them (the oldest held): the day takes far fewer, and a month can hold thousands.
        $heldLimit = max(self::autoHold(), 2 * $room);
        $held = self::freshestFirst($cra)
            ? Lead::whereIn('id', ExclusiveReservedLead::where('user_id', $cra->id)->select('lead_id'))
                ->orderByDesc('delivered_date')->orderBy('id')->limit($heldLimit)->pluck('id')->all()
            : ExclusiveReservedLead::where('user_id', $cra->id)->orderBy('id')->limit($heldLimit)->pluck('lead_id')->all();
        $waiting = Lead::withoutPosSales()->whereDate('listed_on', '<=', $day)
            ->whereNotIn('id', ExclusiveReservedLead::where('user_id', '!=', $cra->id)->select('lead_id'))
            ->whereNotIn('id', ExclusivePageLead::select('lead_id'))
            ->whereNotIn('id', $this->removedFrom($cra, $day))
            ->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->whereNull('assigned_to')->unprocessed()
                ->where(fn (Builder $q) => $q->whereIn('id', $held)->orWhereDate('listed_on', $day)))
                ->orWhere(fn (Builder $q) => $q->whereDate('listed_on', '<', $day)->where('assigned_to', $cra->id)->untouched()))
            ->orderBy('listed_on')->orderBy('id')->get($columns);
        $waiting = $backlog->withoutReordered($waiting, $phoneOf);

        $classify = $this->classifier($cra, $day, $waiting);
        $niches = NicheRules::current();
        $tiers = [self::HIGH_VALUE => [], self::HANDLED => [], self::FSA => [], self::RANDOM => []];
        $sourceOf = [];
        $randomOff = self::fsdFromAccountsOnly($day);

        foreach ($waiting as $lead) {
            ['owner' => $owner, 'source' => $source] = $classify($lead);

            $skip = isset($listedThisMonth[$lead->id]) || isset($leftoverIds[$lead->id])
                || ($owner !== null && $owner !== $cra->id)
                || ($source === self::RANDOM && ($randomOff || $lead->lead_type !== Lead::TYPE_FSD || ! $niches->allows($cra->id, $lead->product_name)));

            if (! $skip) {
                $tiers[$source][] = $lead;
                $sourceOf[$lead->id] = $source;
            }
        }

        $inOrder = fn (array $leads) => collect($leads)->sortBy(fn (Lead $lead) => [
            $lead->listed_on->isSameDay($day) ? 0 : 1,
            $lead->lead_type === Lead::TYPE_CRD ? 0 : 1,
            $lead->delivered_date->toDateString(),
            $lead->id,
        ])->values();

        // A freshest-first CRA (config exclusive_leads.freshest_first): their own customers, handled or a buddy's, newest
        // delivery first as one group, with last_products at the end.
        if (self::freshestFirst($cra)) {
            $last = self::lastProducts();
            $inOrder = fn (array $leads) => collect($leads)->sortBy(fn (Lead $lead) => [
                isset($last[mb_strtolower(trim((string) $lead->product_name))]) ? 1 : 0,
                -1 * $lead->delivered_date->getTimestamp(),
                $lead->id,
            ])->values();
            $tiers[self::HANDLED] = [...$tiers[self::HANDLED], ...$tiers[self::FSA]];
            $tiers[self::FSA] = [];
        }

        $carried = $leftovers->map(fn (Lead $lead) => ['lead' => $lead, 'source' => self::LEFTOVER]);
        // The day's share of the CRA's set-aside leads first (a free buddy's split, a page's), within the day's room, so it
        // never holds them for days ahead.
        $shared = $this->sharedLeadIds($cra);
        $page = $this->pageLeads($cra, $day, min($room, self::pageDailyShare()), $listedThisMonth, $columns)
            ->map(fn (Lead $lead) => ['lead' => $lead, 'source' => isset($shared[$lead->id]) ? self::SHARED : self::PAGE]);
        $new = $page->concat(collect([self::HIGH_VALUE, self::HANDLED, self::FSA, self::RANDOM])
            ->flatMap(fn (string $source) => $inOrder($tiers[$source])->map(fn (Lead $lead) => ['lead' => $lead, 'source' => $sourceOf[$lead->id] ?? $source])))
            ->values();

        if (! $isFlat) {
            return ['picks' => $carried->concat($new)->take($room)->values(), 'upcoming' => collect(), 'looked' => $held];
        }

        return [
            'picks' => $carried->concat($new->take($room))->values(),
            'upcoming' => $new->slice($room)->take(max(0, $this->monthRemaining($cra, $day) - min($room, $new->count())))->values(),
            // Held leads read, and the day's own pool leads: reserve() frees only among these.
            'looked' => [...$held, ...$waiting->pluck('id')->all()],
        ];
    }

    /**
     * What they didn't cater on their last list day.
     *
     * @return Builder<Lead>
     */
    private function leftovers(User $cra, CarbonImmutable $day): Builder
    {
        $lastListDay = ExclusiveListLead::where('user_id', $cra->id)->whereDate('list_date', '<', $day)->where('source', '!=', self::POS)->max('list_date');

        return Lead::where('assigned_to', $cra->id)
            ->whereIn('id', ExclusiveListLead::where('user_id', $cra->id)->whereDate('list_date', $lastListDay ?? '1000-01-01')->select('lead_id'))
            ->withoutPosSales()->unprocessed()->notConverted();
    }

    /**
     * Up to $count of the page leads set aside for the CRA (ExclusivePageLead), newest delivery first: still in the pool and
     * not caught up on, not on her lists this month, not taken off her, whose customer hasn't bought again and isn't
     * another CRA's High AOV / VIP customer.
     *
     * @param  Collection<int, int>  $listedThisMonth  lead id => index
     * @param  list<string>  $columns
     * @return Collection<int, Lead>
     */
    private function pageLeads(User $cra, CarbonImmutable $day, int $count, Collection $listedThisMonth, array $columns): Collection
    {
        if ($count <= 0) {
            return collect();
        }

        $phoneOf = fn (Lead $lead) => LeadGenerator::normalizePhone((string) $lead->phone_number);
        $query = Lead::whereIn('id', ExclusivePageLead::where('user_id', $cra->id)->select('lead_id'))
            ->whereNull('assigned_to')->unprocessed()->whereDate('listed_on', '<=', $day)
            ->whereNotIn('id', $this->removedFrom($cra, $day))
            ->orderByDesc('delivered_date')->orderBy('id');
        $found = collect();

        // A few times the share at a time: some are skipped (bought again, another CRA's High AOV / VIP).
        for ($offset = 0; $found->count() < $count; $offset += 4 * $count) {
            $batch = (clone $query)->offset($offset)->limit(4 * $count)->get($columns);
            $leads = app(BacklogFill::class)->withoutReordered($batch, $phoneOf)
                ->reject(fn (Lead $lead) => isset($listedThisMonth[$lead->id]));
            $highValueCras = rescue(fn () => $this->highValue->crasFor($leads->map($phoneOf)->filter()->unique()->values()->all()), []);

            $found = $found->concat($leads->reject(fn (Lead $lead) => ($highValueCras[$phoneOf($lead)] ?? $cra->id) !== $cra->id));

            if ($batch->count() < 4 * $count) {
                break;
            }
        }

        return $found->take($count)->values();
    }

    /** The most of a day's new leads that come from the CRA's page leads (config exclusive_leads.page_leads.daily_share). */
    public static function pageDailyShare(): int
    {
        return max(0, (int) config('exclusive_leads.page_leads.daily_share'));
    }

    /**
     * Whether the CRA's own customers come freshest first (config exclusive_leads.freshest_first.cras).
     */
    public static function freshestFirst(User $cra): bool
    {
        return in_array($cra->id, array_map('intval', (array) config('exclusive_leads.freshest_first.cras', [])), true);
    }

    /**
     * Products a freshest-first CRA gets last, lower-cased for lookups.
     *
     * @return array<string, true>
     */
    public static function lastProducts(): array
    {
        return collect((array) config('exclusive_leads.freshest_first.last_products', []))
            ->mapWithKeys(fn (string $name) => [mb_strtolower(trim($name)) => true])->all();
    }

    /**
     * The CRA's set-aside leads from a free buddy's split.
     *
     * @return array<int, int> lead id => index, to look up with isset()
     */
    private function sharedLeadIds(User $cra): array
    {
        return ExclusivePageLead::where('user_id', $cra->id)->where('page_id', 'like', self::SHARED_PREFIX.'%')->pluck('lead_id')->flip()->all();
    }

    /**
     * A freshest-first CRA's fresh customers swapped in for their oldest held leads, so the held pool (and the list it
     * feeds) runs newest delivery first without growing: each pool lead of theirs (High AOV / VIP, handled, their buddy's
     * customer) delivered in the last fresh_days, newer than their oldest held lead, is held in place of that one, up to
     * swap_per_run a day. Only leads of this CRA's are read or written: a held lead let go is still theirs by the rules,
     * so no other CRA can take it, and it can be held again later.
     *
     * @return int leads swapped in
     */
    public function swapInFresh(User $cra, CarbonImmutable $day): int
    {
        $most = (int) config('exclusive_leads.freshest_first.swap_per_run', 1000);
        $heldOldest = fn () => ExclusiveReservedLead::where('exclusive_reserved_leads.user_id', $cra->id)
            ->where('exclusive_reserved_leads.source', '!=', self::HIGH_VALUE)
            ->join('leads', 'leads.id', '=', 'exclusive_reserved_leads.lead_id')
            ->orderBy('leads.delivered_date')->orderBy('leads.id');
        $oldest = $heldOldest()->value('leads.delivered_date');
        if ($most <= 0 || $oldest === null) {
            return 0;
        }

        $since = max(substr((string) $oldest, 0, 10), $day->subDays((int) config('exclusive_leads.freshest_first.fresh_days', 120))->toDateString());
        $columns = ['id', 'assigned_to', 'phone_number', 'product_name', 'delivered_date', 'listed_on', 'est_out_of_stock_date', 'lead_type', 'customer_tag'];
        $phoneOf = fn (Lead $lead) => LeadGenerator::normalizePhone((string) $lead->phone_number);
        [$monthStart] = $this->leadDaysOfMonth($day);
        $listedThisMonth = ExclusiveListLead::where('user_id', $cra->id)
            ->whereDate('list_date', '>=', $monthStart)->whereDate('list_date', '<=', $day)->pluck('lead_id')->flip();
        $pool = Lead::withoutPosSales()->whereNull('assigned_to')->unprocessed()->whereDate('listed_on', '<=', $day)
            ->whereDate('delivered_date', '>', $since)
            ->whereNotIn('id', ExclusiveReservedLead::select('lead_id'))
            ->whereNotIn('id', ExclusivePageLead::select('lead_id'))
            ->whereNotIn('id', $this->removedFrom($cra, $day))
            ->orderByDesc('delivered_date')->orderBy('id');
        $found = [];

        for ($offset = 0; count($found) < $most; $offset += self::HOLD_BATCH) {
            $batch = (clone $pool)->offset($offset)->limit(self::HOLD_BATCH)->get($columns);
            $leads = app(BacklogFill::class)->withoutReordered($batch, $phoneOf);
            $classify = $this->classifier($cra, $day, $leads);

            foreach ($leads as $lead) {
                ['owner' => $owner, 'source' => $source] = $classify($lead);
                if ($owner === $cra->id && $source !== self::RANDOM && ! isset($listedThisMonth[$lead->id]) && count($found) < $most) {
                    $found[$lead->id] = ['source' => $source, 'delivered' => $lead->delivered_date->toDateString()];
                }
            }

            if ($batch->count() < self::HOLD_BATCH) {
                break;
            }
        }

        if ($found === []) {
            return 0;
        }

        // The freshest found take the place of their oldest held leads, one for one, each only of a held lead delivered
        // before it.
        $freshIds = array_keys(collect($found)->sortByDesc('delivered')->all());
        $oldestRows = $heldOldest()->limit(count($freshIds))->get(['exclusive_reserved_leads.id', 'leads.delivered_date'])->values();
        $pairs = collect($freshIds)->take($oldestRows->count())->values()
            ->filter(fn (int $leadId, int $i) => substr((string) $oldestRows[$i]->delivered_date, 0, 10) < $found[$leadId]['delivered']);
        if ($pairs->isEmpty()) {
            return 0;
        }
        $letGo = $pairs->keys()->map(fn (int $i) => $oldestRows[$i]);
        $freshIds = $pairs->values()->all();
        $swaps = count($freshIds);

        $month = WorkingDate::realDayFor($day)->startOfMonth()->toDateString();
        $now = now();
        DB::transaction(function () use ($cra, $letGo, $freshIds, $found, $month, $now) {
            ExclusiveReservedLead::where('user_id', $cra->id)->whereIn('id', $letGo->pluck('id')->all())->delete();
            foreach (array_chunk($freshIds, 500) as $chunk) {
                ExclusiveReservedLead::insertOrIgnore(array_map(fn (int $leadId) => [
                    'user_id' => $cra->id, 'month' => $month, 'lead_id' => $leadId, 'source' => $found[$leadId]['source'], 'created_at' => $now, 'updated_at' => $now,
                ], $chunk));
            }
        });
        Log::info('Exclusive leads: fresh customers swapped in for the oldest held', ['user_id' => $cra->id, 'swapped' => $swaps, 'held' => $freshIds, 'let_go' => $letGo->pluck('id')->all()]);

        return $swaps;
    }

    /**
     * The page leads set aside for the CRA: the ownership rules never move these off them.
     *
     * @return Builder<ExclusivePageLead>
     */
    private function pageLeadsOf(User $cra): Builder
    {
        return ExclusivePageLead::where('user_id', $cra->id)->select('lead_id');
    }

    /**
     * Before leftovers carry over: an untouched one that isn't the CRA's by the rules leaves them (notHers). A lead someone
     * wrote on or tagged stays with them, as the backlog fill leaves it too, and so does one a supervisor gave her (TAGGED)
     * or one from her page share (PAGE).
     */
    private function releaseLeftovers(User $cra, CarbonImmutable $day): void
    {
        $leads = $this->leftovers($cra, $day)->untouched()->whereNotIn('id', $this->taggedIn($cra))->whereNotIn('id', $this->keptFromBefore($cra))
            ->whereNotIn('id', $this->pageLeadsOf($cra))
            ->get(['id', 'assigned_to', 'phone_number', 'product_name', 'listed_on', 'est_out_of_stock_date', 'lead_type']);
        $classify = $this->classifier($cra, $day, $leads);

        DB::transaction(fn () => $this->release($cra, $day, $leads->map(fn (Lead $lead) => $this->notHers($classify($lead), $lead, $day))->filter()));
    }

    /**
     * Leads the CRA already had on their list before exclusive_leads.keep_listed_before (a real day): they stay with
     * them whatever the rules say now (the rules then put them there), so leftover release never moves them.
     *
     * @return Builder<ExclusiveListLead>
     */
    public function keptFromBefore(User $cra): Builder
    {
        $before = config('exclusive_leads.keep_listed_before');

        return ExclusiveListLead::where('user_id', $cra->id)
            ->whereDate('list_date', '<', $before === null ? '1000-01-01' : WorkingDate::leadDayFor(CarbonImmutable::parse($before))->toDateString())
            ->select('lead_id');
    }

    /**
     * Give these leads back to the CRA they were taken from, on today's list as leftovers, off the CRA who has them now.
     *
     * @param  Collection<int, Lead>  $leads
     */
    public function giveBack(User $cra, CarbonImmutable $day, Collection $leads): void
    {
        DB::transaction(function () use ($cra, $day, $leads) {
            $now = now();
            foreach ($leads as $lead) {
                ExclusiveListLead::where('lead_id', $lead->id)->where('user_id', $lead->assigned_to)->whereDate('list_date', $day)->delete();
                $lead->transferTo($cra, null, $day);
                ExclusiveListLead::insertOrIgnore(['user_id' => $cra->id, 'list_date' => $day->toDateString(), 'lead_id' => $lead->id,
                    'source' => self::LEFTOVER, 'created_at' => $now, 'updated_at' => $now]);
            }
        });
    }

    /**
     * The leads a supervisor gave the CRA by tagging their POS order: the rules never take these off her.
     *
     * @return Builder<ExclusiveListLead>
     */
    private function taggedIn(User $cra): Builder
    {
        return ExclusiveListLead::where('user_id', $cra->id)->where('source', self::TAGGED)->select('lead_id');
    }

    /**
     * Where a lead goes if the rules don't make it the CRA's, null if they do: High AOV / VIP and handled customers stay,
     * as does an FSD lead no other CRA owns until fsd_accounts_only_from. A customer another CRA owns goes to that CRA; any
     * other CRD lead to the pool, and from fsd_accounts_only_from any other FSD lead too (not her buddy accounts' customer
     * on a CRA page, ExclusiveFsaCustomers).
     *
     * @param  array{owner: ?int, source: string}  $classified
     * @return array{lead: Lead, to: ?int}|null
     */
    private function notHers(array $classified, Lead $lead, CarbonImmutable $day): ?array
    {
        $randomFsdAllowed = $classified['owner'] === null && $lead->lead_type === Lead::TYPE_FSD && ! self::fsdFromAccountsOnly($day);

        if ($classified['source'] !== self::RANDOM || $randomFsdAllowed) {
            return null;
        }

        return ['lead' => $lead, 'to' => $classified['owner']];
    }

    /**
     * Take these leads off the CRA from $day on, and off $day's list: to their new CRA, or back to the pool when that CRA
     * is gone or there is none. Their old days keep counting them (LeadMove).
     *
     * @param  Collection<int, array{lead: Lead, to: ?int}>  $moves
     */
    private function release(User $cra, CarbonImmutable $day, Collection $moves): void
    {
        $active = LeadGenerator::cras()->keyBy('id');

        foreach ($moves as ['lead' => $lead, 'to' => $to]) {
            if ($to !== null && $active->has($to)) {
                $lead->transferTo($active[$to], null, $day);

                continue;
            }

            if ($lead->listed_on->lessThan($day)) {
                LeadMove::create(['lead_id' => $lead->id, 'assigned_to' => $cra->id, 'listed_on' => $lead->listed_on->toDateString(), 'moved_to' => $day->toDateString()]);
            }
            $lead->forceFill(['assigned_to' => null, 'assigned_at' => null])->save();
        }

        ExclusiveListLead::where('user_id', $cra->id)->whereDate('list_date', $day)
            ->whereIn('lead_id', $moves->map(fn (array $move) => $move['lead']->id)->all())->delete();
    }

    /**
     * Every open lead the CRA holds, on any day, checked against the rules: for putting right what was listed before them.
     * Leads with a purchase or on Reserve, on a status that doesn't carry over, and POS sales are left out. An FSD lead she
     * had on a list before exclusive_leads.keep_listed_before stays with her (keptFromBefore), as at the leftover release.
     *
     * @return array<string, Collection<int, array{lead: Lead, to: ?int}>>
     */
    public function recheck(User $cra, CarbonImmutable $day): array
    {
        $leads = Lead::where('assigned_to', $cra->id)->withoutPosSales()->notConverted()
            ->where(fn (Builder $q) => $q->whereNull('status')->orWhereIn('status', config('segmentation.carry_over_statuses')))
            ->where(fn (Builder $q) => $q->whereNull('repeat_purchase')->orWhereNotIn('repeat_purchase', Lead::reserveRepeatPurchases()))
            ->whereNotIn('id', $this->taggedIn($cra))->whereNotIn('id', $this->pageLeadsOf($cra))
            ->orderBy('listed_on')->orderBy('id')->get();
        $untouched = Lead::where('assigned_to', $cra->id)->untouched()->pluck('id')->flip();
        $onList = ExclusiveListLead::where('user_id', $cra->id)->whereDate('list_date', $day)->pluck('lead_id')->flip();
        $classify = $this->classifier($cra, $day, $leads);
        $kept = $this->keptFromBefore($cra)->pluck('lead_id')->flip();
        $groups = [self::OWNED_UNTOUCHED => collect(), self::OWNED_CONTACTED => collect(), self::CRD_ON_LIST => collect(), self::CRD_OLDER => collect(),
            self::FSD_NOT_BUDDY => collect(), self::FSD_HELD_NOT_BUDDY => collect()];

        foreach ($leads as $lead) {
            $move = $this->notHers($classify($lead), $lead, $day);
            $isUntouched = isset($untouched[$lead->id]);
            $group = match (true) {
                $move === null => null,
                $move['to'] !== null => $isUntouched ? self::OWNED_UNTOUCHED : self::OWNED_CONTACTED,
                ! $isUntouched => null,
                $lead->lead_type === Lead::TYPE_FSD => isset($kept[$lead->id]) ? null : self::FSD_NOT_BUDDY,
                isset($onList[$lead->id]) => self::CRD_ON_LIST,
                default => self::CRD_OLDER,
            };

            if ($group !== null) {
                $groups[$group]->push($move);
            }
        }

        if (self::fsdFromAccountsOnly($day)) {
            $held = Lead::whereIn('id', ExclusiveReservedLead::where('user_id', $cra->id)->select('lead_id'))
                ->whereNull('assigned_to')->where('lead_type', Lead::TYPE_FSD)
                ->get(['id', 'assigned_to', 'customer_name', 'phone_number', 'product_name', 'lead_type']);
            $classifyHeld = $this->classifier($cra, $day, $held);
            $groups[self::FSD_HELD_NOT_BUDDY] = $held->filter(fn (Lead $lead) => $classifyHeld($lead)['source'] === self::RANDOM)
                ->map(fn (Lead $lead) => ['lead' => $lead, 'to' => $classifyHeld($lead)['owner']])->values();
        }

        return $groups;
    }

    /**
     * Move what recheck() found, but for the older CRD leads, which were never on a list. FSD leads held for her that
     * aren't hers stop being held, back in the pool.
     *
     * @param  array<string, Collection<int, array{lead: Lead, to: ?int}>>  $found
     * @param  list<string>|null  $groups  only these of recheck()'s groups; null for all of them
     * @return int leads moved
     */
    public function applyRecheck(User $cra, CarbonImmutable $day, array $found, ?array $groups = null): int
    {
        $groups ??= [self::OWNED_UNTOUCHED, self::OWNED_CONTACTED, self::CRD_ON_LIST, self::FSD_NOT_BUDDY, self::FSD_HELD_NOT_BUDDY];
        $moves = collect(array_diff($groups, [self::CRD_OLDER, self::FSD_HELD_NOT_BUDDY]))->flatMap(fn (string $group) => $found[$group]);
        $unheld = in_array(self::FSD_HELD_NOT_BUDDY, $groups, true)
            ? $found[self::FSD_HELD_NOT_BUDDY]->map(fn (array $held) => $held['lead']->id)
            : collect();

        DB::transaction(function () use ($cra, $day, $moves, $unheld) {
            $this->release($cra, $day, $moves);
            foreach ($unheld->chunk(500) as $ids) {
                ExclusiveReservedLead::where('user_id', $cra->id)->whereIn('lead_id', $ids->all())->delete();
            }
        });

        return $moves->count() + $unheld->count();
    }

    /**
     * Leads a supervisor tagged for the CRA in POS: on $day's list from now, on top of its quota, whoever had them. A lead
     * she took off before comes back. They count toward the month's target like any other lead.
     *
     * @param  Collection<int, Lead>  $leads  open leads due by $day, not hers and not held for her
     * @return int leads added
     */
    public function addTagged(User $cra, CarbonImmutable $day, Collection $leads): int
    {
        $day = $day->startOfDay();
        if ($leads->isEmpty()) {
            return 0;
        }

        return Cache::lock("exclusive-leads-{$cra->id}", 300)->block(60, function () use ($cra, $day, $leads) {
            $ids = $leads->pluck('id')->all();
            $now = now();

            DB::transaction(function () use ($cra, $day, $leads, $ids, $now) {
                foreach ($leads->whereNotNull('assigned_to') as $lead) {
                    $lead->transferTo($cra, null, $day);
                }
                $this->addToList($cra, $day, array_fill_keys($leads->whereNotNull('assigned_to')->pluck('id')->all(), self::TAGGED));

                ExclusiveRemovedLead::where('user_id', $cra->id)->whereIn('lead_id', $ids)->delete();
                ExclusiveLeadTag::insertOrIgnore(array_map(fn (int $id) => [
                    'user_id' => $cra->id, 'lead_id' => $id, 'tagged_at' => $now, 'created_at' => $now, 'updated_at' => $now,
                ], $ids));
            });

            $this->hand($cra, $day, $leads->whereNull('assigned_to')->map(fn (Lead $lead) => ['lead' => $lead, 'source' => self::TAGGED])->values());

            return count($ids);
        });
    }

    /**
     * Take these leads off the CRA for good: one on her lists goes to the CRA who owns the customer, else back to the pool,
     * and one held for her days ahead is let go. Each is kept off her lists from then on (ExclusiveRemovedLead), and as
     * many others take their places, on $day's list or held, so the month still reaches its target.
     *
     * @param  Collection<int, Lead>  $leads  open leads assigned to or held for her
     * @param  string  $via  ExclusiveRemovedLead::VIA_*
     * @return int leads that took their places
     */
    public function takeOff(User $cra, CarbonImmutable $day, Collection $leads, ?User $by, string $via): int
    {
        $day = $day->startOfDay();
        if ($leads->isEmpty()) {
            return 0;
        }

        return Cache::lock("exclusive-leads-{$cra->id}", 300)->block(60, function () use ($cra, $day, $leads, $by, $via) {
            $listed = $leads->where('assigned_to', $cra->id)->values();
            $ids = $leads->pluck('id')->all();
            $classify = $this->classifier($cra, $day, $listed);
            $now = now();

            DB::transaction(function () use ($cra, $day, $listed, $ids, $classify, $by, $via, $now) {
                $this->release($cra, $day, $listed->map(function (Lead $lead) use ($cra, $classify) {
                    $owner = $classify($lead)['owner'];

                    return ['lead' => $lead, 'to' => $owner !== $cra->id ? $owner : null];
                }));

                ExclusiveReservedLead::where('user_id', $cra->id)->whereIn('lead_id', $ids)->delete();
                ExclusiveLeadTag::whereIn('lead_id', $ids)->delete();
                ExclusiveRemovedLead::insertOrIgnore(array_map(fn (int $id) => [
                    'user_id' => $cra->id, 'lead_id' => $id, 'removed_by' => $by?->id, 'via' => $via, 'created_at' => $now, 'updated_at' => $now,
                ], $ids));
            });

            return $this->replaceOnList($cra, $day, $listed->count()) + $this->hold($cra, $day, $leads->count() - $listed->count());
        });
    }

    /**
     * Hand $count new leads to $day's list on top of what it already has, in the usual priority, from those held for her.
     *
     * @return int leads handed
     */
    private function replaceOnList(User $cra, CarbonImmutable $day, int $count): int
    {
        if ($count <= 0 || $day->lessThan(self::flatMonthFrom())) {
            return 0;
        }

        $this->hold($cra, $day, $count);
        $picks = $this->pick($cra, $day, $count, true)['picks']->where('source', '!=', self::LEFTOVER)->take($count)->values();
        $this->hand($cra, $day, $picks);
        ExclusiveReservedLead::where('user_id', $cra->id)->whereIn('lead_id', $picks->pluck('lead.id')->all())->delete();

        return $picks->count();
    }

    /**
     * Assign the picks to the CRA on $day. A lead from an earlier day moves like the backlog fill's: that day keeps
     * counting it (LeadMove) and the hand-out is logged for Segmentation Productivity.
     *
     * @param  Collection<int, array{lead: Lead, source: string}>  $picks
     */
    private function hand(User $cra, CarbonImmutable $day, Collection $picks): void
    {
        if ($picks->isEmpty()) {
            return;
        }

        $date = $day->toDateString();
        $now = now();
        $leads = $picks->pluck('lead');
        $earlier = $leads->filter(fn (Lead $lead) => $lead->listed_on->lessThan($day));

        DB::transaction(function () use ($cra, $day, $date, $now, $picks, $leads, $earlier) {
            foreach ($earlier->whereNotNull('assigned_to')->chunk(500) as $chunk) {
                LeadMove::insert($chunk->map(fn (Lead $lead) => [
                    'lead_id' => $lead->id, 'assigned_to' => $lead->assigned_to, 'listed_on' => $lead->listed_on->toDateString(),
                    'moved_to' => $date, 'created_at' => $now, 'updated_at' => $now,
                ])->values()->all());
            }

            foreach ($earlier->chunk(500) as $chunk) {
                BacklogHandout::insert($chunk->map(fn (Lead $lead) => [
                    'lead_id' => $lead->id, 'user_id' => $cra->id, 'handed_on' => $date,
                    'source' => $lead->assigned_to !== null ? BacklogHandout::OWN : BacklogHandout::POOL,
                    'created_at' => $now, 'updated_at' => $now,
                ])->values()->all());
            }

            foreach ($leads->pluck('id')->chunk(500) as $ids) {
                Lead::whereIn('id', $ids->all())->update(['assigned_to' => $cra->id, 'assigned_at' => $now, 'listed_on' => $date]);
            }

            $untagged = $picks->where('source', self::HIGH_VALUE)->pluck('lead')->whereNull('customer_tag')->pluck('id');
            if ($untagged->isNotEmpty() && array_key_exists(Lead::HIGH_VALUE_TAG, config('segmentation.customer_tags'))) {
                foreach ($untagged->chunk(500) as $ids) {
                    Lead::whereIn('id', $ids->all())->update(['customer_tag' => Lead::HIGH_VALUE_TAG]);
                }
            }

            $this->addToList($cra, $day, $picks->mapWithKeys(fn (array $pick) => [$pick['lead']->id => $pick['source']])->all());
        });

        // A High AOV / VIP customer with no CRA yet stays with the CRA who got their lead.
        rescue(fn () => $this->highValue->claimForLeads(
            $picks->where('source', self::HIGH_VALUE)
                ->mapWithKeys(fn (array $pick) => [LeadGenerator::normalizePhone((string) $pick['lead']->phone_number) => $cra->id])
                ->filter(fn (int $id, string $phone) => $phone !== '')->all()
        ));
    }

    /**
     * @param  array<int, string>  $sources  lead id => source
     */
    private function addToList(User $cra, CarbonImmutable $day, array $sources): void
    {
        $now = now();
        $rows = collect($sources)->map(fn (string $source, int $leadId) => [
            'user_id' => $cra->id, 'list_date' => $day->toDateString(), 'lead_id' => $leadId, 'source' => $source,
            'created_at' => $now, 'updated_at' => $now,
        ])->values();

        foreach ($rows->chunk(500) as $chunk) {
            ExclusiveListLead::insertOrIgnore($chunk->values()->all());
        }
    }

    /**
     * Each lead's own CRA and which priority it falls under for $cra: their High AOV / VIP customer, or a customer at
     * exclusive_leads.high_aov_min with no other CRA; then a customer whose orders they handled; then a customer of their
     * FSA accounts no CRA has handled (ExclusiveFsaCustomers); else random.
     *
     * @param  Collection<int, Lead>  $leads
     * @return Closure(Lead): array{owner: ?int, source: string}
     */
    private function classifier(User $cra, CarbonImmutable $day, Collection $leads): Closure
    {
        $phones = $leads->map(fn (Lead $lead) => LeadGenerator::normalizePhone((string) $lead->phone_number))->filter()->unique()->values()->all();
        $owners = app(LeadGenerator::class)->ownersFor($phones, $this->highValue);
        $flags = rescue(fn () => $this->highValue->flagsForNumbers($phones, (float) config('exclusive_leads.high_aov_min')), []);
        $niches = NicheRules::current();

        return function (Lead $lead) use ($cra, $owners, $flags, $niches) {
            $phone = LeadGenerator::normalizePhone((string) $lead->phone_number);
            $owner = LeadGenerator::ownerFor($owners, $phone, $lead->product_name, $niches);
            $isHighValue = ($owners['high_value'][$phone] ?? null) === $cra->id
                || (isset($flags[$phone]) && ($owner === null || $owner === $cra->id));

            return [
                'owner' => $owner,
                'source' => match (true) {
                    $isHighValue => self::HIGH_VALUE,
                    $owner === $cra->id && ! isset($owners['handled'][$phone]) && ($owners['fsa'][$phone] ?? null) === $cra->id => self::FSA,
                    $owner === $cra->id => self::HANDLED,
                    default => self::RANDOM,
                },
            ];
        };
    }

    /**
     * A lead day's list size: limits start on real dates, so it goes by the real day paired with $leadDay.
     */
    public static function quotaFor(CarbonImmutable $leadDay): int
    {
        return (int) (config('exclusive_leads.quota_overrides')[$leadDay->toDateString()]
            ?? ExclusiveLimits::on(WorkingDate::realDayFor($leadDay))['daily_leads']);
    }

    public static function flatMonthFrom(): CarbonImmutable
    {
        return CarbonImmutable::parse(config('exclusive_leads.flat_month_from'));
    }

    /** Real day the exclusive CRA started catering Pancake (normal) leads too (config exclusive_leads.pancake_leads_from). */
    public static function pancakeLeadsFrom(): CarbonImmutable
    {
        return CarbonImmutable::parse(config('exclusive_leads.pancake_leads_from'));
    }

    /**
     * From exclusive_leads.fsd_accounts_only_from (a real day), an exclusive CRA's FSD leads come only from their FSD
     * accounts' customers (FSA): no more random FSD leads. Lead day $leadDay goes by its paired real day.
     */
    public static function fsdFromAccountsOnly(CarbonImmutable $leadDay): bool
    {
        $from = config('exclusive_leads.fsd_accounts_only_from');

        return $from !== null && WorkingDate::realDayFor($leadDay)->toDateString() >= $from;
    }

    public static function buildFrom(): CarbonImmutable
    {
        return CarbonImmutable::parse(config('exclusive_leads.build_from'));
    }

    public static function repeatTarget(int $monthTarget): int
    {
        return (int) round($monthTarget * config('exclusive_leads.repeat_goal_percent') / 100);
    }

    /**
     * The leads still the CRA's on their list for $day, for the tracker table: a lead moved to another CRA since leaves it.
     */
    public function leadsFor(User $cra, CarbonImmutable $day): Builder
    {
        return Lead::where('assigned_to', $cra->id)
            ->whereIn('id', ExclusiveListLead::where('user_id', $cra->id)->whereDate('list_date', $day)->select('lead_id'));
    }

    /**
     * The tracker calendar's leads for each real day $from–$to (month()'s day_leads): the day's new leads plus leftovers
     * up to its quota, so a growing pile of carried-over leads doesn't count in full every day.
     *
     * @return array<string, int> Y-m-d => leads
     */
    public function dayLeadsBetween(User $cra, CarbonImmutable $from, CarbonImmutable $to): array
    {
        [$first, $last] = [$from->toDateString(), $to->toDateString()];
        $leads = [];
        for ($month = $from->startOfMonth()->startOfDay(); $month->lessThanOrEqualTo($to); $month = $month->addMonth()) {
            foreach ($this->month($cra, $month, withSales: false)['days'] as $day) {
                if ($day['date'] >= $first && $day['date'] <= $last) {
                    $leads[$day['date']] = $day['day_leads'];
                }
            }
        }

        return $leads;
    }

    /**
     * Every lead still theirs on the CRA's lists for real days $from–$to so far, each once. POS sales stay out, as in the month's goals.
     */
    public function leadsBetween(User $cra, CarbonImmutable $from, CarbonImmutable $to): Builder
    {
        return Lead::where('assigned_to', $cra->id)->whereIn('id', $this->entriesBetween($cra, $from, $to)->select('lead_id'));
    }

    /**
     * The real month's whole list: every lead still theirs on its lists so far, and those held for its days ahead.
     */
    public function monthLeads(User $cra, CarbonImmutable $month): Builder
    {
        return Lead::where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->where('assigned_to', $cra->id)
                ->whereIn('id', $this->entriesBetween($cra, $month->startOfMonth(), $month->endOfMonth()->startOfDay())->select('lead_id')))
            ->orWhereIn('id', ExclusiveReservedLead::where('user_id', $cra->id)->whereDate('month', $month->startOfMonth())->select('lead_id')));
    }

    /**
     * Every lead still theirs on the CRA's lists from Jan 1 of $today's year to $today, and those held for this month's days ahead.
     */
    public function yearLeads(User $cra, CarbonImmutable $today): Builder
    {
        return Lead::where(fn (Builder $q) => $q
            ->where(fn (Builder $q) => $q->where('assigned_to', $cra->id)
                ->whereIn('id', $this->entriesBetween($cra, $today->startOfYear(), $today)->select('lead_id')))
            ->orWhereIn('id', ExclusiveReservedLead::where('user_id', $cra->id)->whereDate('month', $today->startOfMonth())->select('lead_id')));
    }

    /**
     * Every active CRA on the Exclusive Lead Tracker, by name.
     *
     * @return Collection<int, User>
     */
    public function cras(): Collection
    {
        return User::query()->onExclusiveTracker()->where('is_active', true)
            ->get()->sortBy(fn (User $cra) => mb_strtolower($cra->displayName()))->values();
    }

    /**
     * Why each lead held for the real month's days ahead qualifies.
     *
     * @return array<int, string> lead id => source
     */
    public function upcomingSources(User $cra, CarbonImmutable $month): array
    {
        return ExclusiveReservedLead::where('user_id', $cra->id)->whereDate('month', $month->startOfMonth())->pluck('source', 'lead_id')->all();
    }

    /**
     * Why each lead of real days $from–$to was last listed, and the real day it was last on a list and how many days it was on one.
     *
     * @return array{sources: array<int, string>, days: array<int, array{last: string, count: int}>}
     */
    public function listDetailsBetween(User $cra, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $details = ['sources' => [], 'days' => []];

        $stillTheirs = Lead::where('assigned_to', $cra->id)->select('id');

        foreach ($this->entriesBetween($cra, $from, $to)->whereIn('lead_id', $stillTheirs)->orderBy('list_date')->get(['lead_id', 'list_date', 'source']) as $entry) {
            $details['sources'][$entry->lead_id] = $entry->source;
            $details['days'][$entry->lead_id] = [
                'last' => WorkingDate::realDayFor($entry->list_date, $from, $to)->toDateString(),
                'count' => ($details['days'][$entry->lead_id]['count'] ?? 0) + 1,
            ];
        }

        return $details;
    }

    /**
     * Her exclusive sales on real days $from–$to, as the CVR Tracker labels her orders Exclusive: her orders (as salesSplit()
     * counts them) from customers who were her exclusive leads by the order day, on one of her lists by then or with the
     * exclusive POS tag (exclusiveCustomers()). Confirmed orders leave canceled ones out; gross keeps them, as the CVR Tracker
     * does. Repeat and Retained count each customer who ordered once: Repeat for a CRD Lead (a CRA handled them before),
     * Retained for an FSD Lead. Each real day's, and the span's (a customer who ordered on two days counts once in it).
     * Outside: her other confirmed orders, from customers not on her exclusive lists (Normal in the CVR Tracker), with
     * their gross (outside_gross, every status but deleted, as gross). orders_by_type / outside_by_type: those confirmed
     * orders by the customer's type, repeat (CRD) or retained (FSD).
     *
     * @return array{total: array{repeat: int, retained: int, orders: int, gross: float, outside: int, outside_gross: float, orders_by_type: array{repeat: int, retained: int}, outside_by_type: array{repeat: int, retained: int}}, days: array<string, array<string, mixed>>}
     */
    public function salesBetween(User $cra, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $none = ['repeat' => 0, 'retained' => 0, 'orders' => 0, 'gross' => 0.0, 'outside' => 0, 'outside_gross' => 0.0,
            'orders_by_type' => ['repeat' => 0, 'retained' => 0], 'outside_by_type' => ['repeat' => 0, 'retained' => 0]];
        $sales = ['total' => $none, 'days' => []];
        $accounts = ConversionBreakdown::accounts(collect([$cra]));
        if ($accounts->isEmpty() || $from->greaterThan($to)) {
            return $sales;
        }

        $orders = ConversionBreakdown::taggedOrders($accounts, $from, $to)->get()
            ->filter(fn (PancakeOrder $order) => ConversionBreakdown::craFor($order, $accounts) === $cra->id)
            ->sortBy(fn (PancakeOrder $order) => [$order->ordered_on->toDateString(), $order->ordered_at?->getTimestamp() ?? 0, $order->id]);
        if ($orders->isEmpty()) {
            return $sales;
        }

        $listed = $this->firstListed($cra, $to);
        $tagged = $this->taggedCustomers($cra);
        $pancakeLeadsFrom = self::pancakeLeadsFrom();
        $customers = app(CustomerDatabase::class);
        $types = [];
        $typeOf = function (PancakeOrder $order) use ($listed, $customers, &$types): string {
            $phone = (string) $order->phone_key;

            return $types[$phone] ??= $listed[$phone]['type']
                ?? ($customers->hasCraOrderBefore($phone, $order->ordered_at ?? $order->ordered_on) ? Lead::TYPE_CRD : Lead::TYPE_FSD);
        };
        $seenInDay = [];
        $seenInSpan = [];

        foreach ($orders as $order) {
            $phone = (string) $order->phone_key;
            $leadDay = WorkingDate::leadDayFor($order->ordered_on)->toDateString();
            $isExclusive = $phone !== '' && (isset($tagged[$phone])
                || ($listed[$phone]['list'] ?? '9999') <= $leadDay
                || ($order->ordered_on->lessThan($pancakeLeadsFrom) && ($listed[$phone]['pos'] ?? '9999') <= $leadDay));
            $date = $order->ordered_on->toDateString();
            if (! $isExclusive) {
                $sales['days'][$date] ??= $none;
                $sales['days'][$date]['outside_gross'] += $order->sales();
                $sales['total']['outside_gross'] += $order->sales();
                if ($order->isCounted()) {
                    $sales['days'][$date]['outside']++;
                    $sales['total']['outside']++;
                    $outsideGroup = $phone !== '' && $typeOf($order) === Lead::TYPE_CRD ? 'repeat' : 'retained';
                    $sales['days'][$date]['outside_by_type'][$outsideGroup]++;
                    $sales['total']['outside_by_type'][$outsideGroup]++;
                }

                continue;
            }

            $sales['days'][$date] ??= $none;
            $sales['days'][$date]['gross'] += $order->sales();
            $sales['total']['gross'] += $order->sales();
            if (! $order->isCounted()) {
                continue;
            }

            $sales['days'][$date]['orders']++;
            $sales['total']['orders']++;
            $group = $typeOf($order) === Lead::TYPE_CRD ? 'repeat' : 'retained';
            $sales['days'][$date]['orders_by_type'][$group]++;
            $sales['total']['orders_by_type'][$group]++;
            if (! isset($seenInDay[$date][$phone])) {
                $seenInDay[$date][$phone] = true;
                $sales['days'][$date][$group]++;
            }
            if (! isset($seenInSpan[$phone])) {
                $seenInSpan[$phone] = true;
                $sales['total'][$group]++;
            }
        }

        return $sales;
    }

    /**
     * When each customer of hers first went on her exclusive lists, by lead day, up to real day $to, leads still hers only:
     * 'list' for leads the lists gave her, 'pos' for her own POS sales on them; and the lead type of her latest listed lead.
     *
     * @return array<string, array{list?: string, pos?: string, type: string, type_on: string}> phone key => details
     */
    private function firstListed(User $cra, CarbonImmutable $to): array
    {
        $rows = ExclusiveListLead::query()->join('leads', 'leads.id', '=', 'exclusive_list_leads.lead_id')
            ->where('exclusive_list_leads.user_id', $cra->id)->where('leads.assigned_to', $cra->id)
            ->whereDate('exclusive_list_leads.list_date', '<=', WorkingDate::leadDayFor($to))
            ->groupBy('leads.phone_number', 'leads.lead_type', 'exclusive_list_leads.source')
            ->toBase()
            ->get(['leads.phone_number', 'leads.lead_type', 'exclusive_list_leads.source', DB::raw('min(exclusive_list_leads.list_date) as first_on'), DB::raw('max(exclusive_list_leads.list_date) as last_on')]);

        $listed = [];
        foreach ($rows as $row) {
            $phone = LeadGenerator::normalizePhone((string) $row->phone_number);
            if ($phone === '') {
                continue;
            }

            $kind = $row->source === self::POS ? 'pos' : 'list';
            $first = substr((string) $row->first_on, 0, 10);
            $last = substr((string) $row->last_on, 0, 10);
            $listed[$phone][$kind] = min($listed[$phone][$kind] ?? $first, $first);
            if ($last >= ($listed[$phone]['type_on'] ?? '')) {
                $listed[$phone]['type'] = $row->lead_type;
                $listed[$phone]['type_on'] = $last;
            }
        }

        return $listed;
    }

    /**
     * Her assigned leads' customers up to real day $to: the numbers of leads still hers on any of her exclusive lists so
     * far. Only the assigned leads count: her own POS sales went on the lists too until pancake_leads_from, so they count
     * only for days before it, when every sale of hers was exclusive work.
     *
     * @return array<string, int> phone key => any value, to look up with isset()
     */
    public function assignedCustomers(User $cra, CarbonImmutable $to): array
    {
        $entries = ExclusiveListLead::where('user_id', $cra->id)->whereDate('list_date', '<=', WorkingDate::leadDayFor($to))
            ->when(! $to->lessThan(self::pancakeLeadsFrom()), fn (Builder $q) => $q->where('source', '!=', self::POS));

        return Lead::where('assigned_to', $cra->id)->whereIn('id', $entries->select('lead_id'))
            ->pluck('phone_number')
            ->map(fn (?string $phone) => LeadGenerator::normalizePhone((string) $phone))
            ->filter()->unique()->flip()->all();
    }

    /**
     * Her exclusive leads' customers up to real day $to: her assigned leads (assignedCustomers()) and every customer with an
     * order carrying the exclusive POS tag (taggedCustomers()), as the Tag column shows them.
     *
     * @return array<string, int> phone key => any value, to look up with isset()
     */
    public function exclusiveCustomers(User $cra, CarbonImmutable $to): array
    {
        return $this->assignedCustomers($cra, $to) + $this->taggedCustomers($cra);
    }

    /**
     * The exclusive CRA's sales on real days $from–$to, as the dashboard counts them (ConversionBreakdown: gross of every
     * status but deleted, confirmed orders), split by where the customer came from, as the Exclusive Lead Tracker does
     * (salesBetween()): Exclusive when they were one of her exclusive leads by the order day, else Normal (customers she
     * caters on Pancake).
     *
     * @return array{exclusive: array{orders: int, gross: float}, normal: array{orders: int, gross: float}, overall: array{orders: int, gross: float}}
     */
    public function salesSplit(User $cra, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $split = ['exclusive' => ['orders' => 0, 'gross' => 0.0], 'normal' => ['orders' => 0, 'gross' => 0.0], 'overall' => ['orders' => 0, 'gross' => 0.0]];
        $accounts = ConversionBreakdown::accounts(collect([$cra]));
        if ($accounts->isEmpty()) {
            return $split;
        }

        // The Exclusive Lead Tracker's rule, order by order: exclusive when the customer was one of her exclusive leads by
        // the order day (salesBetween()), so the board and the tracker agree.
        $total = $this->salesBetween($cra, $from, $to)['total'];
        $split['exclusive'] = ['orders' => $total['orders'], 'gross' => $total['gross']];
        $split['normal'] = ['orders' => $total['outside'], 'gross' => $total['outside_gross']];
        $split['overall'] = ['orders' => $total['orders'] + $total['outside'], 'gross' => $total['gross'] + $total['outside_gross']];

        return $split;
    }

    /**
     * @return Builder<ExclusiveListLead>
     */
    private function entriesBetween(User $cra, CarbonImmutable $from, CarbonImmutable $to, bool $withPos = false): Builder
    {
        return ExclusiveListLead::where('user_id', $cra->id)->when(! $withPos, fn (Builder $q) => $q->where('source', '!=', self::POS))
            ->whereDate('list_date', '>=', WorkingDate::leadDayFor($from))
            ->whereDate('list_date', '<=', WorkingDate::leadDayFor($to));
    }

    /**
     * The CRA's leads matching $term (name, contact # or order #) on any day: only leads they still hold, so one moved
     * to another CRA no longer turns up.
     */
    /**
     * The Claimed tab: the customers the CRA claimed (CustomerReassignment::claim), each with their leads that are the
     * CRA's. A customer the claim moved no lead of (one their CRA already worked stays theirs) shows with their latest
     * lead, so the CRA still sees and calls them. POS sales stay out, as in the claim.
     *
     * @return array{leads: Builder, claims: array<int, array{claimed_at: CarbonImmutable, from: ?string}>} claims by lead id
     */
    public function claimed(User $cra): array
    {
        $claims = CustomerClaim::where('user_id', $cra->id)->get(['phone_key', 'previous_cra_id', 'claimed_at'])->keyBy('phone_key');
        if ($claims->isEmpty()) {
            return ['leads' => Lead::whereRaw('1 = 0'), 'claims' => []];
        }

        $primaryOf = $claims->keys()->mapWithKeys(fn ($key) => [(string) $key => (string) $key])->all();
        foreach (CustomerLink::whereIn('primary_phone_key', $claims->keys())->get(['phone_key', 'primary_phone_key']) as $link) {
            $primaryOf[(string) $link->phone_key] = (string) $link->primary_phone_key;
        }

        $leads = collect();
        foreach (array_chunk(array_keys($primaryOf), 500) as $chunk) {
            $variants = collect($chunk)->flatMap(fn (string $key) => [$key, '0'.$key, '63'.$key, '+63'.$key])->all();
            $leads = $leads->concat(Lead::whereIn('phone_number', $variants)->withoutPosSales()->toBase()
                ->get(['id', 'phone_number', 'assigned_to', 'delivered_date']));
        }

        $names = User::whereIn('id', $claims->pluck('previous_cra_id')->filter()->unique())->get()->mapWithKeys(fn (User $user) => [$user->id => $user->displayName()]);
        $byLead = [];
        foreach ($leads->groupBy(fn (object $lead) => $primaryOf[LeadGenerator::normalizePhone((string) $lead->phone_number)] ?? '') as $primary => $customerLeads) {
            $claim = $claims->get($primary);
            if ($claim === null) {
                continue;
            }

            $own = $customerLeads->where('assigned_to', $cra->id);
            $shown = $own->isNotEmpty() ? $own : $customerLeads->sortByDesc('delivered_date')->take(1);
            foreach ($shown as $lead) {
                $byLead[(int) $lead->id] = ['claimed_at' => $claim->claimed_at, 'from' => $names[$claim->previous_cra_id] ?? null];
            }
        }

        return ['leads' => Lead::whereIn('id', array_keys($byLead) ?: [0]), 'claims' => $byLead];
    }

    /**
     * Whether $user claimed the customer of this number (any of their merged numbers).
     */
    public static function claimedBy(User $user, string $phoneNumber): bool
    {
        $phoneKey = LeadGenerator::normalizePhone($phoneNumber);

        return $phoneKey !== '' && CustomerClaim::where('user_id', $user->id)->where('phone_key', CustomerLink::primaryFor($phoneKey))->exists();
    }

    public function search(User $cra, string $term): Builder
    {
        return Lead::where('assigned_to', $cra->id)->search($term);
    }

    /**
     * Why each lead was last on the CRA's list, for search results across days.
     *
     * @return Collection<int, string> lead id => source
     */
    public function latestSources(User $cra): Collection
    {
        return ExclusiveListLead::where('user_id', $cra->id)->orderBy('list_date')->pluck('source', 'lead_id');
    }

    /**
     * Why each lead is on the CRA's list for $day.
     *
     * @return Collection<int, string> lead id => source
     */
    public function sourcesFor(User $cra, CarbonImmutable $day): Collection
    {
        return ExclusiveListLead::where('user_id', $cra->id)->whereDate('list_date', $day)->pluck('source', 'lead_id');
    }

    /**
     * The customers (last 10 digits of the number) with an order carrying the CRA's own exclusive POS tag, for the Tag
     * column and their exclusive sales. None when the CRA has no tag set.
     *
     * @return array<string, int> phone key => any value, to look up with isset()
     */
    public function taggedCustomers(User $cra): array
    {
        if (! $cra->exclusive_tag_id) {
            return [];
        }

        return PancakeOrder::whereJsonContains('tags', (int) $cra->exclusive_tag_id)
            ->whereNotNull('phone_key')
            ->distinct()
            ->pluck('phone_key')
            ->flip()
            ->all();
    }

    /**
     * Targets and actuals for the month and each of its days. Listed leads leave out POS sales. Repeat (CRD Lead) and
     * Retained (FSD Lead), confirmed orders, gross and AOV are her exclusive sales as the CVR Tracker counts them
     * (salesBetween()): orders from customers who were her exclusive leads by the order day. The repeat purchases
     * goal is met by Repeat + Retained. The confirmed orders target is daily: a day
     * off (DutyGoals) or a day before the transfer has none, and the month's is the sum of its days, the daily target
     * × working_days. Targets follow the limits set in Settings (ExclusiveLimits). A lead carried over counts on each day's list; unique_leads counts it once. Worked = processed
     * while on that day's list. $month and the days are real dates, when the CRA did the work; each day's list and quota
     * are its paired lead day's (WorkingDate), so November's days hold October's leads while the team is a month behind.
     * Without $withSales the sales figures stay at zero (dayLeadsBetween() needs only the leads).
     *
     * @return array{
     *     targets: array{leads: int, repeat: int, repeat_percent: int, confirmed_orders: int, confirmed_orders_per_day: int, working_days: int, high_aov_min: int},
     *     limits: array{daily_leads: int, orders_rate_changed: bool},
     *     planned: array{leads: int, target: int, short_of_target: int},
     *     actual: array{listed: int, unique_leads: int, repeat: int, retained: int, confirmed: int, gross: float, aov: ?float, mix: array<string, int>},
     *     days: list<array{date: string, lead_date: string, quota: int, is_history: bool, listed: int, new: int, day_leads: int, worked: int, left: int, pos: int, mix: array<string, int>, repeat: int, retained: int, repeat_goal: int, confirmed: int, exclusive_orders: int, counts_normal: bool, confirmed_goal: int, outside_orders: int, is_day_off: bool, gross: float, aov: ?float}>
     * }
     */
    public function month(User $cra, CarbonImmutable $month, bool $withSales = true): array
    {
        $start = $month->startOfMonth()->startOfDay();
        $end = $month->endOfMonth()->startOfDay();
        $firstDay = $cra->exclusive_from !== null ? $start->max(WorkingDate::realDayFor($cra->exclusive_from)) : $start;

        // Counted in the database: a month of carried-over leftovers is tens of thousands of rows, too many to load.
        $shownLeadDays = [];
        for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
            $leadDay = WorkingDate::leadDayFor($day);
            if (WorkingDate::realDayFor($leadDay, $start, $end)->isSameDay($day)) {
                $shownLeadDays[] = $leadDay->toDateString();
            }
        }
        $monthEntries = fn () => DB::table('exclusive_list_leads')->where('exclusive_list_leads.user_id', $cra->id)
            ->whereDate('exclusive_list_leads.list_date', '>=', WorkingDate::leadDayFor($start))
            ->whereDate('exclusive_list_leads.list_date', '<=', WorkingDate::leadDayFor($end));
        $listDay = 'date(exclusive_list_leads.list_date)';

        $sourceCounts = $monthEntries()->selectRaw("{$listDay} as list_day, source, count(*) as total")
            ->groupByRaw("{$listDay}, source")->get();
        $mixByDay = [];
        foreach ($sourceCounts as $row) {
            $mixByDay[(string) $row->list_day][$row->source] = (int) $row->total;
        }
        $workedByDay = $monthEntries()->join('leads', 'leads.id', '=', 'exclusive_list_leads.lead_id')
            ->where('exclusive_list_leads.source', '!=', self::POS)
            ->whereRaw("date(leads.listed_on) = {$listDay}")
            ->where(fn ($q) => $q->whereNotNull('leads.status')->orWhereNotNull('leads.contact_date')->orWhereNotNull('leads.processed_at'))
            ->selectRaw("{$listDay} as list_day, count(*) as total")->groupByRaw($listDay)
            ->pluck('total', 'list_day')->map(fn ($total) => (int) $total);
        // Her own leads, counted once on the first shown day they were on her list.
        $firstSeenByDay = $shownLeadDays === [] ? collect() : DB::query()->fromSub(
            $monthEntries()->join('leads', 'leads.id', '=', 'exclusive_list_leads.lead_id')
                ->where('leads.assigned_to', $cra->id)->where('exclusive_list_leads.source', '!=', self::POS)
                ->whereIn(DB::raw($listDay), $shownLeadDays)
                ->selectRaw("exclusive_list_leads.lead_id, min({$listDay}) as first_day")->groupBy('exclusive_list_leads.lead_id'),
            'firsts'
        )->selectRaw('first_day, count(*) as total')->groupBy('first_day')->pluck('total', 'first_day')->map(fn ($total) => (int) $total);

        // Only days that have started: the customers on the day's list who bought or ordered that day.
        $today = WorkingDate::realToday();
        $none = ['repeat' => 0, 'retained' => 0, 'orders' => 0, 'gross' => 0.0, 'outside' => 0, 'outside_gross' => 0.0,
            'orders_by_type' => ['repeat' => 0, 'retained' => 0], 'outside_by_type' => ['repeat' => 0, 'retained' => 0]];
        $sales = $withSales ? $this->salesBetween($cra, $firstDay->max($start), $end->min($today)) : ['days' => [], 'total' => $none];
        // Confirmed orders count her normal orders too up to normal_orders_count_until (November 2026), exclusive only after.
        $normalUntil = (string) config('exclusive_leads.normal_orders_count_until');
        $monthConfirmed = 0;
        $monthConfirmedByType = ['repeat' => 0, 'retained' => 0];
        $goalPercent = (int) config('exclusive_leads.repeat_goal_percent');
        // The month goes by the limits its last day ends on; each day's orders target by that day's.
        $monthLimits = ExclusiveLimits::on($end);
        $orderRates = [];
        $offDays = DutyGoals::offDays(LeadGenerator::cras(), $start, $end);
        $workingDays = 0;
        $mixOf = fn (array $counts) => collect(self::PRIORITY)->mapWithKeys(fn (string $source) => [$source => $counts[$source] ?? 0])->all();
        $days = [];
        $target = $monthLimits['month_target'];
        $seen = 0;
        $held = 0;
        $newLeft = null;
        $leadToday = Lead::today();

        for ($day = $start; $day->lessThanOrEqualTo($end); $day = $day->addDay()) {
            $date = $day->toDateString();
            $leadDay = WorkingDate::leadDayFor($day);
            // A lead day two real days share (the gap grew) counts on the first of them, or the next when the first is her
            // day off: she worked that list on the next day (Nov 12 off, Nov 13 = lead day Oct 13).
            $leadDate = $leadDay->toDateString();
            $shownOn = WorkingDate::realDayFor($leadDay, $start, $end);
            $nextDay = $shownOn->addDay();
            if (isset($offDays[$shownOn->toDateString()][$cra->id]) && ! isset($offDays[$nextDay->toDateString()][$cra->id])
                && $nextDay->lessThanOrEqualTo($end) && WorkingDate::leadDayFor($nextDay)->isSameDay($leadDay)) {
                $shownOn = $nextDay;
            }
            $isShown = $shownOn->isSameDay($day);
            $mix = $isShown ? ($mixByDay[$leadDate] ?? []) : [];
            $quota = $day->lessThan($firstDay) ? 0 : self::quotaFor($leadDay);
            $all = array_sum($mix);
            $pos = $mix[self::POS] ?? 0;
            $counted = $all - $pos;
            $new = $counted - ($mix[self::LEFTOVER] ?? 0);
            $seen += $isShown ? ($firstSeenByDay[$leadDate] ?? 0) : 0;
            // Past days are what was listed; from today, up to the quota until the month's target is reached. A month that
            // splits its target (leftover_split_from) keeps the day's list at the quota, leftovers filling what the day's
            // even share of new leads leaves; only days ahead add new leads to the plan.
            if (! $leadDay->lessThan($leadToday) && ! $day->lessThan($firstDay)) {
                if (self::splitsLeftovers($leadDay)) {
                    $newLeft ??= max(0, $leadDay->isSameDay($leadToday) ? $this->monthRemaining($cra, $leadDay) : $target - $seen);
                    if ($leadDay->greaterThan($leadToday)) {
                        $share = min($quota, $this->dayShare($newLeft, $leadDay));
                        $newLeft -= $share;
                        $held += $share;
                    }
                } else {
                    $quota = max(0, min($quota, $target - $seen - $held));
                    $held += $quota;
                }
            }
            $worked = $isShown ? ($workedByDay[$leadDate] ?? 0) : 0;
            $isBeforeTransfer = $day->lessThan($firstDay);
            $isDayOff = isset($offDays[$date][$cra->id]);
            $isWorkingDay = ! $isBeforeTransfer && ! $isDayOff;
            $workingDays += (int) $isWorkingDay;
            $confirmedGoal = $isWorkingDay ? ExclusiveLimits::on($day)['orders_per_day'] : 0;
            if ($isWorkingDay) {
                $orderRates[] = $confirmedGoal;
            }

            $daySales = $day->lessThan($firstDay) ? $none : ($sales['days'][$date] ?? $none);
            $countsNormal = $date <= $normalUntil;
            $dayConfirmed = $daySales['orders'] + ($countsNormal ? $daySales['outside'] : 0);
            $monthConfirmed += $dayConfirmed;
            // Confirmed orders by the customer's type: repeat (CRD) and retained (FSD).
            $dayConfirmedByType = [];
            foreach (['repeat', 'retained'] as $type) {
                $dayConfirmedByType[$type] = $daySales['orders_by_type'][$type] + ($countsNormal ? $daySales['outside_by_type'][$type] : 0);
                $monthConfirmedByType[$type] += $dayConfirmedByType[$type];
            }
            $days[] = [
                'date' => $date,
                'lead_date' => $leadDay->toDateString(),
                'quota' => $quota,
                'is_history' => $leadDay->lessThan(self::buildFrom()),
                'is_before_transfer' => $isBeforeTransfer,
                'listed' => $counted,
                'new' => $new,
                // The calendar's leads: the whole list before flat_month_from, when carried-over leads filled the day's quota; then
                // new leads, with leftovers filling up to the quota (not on her day off).
                'day_leads' => match (true) {
                    $leadDay->lessThan(self::flatMonthFrom()) => $counted,
                    $isDayOff => $new,
                    default => $new + min($counted - $new, max(0, $quota - $new)),
                },
                'worked' => $worked,
                'left' => $counted - $worked,
                'pos' => $pos,
                'mix' => $mixOf($mix),
                'repeat' => $daySales['repeat'],
                'retained' => $daySales['retained'],
                'repeat_goal' => (int) round($quota * $goalPercent / 100),
                // Exclusive orders, plus her normal ones on a day that counts them (counts_normal).
                'confirmed' => $dayConfirmed,
                'confirmed_by_type' => $dayConfirmedByType,
                'exclusive_orders' => $daySales['orders'],
                'counts_normal' => $countsNormal,
                'confirmed_goal' => $confirmedGoal,
                'outside_orders' => $daySales['outside'],
                'is_day_off' => $isDayOff,
                'gross' => $daySales['gross'],
                'aov' => $daySales['orders'] ? $daySales['gross'] / $daySales['orders'] : null,
            ];
        }

        $monthMix = [];
        foreach ($mixByDay as $dayMix) {
            foreach ($dayMix as $source => $total) {
                $monthMix[$source] = ($monthMix[$source] ?? 0) + $total;
            }
        }
        $planned = $seen + $held;
        $monthSales = $sales['total'];

        return [
            'targets' => [
                'leads' => $target,
                'repeat' => self::repeatTarget($target),
                'repeat_percent' => $goalPercent,
                'confirmed_orders' => array_sum($orderRates),
                'confirmed_orders_per_day' => $monthLimits['orders_per_day'],
                'working_days' => $workingDays,
                'high_aov_min' => (int) config('exclusive_leads.high_aov_min'),
            ],
            'limits' => ['daily_leads' => $monthLimits['daily_leads'], 'orders_rate_changed' => count(array_unique($orderRates)) > 1],
            'planned' => ['leads' => $planned, 'target' => $target, 'short_of_target' => max(0, $target - $planned)],
            'actual' => [
                'listed' => array_sum($monthMix) - ($monthMix[self::POS] ?? 0),
                'unique_leads' => $seen,
                'repeat' => $monthSales['repeat'],
                'retained' => $monthSales['retained'],
                'confirmed' => $monthConfirmed,
                'confirmed_by_type' => $monthConfirmedByType,
                'exclusive_orders' => $monthSales['orders'],
                'gross' => $monthSales['gross'],
                'aov' => $monthSales['orders'] ? $monthSales['gross'] / $monthSales['orders'] : null,
                'mix' => $mixOf($monthMix),
            ],
            'days' => $days,
        ];
    }
}
