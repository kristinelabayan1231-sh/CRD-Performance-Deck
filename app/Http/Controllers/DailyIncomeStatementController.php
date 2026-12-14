<?php

namespace App\Http\Controllers;

use App\Models\ShecomProductCost;
use App\Services\DailyIncomeStatement;
use App\Services\DailyIsConflicts;
use App\Services\LeadGenerator;
use App\Services\ShecomClient;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

/**
 * Daily I.S.: the department's and each CRA's income statement per product for a day. Anyone with
 * daily_is.view_all sees the department and every CRA, or one CRA they pick, and sets each month's % Projected
 * Returns; otherwise a CRA sees their own.
 */
class DailyIncomeStatementController extends Controller
{
    public function index(Request $request, DailyIncomeStatement $statement, DailyIsConflicts $conflicts): View
    {
        $user = $request->user();
        $today = WorkingDate::realToday();
        $filters = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:'.$today->toDateString()],
            'cra' => ['nullable', 'integer'],
        ]);
        $day = CarbonImmutable::parse($filters['date'] ?? $today->toDateString());

        $canViewAll = $user->can('daily_is.view_all');
        // The CRAs active on that day (a CRA disabled later still shows on earlier days), and supervisors who sell as a
        // CRA by then: they have sales but no operating costs or Tax Allocation (those are shared among the CRAs).
        $allCras = LeadGenerator::salesCrasOn($day);
        $picked = $canViewAll ? $allCras->firstWhere('id', (int) ($filters['cra'] ?? 0)) : null;
        $cras = match (true) {
            ! $canViewAll => $allCras->where('id', $user->id)->values(),
            $picked !== null => collect([$picked]),
            default => $allCras,
        };

        return view('daily-is.index', [
            'day' => $day,
            'today' => $today,
            'cras' => $cras,
            'allCras' => $canViewAll ? $allCras : null,
            'craId' => $picked?->id,
            'showDepartment' => $canViewAll && $picked === null,
            'data' => $statement->day($cras, $day),
            'lines' => DailyIncomeStatement::LINES,
            'canSetReturns' => $canViewAll,
            // When Shecom's product costs were last saved (the Refresh product costs button).
            'productCostsAt' => $canViewAll ? ShecomProductCost::max('updated_at') : null,
            // Orders the Daily I.S. and the Report Summary count differently, for supervisors.
            'conflicts' => $canViewAll ? $conflicts->for($cras, $day) : null,
        ]);
    }

    /**
     * Fetch Shecom's product costs now instead of waiting for the hourly sync (shecom:product-costs).
     */
    public function refreshProductCosts(ShecomClient $shecom): RedirectResponse
    {
        try {
            $saved = ShecomProductCost::remember($shecom->productCosts());
        } catch (Throwable $e) {
            report($e);

            return back()->with('status', 'Shecom did not send the product costs. Try again in a minute.');
        }

        return back()->with('status', "Product costs refreshed from Shecom: {$saved} items have a cost.");
    }

    /**
     * Set the month's % Projected Returns (for every product card that month); empty clears it.
     */
    public function updateReturns(Request $request): RedirectResponse
    {
        abort_unless($request->user()->can('daily_is.view_all'), 403);

        $data = $request->validate([
            'month' => ['required', 'date_format:Y-m'],
            'returns_pct' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,2'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'cra' => ['nullable', 'integer'],
        ]);

        $month = CarbonImmutable::parse($data['month'].'-01');
        DailyIncomeStatement::saveReturnsPct($month, isset($data['returns_pct']) ? (float) $data['returns_pct'] : null, $request->user());

        return redirect()->route('daily-is.index', array_filter(['date' => $data['date'] ?? null, 'cra' => $data['cra'] ?? null]))
            ->with('status', '% Projected Returns for '.$month->format('F Y').' saved.');
    }
}
