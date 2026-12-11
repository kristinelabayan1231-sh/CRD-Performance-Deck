<?php

namespace App\Http\Controllers;

use App\Services\CraGrossSales;
use App\Services\LeadGenerator;
use App\Support\SalesGoals;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * CRA Gross Sales & IBSC: the year so far per CRA (Running # of Orders, Gross, Net Income, rate, ACB), the leadership's
 * ACB, and the months, one figure at a time (?show: Gross above Net Income, POS orders or AOV). Gross and Net Income
 * come from Actual Income, read-only here: a figure is changed on its Actual Income card.
 */
class CraGrossSalesController extends Controller
{
    /** What the months show: key => tab label. */
    public const SHOWS = ['sales' => 'Gross & NI', 'orders' => 'Orders', 'aov' => 'AOV'];

    public function index(Request $request, CraGrossSales $sales): View
    {
        $filters = $request->validate([
            'year' => ['nullable', 'integer', 'min:2020', 'max:2100'],
            'show' => ['nullable', Rule::in(array_keys(self::SHOWS))],
        ]);
        $year = (int) ($filters['year'] ?? WorkingDate::realToday()->year);
        $data = $sales->year(LeadGenerator::crasBetween(CarbonImmutable::create($year), CarbonImmutable::create($year, 12, 31)), $year);

        return view('cra-gross-sales.index', [
            'year' => $year,
            'cras' => $data['rows'],
            'data' => $data,
            // The months show Gross above Net Income, the POS orders or the AOV.
            'show' => $filters['show'] ?? 'sales',
            'shows' => self::SHOWS,
            // Each CRA's monthly Net Income goal: a month under it shows amber.
            'goal' => SalesGoals::craNetIncomeMonthly(),
            'cap' => (float) config('segmentation.acb.cap'),
            'rate' => (float) config('segmentation.acb.rate'),
        ]);
    }
}
