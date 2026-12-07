<?php

namespace App\Http\Controllers;

use App\Models\RestockReminder;
use App\Models\SmsAiTakeover;
use App\Services\LeadGenerator;
use App\Support\SmsAiSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The AI follow-up agent's switches: website-wide in Settings → SMS Reminders (trackers, spend limit, what it answers
 * on its own), each CRA's shift and switch (CRA shifts, same page), and taking a customer over from the AI in
 * Conversations.
 */
class SmsAiController extends Controller
{
    public function settings(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'exclusive' => ['sometimes', 'boolean'],
            'segmentation' => ['sometimes', 'boolean'],
            'monthly_limit_usd' => ['required', 'numeric', 'min:0', 'max:1000'],
            'auto' => ['sometimes', 'array'],
            'auto.*' => [Rule::in(array_keys(SmsAiSettings::AUTO))],
        ]);

        SmsAiSettings::setTracker(SmsAiSettings::EXCLUSIVE, $request->boolean('exclusive'), $request->user());
        SmsAiSettings::setTracker(SmsAiSettings::SEGMENTATION, $request->boolean('segmentation'), $request->user());
        SmsAiSettings::setMonthlyLimit((float) $data['monthly_limit_usd'], $request->user());
        SmsAiSettings::setAuto($data['auto'] ?? [], $request->user());

        return back()->with('status', 'AI follow-up agent saved.');
    }

    /**
     * Settings → SMS Reminders → CRA shifts: each CRA's shift (the AI agent texts and answers only inside it) and her AI
     * agent on/off. Days off still come from CRA Schedule.
     */
    public function shifts(Request $request): RedirectResponse
    {
        $cras = LeadGenerator::cras()->keyBy('id');
        $data = $request->validate([
            'shifts' => ['required', 'array'],
            'shifts.*.start' => ['required', 'date_format:H:i'],
            'shifts.*.end' => ['required', 'date_format:H:i'],
            'shifts.*.ai' => ['sometimes', 'boolean'],
        ], [], ['shifts.*.start' => 'shift start', 'shifts.*.end' => 'shift end']);

        $saved = 0;
        foreach ($data['shifts'] as $id => $shift) {
            $cra = $cras->get((int) $id);
            if (! $cra) {
                continue;
            }
            if ($shift['end'] <= $shift['start']) {
                return back()->withErrors(['shifts' => "{$cra->displayName()}'s shift has to end after it starts."])->withInput();
            }
            $aiOn = (bool) ($shift['ai'] ?? false);
            // Switched on now: the AI answers only replies from here on, never older ones waiting for her.
            $cra->update(['shift_start' => $shift['start'], 'shift_end' => $shift['end'], 'sms_ai_enabled' => $aiOn,
                ...($aiOn && ! $cra->sms_ai_enabled ? ['sms_ai_on_at' => now()] : [])]);
            $saved++;
        }

        return back()->with('status', "CRA shifts saved ({$saved} CRAs): the AI agent texts and answers only inside them.");
    }

    /**
     * Take the customer over from the AI (it stops answering them), or hand them back.
     */
    public function takeover(Request $request, string $phoneKey): RedirectResponse
    {
        // Their own customer, or anyone who sees every CRA's texts.
        $latest = RestockReminder::where('phone_key', $phoneKey)->orderByDesc('remind_on')->orderByDesc('id')->firstOrFail();
        abort_unless($latest->user_id === $request->user()->id || $request->user()->can('sms_reminders.view_all'), 403);

        if ($request->boolean('back')) {
            SmsAiTakeover::where('phone_key', $phoneKey)->delete();

            return back()->with('status', 'Handed back: the AI answers this customer again.');
        }

        SmsAiTakeover::firstOrCreate(['phone_key' => $phoneKey], ['user_id' => $request->user()->id]);

        return back()->with('status', 'You took over this chat: the AI no longer answers this customer.');
    }
}
