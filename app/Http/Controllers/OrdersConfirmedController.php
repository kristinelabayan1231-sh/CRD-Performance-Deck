<?php

namespace App\Http\Controllers;

use App\Services\LeadGenerator;
use App\Services\SmsOrdersFromTexts;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Exclusive Lead Tracker → Orders Confirmed: orders customers made after our texts (SmsOrdersFromTexts), for a day
 * range, grouped by the day they ordered. A CRA sees her own; someone who sees every CRA's texts picks the CRA or all.
 */
class OrdersConfirmedController extends Controller
{
    /** Longest range shown at once, in days. */
    private const MAX_DAYS = 92;

    public function index(Request $request, SmsOrdersFromTexts $orders): View
    {
        $filters = $request->validate([
            'period' => ['nullable', Rule::in(['today', 'week', 'month'])],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'sort' => ['nullable', Rule::in(['newest', 'oldest'])],
            'show' => ['nullable', Rule::in(['ai', 'reply', 'created', 'website', 'pancake', 'canceled'])],
            'cra' => ['nullable', 'integer'],
        ]);
        $user = $request->user();
        $craId = $user->can('sms_reminders.view_all') ? ($filters['cra'] ?? null) : $user->id;
        $today = CarbonImmutable::now(config('segmentation.timezone'))->startOfDay();

        $period = isset($filters['from']) ? null : ($filters['period'] ?? 'month');
        [$from, $to] = match ($period) {
            'today' => [$today, $today],
            'week' => [$today->startOfWeek(), $today],
            'month' => [$today->startOfMonth(), $today],
            default => [CarbonImmutable::parse($filters['from'], config('segmentation.timezone')), CarbonImmutable::parse($filters['to'] ?? $filters['from'], config('segmentation.timezone'))],
        };
        if ($from->diffInDays($to) > self::MAX_DAYS) {
            $from = $to->subDays(self::MAX_DAYS);
        }

        $all = $orders->between($craId, $from, $to, ($filters['sort'] ?? 'newest') === 'oldest');
        $show = $filters['show'] ?? null;
        $listed = match ($show) {
            'canceled' => $all->where('canceled', true),
            'website' => $all->where('made_here', true),
            'pancake' => $all->where('made_here', false),
            null => $all,
            default => $all->where('source', $show),
        };
        $live = $all->where('canceled', false);
        $fromReply = $all->whereIn('source', ['ai', 'reply'])->filter(fn (array $row) => $row['replied_at'] !== null);

        return view('sms-reminders.orders-confirmed', [
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'sort' => $filters['sort'] ?? 'newest',
            'show' => $show,
            'craId' => $craId,
            'cras' => $user->can('sms_reminders.view_all') ? LeadGenerator::cras() : collect(),
            'days' => $listed->groupBy(fn (array $row) => $row['ordered_at']->toDateString()),
            'counts' => [
                'all' => $all->count(),
                'ai' => $all->where('source', 'ai')->count(),
                'reply' => $all->where('source', 'reply')->count(),
                'created' => $all->where('source', 'created')->count(),
                'website' => $all->where('made_here', true)->count(),
                'pancake' => $all->where('made_here', false)->count(),
                'canceled' => $all->where('canceled', true)->count(),
                'tsd' => $live->where('tsd', true)->count(),
            ],
            'sales' => (float) $live->sum('amount'),
            'canceledAmount' => (float) $all->where('canceled', true)->sum('amount'),
            'replyToOrderDays' => $fromReply->isEmpty() ? null : round($fromReply->avg(fn (array $row) => $row['replied_at']->diffInMinutes($row['ordered_at']) / 1440), 1),
        ]);
    }
}
