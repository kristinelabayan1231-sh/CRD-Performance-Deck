<?php

namespace App\Http\Controllers;

use App\Models\MonthlyCostRow;
use App\Models\Setting;
use App\Services\LeadGenerator;
use App\Services\McPayroll;
use App\Support\MonthlyCost;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * CRD - MC: the Customer Retention Dept.'s positions, salaries and monthly cost (managers and supervisors only), kept per
 * month: the page shows one month (?month=Y-m, default this month, up to this month) and every change is that month's
 * alone. A month opened for the first time starts as a copy of the month before. Each change is saved as that month's
 * payroll for the MC / salaries API.
 */
class MonthlyCostController extends Controller
{
    public function index(Request $request): View
    {
        $month = $this->month($request);
        MonthlyCostRow::ensureMonth($month);
        $cost = (new MonthlyCost)->forMonth($month);

        $rows = MonthlyCostRow::with('cra')->where('month', $month)->orderBy('sort_order')->orderBy('id')->get();
        $lastChange = collect([
            MonthlyCostRow::withTrashed()->where('month', $month)->with('editor')->latest('updated_at')->first(),
            Setting::where('key', 'like', MonthlyCost::monthPrefix($month).'%')->with('editor')->latest('updated_at')->first(),
        ])->filter()->sortByDesc('updated_at')->first();
        $current = self::currentMonth();

        return view('monthly-cost.index', [
            'month' => CarbonImmutable::parse($month.'-01'),
            'isCurrentMonth' => $month === $current,
            'firstMonth' => MonthlyCostRow::months()[0] ?? $current,
            'currentMonth' => $current,
            'rows' => $rows,
            'cost' => $cost,
            // A disabled CRA's own row stays listed but leaves the totals (MonthlyCostRow::countsOn).
            'totals' => $cost->totals($rows->reject(fn (MonthlyCostRow $row) => $month === $current ? $row->isForDisabledCra() : ! $row->countsOn(self::lastDay($month)))),
            'shared' => $cost->shared(),
            'lastChange' => $lastChange,
            'cras' => LeadGenerator::cras(),
        ]);
    }

    public function store(Request $request, McPayroll $payroll): RedirectResponse
    {
        $month = $this->month($request);
        MonthlyCostRow::ensureMonth($month);

        MonthlyCostRow::create([
            ...$this->validatedRow($request),
            'month' => $month,
            'sort_order' => (int) MonthlyCostRow::where('month', $month)->max('sort_order') + 1,
            'updated_by' => $request->user()->id,
        ]);

        $payroll->record($month);

        return back()->with('status', 'Row added.');
    }

    public function update(Request $request, MonthlyCostRow $row, McPayroll $payroll): RedirectResponse
    {
        $row->update([...$this->validatedRow($request), 'updated_by' => $request->user()->id]);

        $payroll->record($row->month);

        return back()->with('status', 'Row saved.');
    }

    /**
     * This month: the row leaves CRD - MC from today; the days before still count it (Monthly MNI, Daily I.S.). A past
     * month: the row leaves that whole month. Other months keep their own copy.
     */
    public function destroy(MonthlyCostRow $row, McPayroll $payroll): RedirectResponse
    {
        $timezone = config('segmentation.timezone');
        $isPast = $row->month < self::currentMonth();

        $row->forceFill(['deleted_at' => $isPast ? CarbonImmutable::parse($row->month.'-01', $timezone) : now()])->save();

        $payroll->record($row->month);

        return back()->with('status', $isPast
            ? 'Row removed from '.CarbonImmutable::parse($row->month.'-01')->format('F Y').'.'
            : 'Row removed. It still counts on the days before today.');
    }

    /**
     * Save the shared salaries, government benefits, daily rates and incentives. Only the settings sent
     * are saved, so the Gov. benefits card can save its three on their own.
     */
    public function settings(Request $request, McPayroll $payroll): RedirectResponse
    {
        $month = $this->month($request);
        MonthlyCostRow::ensureMonth($month);

        $rules = collect(config('monthly_cost.defaults'))->map(fn ($default, string $key) => match (true) {
            str_ends_with($key, '_share') => ['sometimes', 'required', 'numeric', 'min:0', 'max:100'],
            $key === 'working_days' => ['sometimes', 'required', 'numeric', 'min:1', 'max:31'],
            default => ['sometimes', 'required', 'numeric', 'min:0', 'max:9999999999'],
        })->all();

        foreach ($request->validate($rules) as $key => $value) {
            Setting::put(MonthlyCost::monthPrefix($month).$key, $value, $request->user());
        }

        $payroll->record($month);

        return back()->with('status', 'Settings saved.');
    }

    /**
     * Position, name (blank = vacant), the CRA it belongs to (for the Monthly MNI) and the monthly salary.
     *
     * @return array{position: string, name: ?string, user_id: ?int, pay_type: string, salary: string}
     */
    private function validatedRow(Request $request): array
    {
        $data = $request->validate([
            'position' => ['required', 'string', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            'salary' => ['required', 'numeric', 'min:0', 'max:9999999999'],
        ], [
            'salary.required' => 'Enter the monthly salary.',
        ]);

        return [
            'position' => $data['position'],
            'name' => $data['name'] ?? null,
            'user_id' => $data['user_id'] ?? null,
            'pay_type' => MonthlyCostRow::FIXED,
            'salary' => $data['salary'],
        ];
    }

    /**
     * The month asked for (?month=Y-m), this month by default; a month not started yet is refused.
     */
    private function month(Request $request): string
    {
        $current = self::currentMonth();
        $month = $request->validate([
            'month' => ['nullable', 'date_format:Y-m', 'before_or_equal:'.$current],
        ], ['month.before_or_equal' => 'That month has not started yet.'])['month'] ?? $current;

        return $month;
    }

    private static function currentMonth(): string
    {
        return now(config('segmentation.timezone'))->format('Y-m');
    }

    private static function lastDay(string $month): CarbonImmutable
    {
        return CarbonImmutable::parse($month.'-01', config('segmentation.timezone'))->endOfMonth()->startOfDay();
    }
}
