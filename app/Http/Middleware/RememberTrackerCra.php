<?php

namespace App\Http\Middleware;

use App\Models\Lead;
use App\Models\User;
use App\Services\ExclusiveLeads;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Exclusive Lead Tracker and its texting pages show one CRA, picked with ?cra=. Someone who sees every CRA's texts
 * (a supervisor) loses it on any link or form that doesn't carry it, and the texting pages then fell back to the
 * Segmentation Tracker. The CRA last picked is remembered for the session and used when a page is opened without one;
 * with none picked yet, the first exclusive CRA, as the tracker itself opens. An empty ?cra= (every CRA) is left as is.
 */
class RememberTrackerCra
{
    public const SESSION_KEY = 'tracker.cra';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($request->isMethod('GET') && $user?->can('sms_reminders.view_all') && ! $user->isExclusiveOn(Lead::today())) {
            $picked = $request->query('cra');

            if (ctype_digit((string) $picked)) {
                $request->session()->put(self::SESSION_KEY, (int) $picked);
            } elseif (! $request->query->has('cra') && ($craId = $this->defaultCra($request))) {
                $request->merge(['cra' => (string) $craId]);
            }
        }

        return $next($request);
    }

    private function defaultCra(Request $request): ?int
    {
        $remembered = $request->session()->get(self::SESSION_KEY);
        if ($remembered && User::whereKey($remembered)->where('is_active', true)->exists()) {
            return (int) $remembered;
        }

        return app(ExclusiveLeads::class)->cras()->first(fn (User $cra) => $cra->isExclusiveOn(Lead::today()))?->id;
    }
}
