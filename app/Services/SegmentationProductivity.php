<?php

namespace App\Services;

use App\Models\BacklogHandout;
use App\Models\CvrOrderEntry;
use App\Models\Lead;
use App\Models\LeadMove;
use App\Models\PancakeEngagement;
use App\Models\PancakeOrder;
use App\Models\User;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Segmentation Productivity numbers per CRA per day.
 *
 * Assigned transactions = Segmentation Tracker leads assigned to the CRA for that lead day (base 70; actual count shown).
 * Answered = tracker leads with that Contact Date + Pancake customer engagements of the CRA's Pancake account.
 * Total confirmed = the CRA's orders that day on the CVR Tracker: Pancake orders tagged CRD - BROADCAST or CRD - SEGMENTATION, counted for the CRA picked there (canceled and deleted don't count).
 * Of those, assigned lead conversion = Assigned on the CVR Tracker (Type of Order Segmentation, or an assigned lead); Pancake conversion = everyone else. Conversion rate = confirmed ÷ answered. Pick-up rate = answered ÷ assigned.
 * Gross sales = Conversion Breakdown's gross: the CRA's orders tagged CRD - BROADCAST + CRD - SEGMENTATION. AOV = gross ÷ confirmed.
 */
class SegmentationProductivity
{
    public const COUNTS = ['assigned', 'calls', 'chat', 'answered', 'alc', 'pc', 'confirmed'];

    public function __construct(private ConversionBreakdown $breakdown) {}

    /**
     * @param  Collection<int, User>  $cras
     * @return array<int, array<string, array<string, int|float|null>>> cra id => Y-m-d => metrics
     */
    public function days(Collection $cras, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $ids = $cras->pluck('id');
        $days = [];
        for ($day = $from->startOfDay(); $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            $days[] = $day->toDateString();
        }

        // Leads worked on a real day are from its paired lead day (Settings → Working Date).
        [$leadFrom, $leadTo] = [WorkingDate::leadDayFor($from), WorkingDate::leadDayFor($to)];
        $toReal = fn (string $leadDay) => WorkingDate::realDayFor(CarbonImmutable::parse($leadDay), $from, $to)->toDateString();
        $assigned = $this->grouped(
            Lead::whereIn('assigned_to', $ids)->withoutPosSales()
                ->whereDate('listed_on', '>=', $leadFrom)->whereDate('listed_on', '<=', $leadTo)
                ->selectRaw('assigned_to as cra, date(listed_on) as day, count(*) as n')->groupBy('cra', 'day')->get(),
            $toReal,
        );
        // Plus leads the backlog fill moved off those lead days.
        foreach (LeadMove::countsByCraAndDay(LeadMove::departed($leadFrom, $leadTo, $ids)) as $cra => $perDay) {
            foreach ($perDay as $day => $n) {
                $real = $toReal($day);
                $assigned[$cra][$real] = ($assigned[$cra][$real] ?? 0) + $n;
            }
        }

        $calls = $this->calls($ids, $from, $to);

        // Pancake account name => CRA id.
        $accounts = ConversionBreakdown::accounts($cras);
        $chat = $this->chats($accounts, $from, $to);

        [$alc, $pc] = $this->conversions($accounts, $from, $to);
        $tagged = $this->breakdown->orders($accounts, $from, $to);

        $result = [];
        foreach ($cras as $cra) {
            foreach ($days as $day) {
                $result[$cra->id][$day] = self::derive([
                    'assigned' => $assigned[$cra->id][$day] ?? 0,
                    'calls' => $calls[$cra->id][$day] ?? 0,
                    'chat' => $chat[$cra->id][$day] ?? 0,
                    'alc' => $alc[$cra->id][$day] ?? 0,
                    'pc' => $pc[$cra->id][$day] ?? 0,
                    'gross' => ($tagged[$cra->id][$day]['bc_gross'] ?? 0.0) + ($tagged[$cra->id][$day]['sc_gross'] ?? 0.0),
                ]);
            }
        }

        return $result;
    }

    /**
     * Answered alone, for a whole year's reading without days()' orders: only days with someone answered.
     *
     * @param  Collection<int, User>  $cras
     * @return array<int, array<string, int>> cra id => Y-m-d => answered
     */
    public function answeredPerDay(Collection $cras, CarbonImmutable $from, CarbonImmutable $to): array
    {
        ['calls' => $answered, 'chats' => $chats] = $this->answeredBySource($cras, $from, $to);

        foreach ($chats as $cra => $perDay) {
            foreach ($perDay as $day => $n) {
                $answered[$cra][$day] = ($answered[$cra][$day] ?? 0) + $n;
            }
        }

        return $answered;
    }

