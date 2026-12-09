<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\LeadGenerator;
use App\Services\PancakeSync;
use App\Services\ReportSummary;
use App\Support\MonthWeeks;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ReportSummaryController extends Controller
{
    /** The most days the daily section shows side by side. */
    public const MAX_RANGE_DAYS = 31;

    /** The days the daily Quick view charts, up to the later of its two days. */
    public const QUICK_DAYS = 14;

    /**
     * The weekly section (a week, or the month to date) above the daily section, for side-by-side comparison. The daily
     * section shows one day, or with a To date a range of days, each day's table next to the one before (up to MAX_RANGE_DAYS).
     */
    public function index(Request $request, ReportSummary $report, PancakeSync $pancake): View
    {
        // Results are on real days (the tracker alone runs on the working date).
        $today = WorkingDate::realToday();

        $filters = $request->validate([
            'period' => ['nullable', Rule::in(['week', 'mtd'])],
            'month' => ['nullable', 'date_format:Y-m'],
            'week' => ['nullable', 'integer', 'min:1', 'max:5'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $mode = $filters['period'] ?? 'week';
        $month = CarbonImmutable::parse(($filters['month'] ?? $today->format('Y-m')).'-01')->min($today->startOfMonth());
        $weeks = MonthWeeks::for($month);
        $day = CarbonImmutable::parse($filters['date'] ?? $today->toDateString())->min($today);
        // A To date before the day swaps them; a range longer than MAX_RANGE_DAYS stops there.
        $rangeEnd = isset($filters['to']) ? CarbonImmutable::parse($filters['to'])->min($today) : $day;
        [$day, $rangeEnd] = $rangeEnd->lessThan($day) ? [$rangeEnd, $day] : [$day, $rangeEnd];
        $isCapped = $day->diffInDays($rangeEnd) >= self::MAX_RANGE_DAYS;
        $rangeEnd = $rangeEnd->min($day->addDays(self::MAX_RANGE_DAYS - 1));

        if ($mode === 'mtd') {
            $end = $month->endOfMonth()->startOfDay()->min($today);
            $period = ['from' => $month, 'to' => $end, 'title' => 'Month to date', 'label' => $month->format('M j').'–'.$end->format('j, Y')];
        } else {
            $number = min((int) ($filters['week'] ?? MonthWeeks::containing($month, $today)), count($weeks));
            $week = $weeks[$number - 1];
            $period = [
                'from' => $week['start'], 'to' => $week['end']->min($today)->max($week['start']), 'number' => $number,
                'title' => ['1st', '2nd', '3rd', '4th', '5th'][$number - 1].' week',
                'label' => $week['start']->format('F j').'–'.$week['end']->format('j, Y'),
            ];
        }

        // Every CRA active on some day shown: a CRA disabled later still counts on the days before (each day leaves them out from then).
        $cras = LeadGenerator::crasBetween($day->min($period['from']), $rangeEnd->max($period['to']));

        // Keep today's Pancake numbers fresh when today is on screen; it runs after the page has been sent.
        $showsToday = $rangeEnd->equalTo($today) || $today->betweenIncluded($period['from'], $period['to']);
        if ($showsToday && PancakeSync::isStale($today) && ! PancakeSync::isRunning($today)) {
            $pancake->syncLater($today);
        }

        $dayReports = [];
        foreach (CarbonPeriod::create($day, $rangeEnd) as $date) {
            $date = CarbonImmutable::instance($date)->startOfDay();
            $dayReports[] = ['day' => $date, 'report' => $report->for($cras, $date, $date)];
        }

        // Quick view under the weekly table: opens on this (or the picked) week vs the week before.
        $quickA = $mode === 'mtd' ? MonthWeeks::containing($month, $today->min($month->endOfMonth())) : $period['number'];
        $quickWeeks = array_map(fn (array $week) => [
            'value' => $week['start']->toDateString(),
            'label' => 'Week '.$week['number'].' · '.$week['label'].($today->betweenIncluded($week['start'], $week['end']) ? ' (so far)' : ''),
            'disabled' => $week['start']->greaterThan($today),
        ], $weeks);
        // In Week 1, last week is the month before's Week 4 (22–28), listed only for that.
        if ($quickA === 1) {
            $lastWeek = MonthWeeks::for($month->subMonth())[3];
            array_unshift($quickWeeks, ['value' => $lastWeek['start']->toDateString(), 'label' => 'Week 4 · '.$lastWeek['label'], 'disabled' => false]);
            $quickB = $lastWeek['start']->toDateString();
        } else {
            $quickB = $weeks[$quickA - 2]['start']->toDateString();
        }

        return view('report-summary.index', [
            'quickWeeks' => $quickWeeks,
            'quickWeekA' => $weeks[$quickA - 1]['start']->toDateString(),
            'quickWeekB' => $quickB,
            'mode' => $mode,
            'month' => $month,
            'weeks' => $weeks,
            'period' => $period,
            'day' => $day,
            'today' => $today,
            'periodReport' => $report->for($cras, $period['from'], $period['to']),
            'rangeEnd' => $rangeEnd,
            'isRange' => ! $rangeEnd->equalTo($day),
            'isCapped' => $isCapped,
            'dayReport' => $dayReports[0]['report'],
            'dayReports' => $dayReports,
            'missingAccounts' => $cras->filter(fn (User $cra) => $cra->is_active && ! $cra->pancake_name)->values(),
            'lastSync' => PancakeSync::lastSync($today),
        ]);
    }

    /**
     * Quick view figures (Gross, AOV, # of orders, NET, Conversion) for two days or two weeks, loaded by the page while
     * a quick view is open. Daily also sends the 14 days up to the later day for its chart (unless series=0). Weekly sends
     * each week's days; a shorter week (this week so far, or a Week 5) is set beside the same number of days of the other.
     */
    public function quickView(Request $request, ReportSummary $report): JsonResponse
    {
        $today = WorkingDate::realToday();
        $data = $request->validate([
            'mode' => ['required', Rule::in(['daily', 'weekly'])],
            'a' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString()],
            'b' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString()],
            'series' => ['nullable', 'boolean'],
        ]);
        $a = CarbonImmutable::parse($data['a'])->startOfDay();
        $b = CarbonImmutable::parse($data['b'])->startOfDay();

        return response()->json($data['mode'] === 'daily'
            ? $this->quickDaily($report, $a, $b, $today, $request->boolean('series', true))
            : $this->quickWeekly($report, $a, $b, $today));
    }

    /**
     * @return array{a: array<string, mixed>, b: array<string, mixed>, series: list<array<string, mixed>>}
     */
    private function quickDaily(ReportSummary $report, CarbonImmutable $a, CarbonImmutable $b, CarbonImmutable $today, bool $withSeries): array
    {
        $end = $a->max($b);
        $window = $withSeries ? array_map(fn (int $back) => $end->subDays($back), range(self::QUICK_DAYS - 1, 0)) : [];
        $dates = collect([...$window, $a, $b])->unique(fn (CarbonImmutable $date) => $date->toDateString())->sort()->values();
        $raw = $report->quickDays(LeadGenerator::crasBetween($dates->first(), $dates->last()), $dates, $today);
        $figures = fn (CarbonImmutable $date) => ReportSummary::quickFigures([$raw[$date->toDateString()]]);
        $day = fn (CarbonImmutable $date) => [
            'date' => $date->toDateString(),
            'label' => match (true) {
                $date->equalTo($today) => 'Today, '.$date->format('D M j').' (so far)',
                $date->equalTo($today->subDay()) => 'Yesterday, '.$date->format('D M j'),
                default => $date->format('D, M j'),
            },
            'short' => $date->format('M j'),
            'figures' => $figures($date),
        ];

        return [
            'a' => $day($a),
            'b' => $day($b),
            'series' => array_map(fn (CarbonImmutable $date) => [
                'date' => $date->toDateString(), 'top' => $date->format('D'), 'bottom' => $date->format('j'), 'short' => $date->format('M j'), 'figures' => $figures($date),
            ], $window),
        ];
    }

    /**
     * @return array{a: array<string, mixed>, b: array<string, mixed>, count: int}
     */
    private function quickWeekly(ReportSummary $report, CarbonImmutable $a, CarbonImmutable $b, CarbonImmutable $today): array
    {
        $weekOf = function (CarbonImmutable $date) use ($today): array {
            $week = MonthWeeks::for($date->startOfMonth())[MonthWeeks::containing($date->startOfMonth(), $date) - 1];
            $days = array_map(fn ($day) => CarbonImmutable::instance($day)->startOfDay(), CarbonPeriod::create($week['start'], $week['end']->min($today))->toArray());

            return [...$week, 'days' => $days, 'partial' => $week['end']->greaterThan($today)];
        };
        [$weekA, $weekB] = [$weekOf($a), $weekOf($b)];
        $count = min(count($weekA['days']), count($weekB['days']));
        $all = collect([...$weekA['days'], ...$weekB['days']])->unique(fn (CarbonImmutable $date) => $date->toDateString())->sort()->values();
        $raw = $report->quickDays(LeadGenerator::crasBetween($all->first(), $all->last()), $all, $today);

        $describe = function (array $week) use ($raw, $count): array {
            $used = array_slice($week['days'], 0, $count);
            $cut = count($week['days']) > $count;
            $span = $used[0]->format('M j').($count > 1 ? '–'.end($used)->format('j') : '');

            return [
                'label' => 'Week '.$week['number'].' · '.$span.($week['partial'] && ! $cut ? ' so far' : ''),
                'range' => $week['start']->format('M j').'–'.$week['end']->format('j'),
                'short' => $span,
                'cut' => $cut,
                'partial' => $week['partial'],
                'days' => array_map(fn (CarbonImmutable $date) => [
                    'date' => $date->toDateString(), 'short' => $date->format('M j'), 'figures' => ReportSummary::quickFigures([$raw[$date->toDateString()]]),
                ], $week['days']),
                'figures' => ReportSummary::quickFigures(array_map(fn (CarbonImmutable $date) => $raw[$date->toDateString()], $used)),
            ];
        };

        return ['a' => $describe($weekA), 'b' => $describe($weekB), 'count' => $count];
    }
}
