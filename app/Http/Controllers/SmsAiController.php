<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\RestockReminder;
use App\Models\SmsAiTakeover;
use App\Models\User;
use App\Services\LeadGenerator;
use App\Support\SmsAiSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The AI follow-up agent's switches: website-wide in Settings → SMS Reminders (trackers, spend limit, what it answers
 * on its own), each CRA's switch and shift on her AI agent card (SMS Reminders → Schedule), each product's notes the AI
 * answers questions from (Templates), and taking a customer over from the AI in Conversations.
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
     * A CRA's AI agent on/off and shift (follow-ups go out during it).
     */
    public function cra(Request $request, User $user): RedirectResponse
    {
        abort_unless(LeadGenerator::cras()->contains('id', $user->id), 404);

        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'shift_start' => ['required', 'date_format:H:i'],
            'shift_end' => ['required', 'date_format:H:i', 'after:shift_start'],
        ]);

        $user->update(['sms_ai_enabled' => $request->boolean('enabled'), 'shift_start' => $data['shift_start'], 'shift_end' => $data['shift_end']]);

        return back()->with('status', $user->displayName().'\'s AI agent is '.($user->sms_ai_enabled ? 'on' : 'off').': follow-ups go out '
            .SmsAiSettings::timeLabel($data['shift_start']).'–'.SmsAiSettings::timeLabel($data['shift_end']).'.');
    }

    public function productNotes(Request $request, Product $product): RedirectResponse
    {
        $data = $request->validate(['ai_notes' => ['nullable', 'string', 'max:3000']]);
        $product->update(['ai_notes' => trim((string) ($data['ai_notes'] ?? '')) ?: null]);

        return back()->with('status', "Notes for {$product->name} saved: the AI answers questions about it from them.");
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
