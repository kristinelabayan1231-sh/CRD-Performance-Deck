<?php

namespace App\Http\Controllers;

use App\Http\Requests\SmsScheduleRequest;
use App\Models\RestockReminder;
use App\Models\Setting;
use App\Models\SmsAiCall;
use App\Models\SmsReply;
use App\Models\User;
use App\Services\HandOverClock;
use App\Services\LeadGenerator;
use App\Services\SmsSender;
use App\Support\SmsAiSettings;
use App\Support\SmsSettings;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Settings → SMS Reminders: on/off, the default automatic send time and windows, the daily cap per phone, each CRA
 * phone's readiness and schedule (the same one she sets in SMS Reminders → Schedule), and a test text through a CRA's phone.
 */
class SmsReminderSettingController extends Controller
{
    public function index(): View
    {
        return view('settings.sms-reminders', [
            'enabled' => SmsSettings::enabled(),
            'sendTime' => SmsSettings::sendTime(),
            'dailyCap' => SmsSettings::dailyCap(),
            'overdueBody' => SmsSettings::overdueBody(),
            'firstPromoBody' => SmsSettings::firstPromoBody(),
            // Who gets customers left waiting over an hour (HandOverClock): anyone who sees every CRA's texts.
            'escalationUsers' => User::where('is_active', true)->orderBy('display_name')->get()->filter(fn (User $user) => $user->can('sms_reminders.view_all'))->values(),
            'escalateTo' => HandOverClock::escalateTo(),
            'cras' => LeadGenerator::cras()->map(fn (User $cra) => ['cra' => $cra, 'link' => SmsSender::linkFor($cra), 'hasToken' => (bool) $cra->recording_token,
                'schedule' => SmsSettings::scheduleFor($cra), 'scheduleLabel' => SmsSettings::scheduleLabel($cra)]),
            'default' => SmsSettings::scheduleFor(null),
            'replyUrl' => route('api.sms-replies.store'),
            'sentUrl' => route('api.sms-sent.store'),
            'windows' => SmsSettings::windows(),
            // The AI follow-up agent's website switches, and this month's spend.
            'ai' => [
                'hasKey' => SmsAiSettings::hasKey(),
                'model' => (string) config('sms_ai.model'),
                'exclusive' => SmsAiSettings::trackerOn(SmsAiSettings::EXCLUSIVE),
                'segmentation' => SmsAiSettings::trackerOn(SmsAiSettings::SEGMENTATION),
                'limit' => SmsAiSettings::monthlyLimit(),
                'spent' => SmsAiCall::spentThisMonth(),
                'auto' => SmsAiSettings::auto(),
                'cras' => LeadGenerator::cras()->filter(fn (User $cra) => $cra->sms_ai_enabled)->map(fn (User $cra) => $cra->displayName())->values(),
            ],
            // CRA shifts: the AI agent works only inside each CRA's shift.
            'shiftCras' => LeadGenerator::cras(),
            'defaultShift' => config('sms_ai.default_shift'),
        ]);
    }