    /**
     * answeredPerDay()'s two parts apart: calls = tracker leads with that Contact Date (Segmentation), chats = Pancake
     * customer engagements of the CRA's Pancake accounts.
     *
     * @param  Collection<int, User>  $cras
     * @return array{calls: array<int, array<string, int>>, chats: array<int, array<string, int>>} cra id => Y-m-d => count
     */
    public function answeredBySource(Collection $cras, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return ['calls' => $this->calls($cras->pluck('id'), $from, $to), 'chats' => $this->chats(ConversionBreakdown::accounts($cras), $from, $to)];
    }

    /**
     * Pancake customer engagements of the CRAs' Pancake accounts, per day.
     *
     * @param  Collection<int, User>  $cras
     * @return array<int, array<string, int>> cra id => Y-m-d => engagements
     */
    public function chatsPerDay(Collection $cras, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->chats(ConversionBreakdown::accounts($cras), $from, $to);
    }

    /**
     * Tracker leads with that Contact Date.
     *
     * @param  Collection<int, int>  $ids
     * @return array<int, array<string, int>> cra id => Y-m-d => count
     */
    private function calls(Collection $ids, CarbonImmutable $from, CarbonImmutable $to): array
    {
        return $this->grouped(
            Lead::whereIn('assigned_to', $ids)->withoutPosSales()->whereDate('contact_date', '>=', $from)->whereDate('contact_date', '<=', $to)
                ->selectRaw('assigned_to as cra, date(contact_date) as day, count(*) as n')->groupBy('cra', 'day')->get(),
        );
    }

    /**
     * Pancake customer engagements of the CRA's Pancake accounts.
     *
     * @param  Collection<string, int>  $accounts
     * @return array<int, array<string, int>> cra id => Y-m-d => engagements
     */
    private function chats(Collection $accounts, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $chat = [];
        PancakeEngagement::whereIn('staff_name', $accounts->keys())
            ->whereDate('date', '>=', $from)->whereDate('date', '<=', $to)
            ->get()
            ->each(function (PancakeEngagement $row) use (&$chat, $accounts) {
                $cra = $accounts[$row->staff_name];
                $chat[$cra][$row->date->toDateString()] = ($chat[$cra][$row->date->toDateString()] ?? 0) + $row->engagements;
            });

        return $chat;
    }

    /**
     * Backlog progress per CRA: older leads handed to them (BacklogHandout: daily fill or transfer) on the lead days
     * paired with real days $from–$to, how many they've catered since, and how many reordered (Repeat Purchase = Yes
     * bought on or after the real day it was handed out). A lead handed out more than once counts once, from its first day.
     *
     * @param  Collection<int, User>  $cras
     * @return array<int, array{handed: int, catered: int, reordered: int, progress: ?float, rate: ?float}>
     */
    public function backlog(Collection $cras, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $handouts = BacklogHandout::query()
            ->join('leads', 'leads.id', '=', 'backlog_handouts.lead_id')
            ->whereIn('backlog_handouts.user_id', $cras->pluck('id'))
            ->whereDate('backlog_handouts.handed_on', '>=', WorkingDate::leadDayFor($from))
            ->whereDate('backlog_handouts.handed_on', '<=', WorkingDate::leadDayFor($to))
            ->orderBy('backlog_handouts.handed_on')
            ->toBase()
            ->get(['backlog_handouts.user_id', 'backlog_handouts.lead_id', 'backlog_handouts.handed_on', 'backlog_handouts.created_at',
                'leads.status', 'leads.contact_date', 'leads.processed_at', 'leads.repeat_purchase', 'leads.repeat_purchase_on'])
            ->groupBy('user_id');

        return $cras->mapWithKeys(function (User $cra) use ($handouts) {
            $leads = ($handouts[$cra->id] ?? collect())->unique('lead_id');

            return [$cra->id => self::backlogRates([
                'handed' => $leads->count(),
                'catered' => $leads->filter(fn ($l) => $l->status !== null || $l->contact_date !== null || $l->processed_at !== null)->count(),
                // Purchases are on real dates, so compared with the real day it was handed out (not the lead day).
                'reordered' => $leads->filter(fn ($l) => $l->repeat_purchase === 'yes' && $l->repeat_purchase_on !== null
                    && substr((string) $l->repeat_purchase_on, 0, 10) >= CarbonImmutable::parse($l->created_at, 'UTC')->setTimezone(config('segmentation.timezone'))->toDateString())->count(),
            ])];
        })->all();
    }

