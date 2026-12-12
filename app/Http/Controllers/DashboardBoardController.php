<?php

namespace App\Http\Controllers;

use App\Services\CrdBoard;
use App\Support\WorkingDate;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The CRD Board's contents, loaded when the board opens on the dashboard (CrdBoard). Today's Gross Sales is the Running
 * Sales snapshot, so "as of" is when it was taken. ?day=yesterday shows yesterday as a whole day instead of today's running figures.
 */
class DashboardBoardController extends Controller
{
    public function __invoke(Request $request, CrdBoard $board): View
    {
        $yesterday = ($request->validate(['day' => ['nullable', 'in:today,yesterday']])['day'] ?? null) === 'yesterday';
        $day = WorkingDate::realToday();

        $figures = $board->for($yesterday ? $day->subDay() : $day);

        return view('dashboard.board', [
            ...$figures,
            'asOf' => $yesterday ? null : ($figures['fetchedAt'] ?? now())->setTimezone(config('segmentation.timezone')),
        ]);
    }
}