    /**
     * The second sending window is optional (both times blank = one window); each ends after it starts, and the second
     * starts after the first ends.
     */
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'send_time' => ['required', 'date_format:H:i'],
            'daily_cap' => ['required', 'integer', 'min:1', 'max:1000'],
            'overdue_body' => ['nullable', 'string', 'max:480'],
            'first_promo_body' => ['nullable', 'string', 'max:480'],
            'escalate_to' => ['nullable', 'array'],
            'escalate_to.*' => ['integer', 'exists:users,id'],
            'windows.0.from' => ['required', 'date_format:H:i'],
            'windows.0.until' => ['required', 'date_format:H:i', 'after:windows.0.from'],
            'windows.1.from' => ['nullable', 'required_with:windows.1.until', 'date_format:H:i', 'after_or_equal:windows.0.until'],
            'windows.1.until' => ['nullable', 'required_with:windows.1.from', 'date_format:H:i', 'after:windows.1.from'],
        ], [
            'windows.0.until.after' => 'The morning window has to end after it starts.',
            'windows.1.until.after' => 'The afternoon window has to end after it starts.',
            'windows.1.from.after_or_equal' => 'The afternoon window has to start after the morning one ends.',
        ]);
        $windows = array_values(array_filter($data['windows'], fn (array $window) => filled($window['from'] ?? null)));

        Setting::put(SmsSettings::ENABLED, $request->boolean('enabled') ? '1' : '0', $request->user());
        Setting::put(SmsSettings::SEND_TIME, $data['send_time'], $request->user());
        Setting::put(SmsSettings::DAILY_CAP, (string) $data['daily_cap'], $request->user());
        Setting::put(SmsSettings::WINDOWS, json_encode($windows), $request->user());
        if ($request->has('overdue_body')) {
            // Blank goes back to the built-in text.
            Setting::put(SmsSettings::OVERDUE_BODY, trim((string) ($data['overdue_body'] ?? '')) ?: null, $request->user());
        }
        if ($request->has('first_promo_body')) {
            Setting::put(SmsSettings::FIRST_PROMO_BODY, trim((string) ($data['first_promo_body'] ?? '')) ?: null, $request->user());
        }
        if ($request->has('escalation_shown')) {
            Setting::put(HandOverClock::ESCALATE_TO, json_encode(array_values(array_unique(array_map('intval', $data['escalate_to'] ?? [])))), $request->user());
        }

        return back()->with('status', 'SMS Reminders saved.');
    }

    /**
     * One test text from a CRA's phone to the number typed in, to check the "Send reminder" macro.
     */
    public function test(Request $request, SmsSender $sender): RedirectResponse
    {
        $request->merge(['number' => preg_replace('/[\s\-()]/', '', (string) $request->input('number'))]);
        $data = $request->validate([
            'cra' => ['required', 'integer', Rule::in(LeadGenerator::cras()->pluck('id')->all())],
            'number' => ['required', 'string', 'regex:/^(\+?63|0)?9\d{9}$/'],
        ], ['number.regex' => 'Type a PH mobile number, e.g. 0917 123 4567.']);
        $cra = User::findOrFail($data['cra']);

        $result = $sender->send($cra, $data['number'], "Test text from the CRD Performance Deck via {$cra->displayName()}'s phone. Reply YES to check replies come back.", SmsSender::TEST_REF);

        if ($result === SmsSender::SENT) {
            SmsReply::rememberTest(LeadGenerator::normalizePhone($data['number']), $cra->id);
        }

        return $result === SmsSender::SENT
            ? back()->with('status', "Test text handed to {$cra->displayName()}'s phone. Once the phone confirms it went out, the phone shows as ready below; check it arrived, then reply YES and look for it in SMS Reminders → Replies.")
            : back()->withErrors(['test' => SmsSender::explain($result)]);
    }

    /**
     * A CRA's schedule for automatic texts, as she sets it in SMS Reminders → Schedule.
     */
    public function schedule(SmsScheduleRequest $request, User $user): RedirectResponse
    {
        abort_unless(LeadGenerator::cras()->contains('id', $user->id), 404);
        $wasOn = $user->sms_auto_send;
        $user->forceFill($request->schedule($user))->save();
        if ($wasOn && ! $user->sms_auto_send) {
            RestockReminder::stopQueueOf($user->id);
        }

        return back()->with('status', SmsScheduleController::savedMessage($user));
    }

    /**
     * Pause a CRA's phone for texts up to a day (it sends again on that day, by itself), or resume it now (blank day).
     * While paused nothing is sent from it, the AI's answers included; its queued texts wait.
     */
    public function pause(Request $request, User $user): RedirectResponse
    {
        abort_unless(LeadGenerator::cras()->contains('id', $user->id), 404);
        $until = $request->validate(['paused_until' => ['nullable', 'date', 'after:'.WorkingDate::realToday()->toDateString()]], [
            'paused_until.after' => 'Pick a day after today: the phone sends again on that day.',
        ])['paused_until'] ?? null;

        $user->forceFill(['sms_paused_until' => $until])->save();

        return back()->with('status', $until
            ? "{$user->displayName()}'s phone is paused: no texts until ".CarbonImmutable::parse($until)->format('M j').', when it sends again by itself.'
            : "{$user->displayName()}'s phone is no longer paused.");
    }

    /**
     * Mark a CRA's phone ready for texts by hand (it already sends without the macro's confirm step: its texts count as
     * sent once the phone takes them), or not ready (nothing is sent from it until a text is confirmed).
     */
    public function ready(Request $request, User $user): RedirectResponse
    {
        abort_unless(LeadGenerator::cras()->contains('id', $user->id), 404);
        $ready = $request->validate(['ready' => ['required', 'boolean']])['ready'];

        $user->forceFill($ready
            ? ['sms_confirmed_at' => $user->sms_confirmed_at ?? now(), 'sms_marked_ready_by' => $request->user()->id]
            : ['sms_confirmed_at' => null, 'sms_marked_ready_by' => null])->save();

        return back()->with('status', $ready
            ? "{$user->displayName()}'s phone is ready for texts."
            : "{$user->displayName()}'s phone isn't ready for texts: nothing is sent from it until a test text is confirmed.");
    }
}