    /**
     * Add up CRAs' backlog progress and work the rates out again.
     *
     * @param  iterable<array{handed: int, catered: int, reordered: int}>  $rows
     * @return array{handed: int, catered: int, reordered: int, progress: ?float, rate: ?float}
     */
    public static function sumBacklog(iterable $rows): array
    {
        $totals = ['handed' => 0, 'catered' => 0, 'reordered' => 0];

        foreach ($rows as $row) {
            foreach ($totals as $key => $value) {
                $totals[$key] = $value + $row[$key];
            }
        }

        return self::backlogRates($totals);
    }

    /**
     * @param  array{handed: int, catered: int, reordered: int}  $counts
     * @return array{handed: int, catered: int, reordered: int, progress: ?float, rate: ?float}
     */
    private static function backlogRates(array $counts): array
    {
        return [
            ...$counts,
            'progress' => $counts['handed'] ? $counts['catered'] / $counts['handed'] : null,
            'rate' => $counts['handed'] ? $counts['reordered'] / $counts['handed'] : null,
        ];
    }

    /**
     * Add up several days (or CRAs) and work the rates out again from the totals.
     *
     * @param  iterable<array<string, int|float|null>>  $rows
     * @return array<string, int|float|null>
     */
    public static function sum(iterable $rows): array
    {
        $totals = [...array_fill_keys(['assigned', 'calls', 'chat', 'alc', 'pc'], 0), 'gross' => 0.0];

        foreach ($rows as $row) {
            foreach ($totals as $key => $value) {
                $totals[$key] = $value + $row[$key];
            }
        }

        return self::derive($totals);
    }

    /**
     * @param  array{assigned: int, calls: int, chat: int, alc: int, pc: int, gross: float}  $base
     * @return array<string, int|float|null>
     */
    private static function derive(array $base): array
    {
        $answered = $base['calls'] + $base['chat'];
        $confirmed = $base['alc'] + $base['pc'];

        return [
            ...$base,
            'answered' => $answered,
            'confirmed' => $confirmed,
            'conversion_rate' => $answered ? $confirmed / $answered : null,
            'pickup_rate' => $base['assigned'] ? $answered / $base['assigned'] : null,
            'aov' => $confirmed ? $base['gross'] / $confirmed : null,
        ];
    }

    /**
     * Confirmed orders per CRA per day, split [assigned lead conversion, Pancake conversion]: the orders the CVR Tracker
     * lists for the CRA (their own tagged CRD - BROADCAST or CRD - SEGMENTATION, moved to the CRA picked there), by its Assigned / Pancake column
     * (Type of Order is Segmentation, the sheet says Assigned, or the number matches a lead assigned to any CRA).
     *
     * @param  Collection<string, int>  $accounts  Pancake account name => CRA id
     * @return array{0: array<int, array<string, int>>, 1: array<int, array<string, int>>}
     */
    private function conversions(Collection $accounts, CarbonImmutable $from, CarbonImmutable $to): array
    {
        if ($accounts->isEmpty()) {
            return [[], []];
        }

        $orders = ConversionBreakdown::taggedOrders($accounts, $from, $to)
            ->where(fn ($q) => $q->whereNull('pancake_orders.status')->orWhereNotIn('pancake_orders.status', PancakeOrder::NOT_COUNTED_STATUSES))
            ->get();

        if ($orders->isEmpty()) {
            return [[], []];
        }

        $entries = CvrOrderEntry::whereIn('pancake_order_id', $orders->pluck('pancake_order_id'))->get()->keyBy('pancake_order_id');
        $assigned = CvrTracker::assignedNumbers($orders->pluck('phone_key')->filter()->unique()->values()->all());

        $alc = [];
        $pc = [];

        foreach ($orders as $order) {
            $cra = ConversionBreakdown::craFor($order, $accounts);
            $day = $order->ordered_on->toDateString();

            if (CvrTracker::isAssignedLead($order, $entries[$order->pancake_order_id] ?? null, $assigned)) {
                $alc[$cra][$day] = ($alc[$cra][$day] ?? 0) + 1;
            } else {
                $pc[$cra][$day] = ($pc[$cra][$day] ?? 0) + 1;
            }
        }

        return [$alc, $pc];
    }

    /**
     * @return array<int, array<string, int>>
     */
    private function grouped(Collection $rows, ?callable $toDay = null): array
    {
        $out = [];
        foreach ($rows as $row) {
            $day = $toDay ? $toDay($row->day) : CarbonImmutable::parse($row->day)->toDateString();
            $out[(int) $row->cra][$day] = ($out[(int) $row->cra][$day] ?? 0) + (int) $row->n;
        }

        return $out;
    }
}
