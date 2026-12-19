<?php

namespace App\Http\Controllers;

use App\Services\CrdBoard;
use App\Services\DailyIsConflicts;
use App\Services\LeadGenerator;
use App\Support\WorkingDate;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The CRD Board's contents, loaded when the board opens on the dashboard (CrdBoard). Today's Gross Sales is the Running
 * Sales snapshot, so "as of" is when it was taken. ?day=yesterday shows yesterday as a whole day instead of today's running figures.
 * Orders the Daily I.S. and the Report Summary count differently on the board's three days (DailyIsConflicts) show as a
 * warning above the board, left out of its screenshot, so a board with mismatched figures isn't sent as the report.
 */
class DashboardBoardController extends Controller
{
    public function __invoke(Request $request, CrdBoard $board, DailyIsConflicts $conflicts): View
    {
        $yesterday = ($request->validate(['day' => ['nullable', 'in:today,yesterday']])['day'] ?? null) === 'yesterday';
        $day = WorkingDate::realToday();

        $shown = $yesterday ? $day->subDay() : $day;
        $figures = $board->for($shown);
        $from = $shown->subDays(2);

        return view('dashboard.board', [
            ...$figures,
            'conflicts' => $conflicts->for(LeadGenerator::salesCrasBetween($from, $shown), $shown, $from),
            'asOf' => $yesterday ? null : ($figures['fetchedAt'] ?? now())->setTimezone(config('segmentation.timezone')),
        ]);
    }
}
