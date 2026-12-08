<?php

namespace App\Http\Controllers;

use App\Services\LeadGenerator;
use App\Services\SmsAiPerformance;
use App\Support\SmsAiSettings;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Exclusive Lead Tracker → AI Performance: texts, replies, AI calls and cost, orders from texts, what's not catered yet,
 * products and the CVR check, per CRA and per day (SmsAiPerformance). A CRA sees her own; someone who sees every CRA's
 * texts picks the CRA or all.
 */
class AiPerformanceController extends Controller
{
    /** Longest range shown at once, in days. */
    private const MAX_DAYS = 92;

    public function index(Request $request, SmsAiPerformance $performance): View
    {
        $filters = $request->validate([
            'period' => ['nullable', Rule::in(['today', 'week', 'month'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'cra' => ['nullable', 'integer'],
        ]);
        $user = $request->user();
        $tz = config('segmentation.timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();

        $period = isset($filters['from']) ? null : ($filters['period'] ?? 'month');
        [$from, $to] = match ($period) {
            'today' => [$today, $today],
            'week' => [$today->startOfWeek(), $today],
            'month' => [$today->startOfMonth(), $today],
            default => [CarbonImmutable::parse($filters['from'], $tz), CarbonImmutable::parse($filters['to'] ?? $filters['from'], $tz)],
        };
        if ($from->diffInDays($to) > self::MAX_DAYS) {
            $from = $to->subDays(self::MAX_DAYS);
        }

        $viewAll = $user->can('sms_reminders.view_all');
        $craId = $viewAll ? ($filters['cra'] ?? null) : $user->id;
        $everyCra = $viewAll ? LeadGenerator::crasBetween($from, $to) : collect([$user]);
        $shown = $craId ? $everyCra->where('id', (int) $craId)->values() : $everyCra;

        return view('sms-reminders.ai-performance', [
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'craId' => $craId,
            'cras' => $viewAll ? $everyCra : collect(),
            'report' => $performance->report($shown, $from, $to),
            'spendLimit' => SmsAiSettings::monthlyLimit(),
        ]);
    }
}
