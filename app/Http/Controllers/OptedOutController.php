<?php

namespace App\Http\Controllers;

use App\Services\SmsConversations;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Exclusive Lead Tracker → Opted out: customers who get no texts because they replied STOP or asked their CRA, newest
 * first, with their chat and "Allow texts again" (SmsConversationController::allow). A CRA sees her own customers; who
 * sees every CRA's texts picks the CRA.
 */
class OptedOutController extends Controller
{
    public function index(Request $request, SmsConversations $conversations): View
    {
        $user = $request->user();
        $filters = $request->validate([
            'cra' => ['nullable', 'integer'],
            'how' => ['nullable', Rule::in(['stop', 'asked'])],
            'q' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:20'],
            'all' => ['nullable', 'boolean'],
        ]);
        $craId = $user->can('sms_reminders.view_all') ? ($filters['cra'] ?? null) : $user->id;
        $rows = $conversations->optedOut($craId, $filters['how'] ?? null, $filters['q'] ?? null, max(1, $request->integer('page', 1)));
        $page = $conversations->page($user, $craId, $filters['phone'] ?? $rows->first()['phone_key'] ?? null, (bool) ($filters['all'] ?? false));

        return view('sms-reminders.opted-out', [
            ...$page,
            'rows' => $rows,
            'how' => $filters['how'] ?? null,
            'optedOutCounts' => $conversations->optedOutCounts($craId),
            'selected' => $rows->getCollection()->firstWhere('phone_key', $page['phone']),
        ]);
    }
}
