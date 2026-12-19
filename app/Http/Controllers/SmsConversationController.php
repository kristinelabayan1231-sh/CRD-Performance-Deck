<?php

namespace App\Http\Controllers;

use App\Models\CallRecording;
use App\Models\DoNotText;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\SmsAiTakeover;
use App\Models\SmsMessage;
use App\Models\SmsReply;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Services\HandOverClock;
use App\Services\PancakeOrderCreator;
use App\Services\PhoneDialer;
use App\Services\RestockReminders;
use App\Services\SmsConversations;
use App\Services\SmsReplyFollowUps;
use App\Services\SmsSender;
use App\Support\SmsAiSettings;
use App\Support\SmsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * SMS Reminders → Conversations: each customer's texts and replies as a chat. The CRA replies from their phone (not
 * counted in the daily limit), calls, marks the customer reordered (follow-ups stop) or schedules a follow-up. A CRA
 * sees their own customers; sms_reminders.view_all sees every CRA's.
 */
class SmsConversationController extends Controller
{
    public function index(Request $request, SmsConversations $conversations): View
    {
        $user = $request->user();
        $filters = $request->validate([
            'cra' => ['nullable', 'integer'],
            'show' => ['nullable', Rule::in(['grouped', 'reply', 'reorder', 'ai', 'all'])],
            'group' => ['nullable', Rule::in(array_keys(SmsConversations::GROUPS))],
            'q' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:20'],
            'all' => ['nullable', 'boolean'],
            // The Show dropdown: a group, or "all" for everyone texted.
            'filter' => ['nullable', Rule::in([...array_keys(SmsConversations::GROUPS), 'all'])],
            'day' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $craId = $user->can('sms_reminders.view_all') ? ($filters['cra'] ?? null) : $user->id;
        if (array_key_exists('filter', $filters)) {
            $filters['show'] = $filters['filter'] === 'all' ? 'all' : 'grouped';
            $filters['group'] = $filters['filter'] === 'all' ? null : $filters['filter'];
        }
        // Everyone who replied, in groups (Needs an answer first); "All" lists everyone texted too.
        $show = $filters['show'] ?? 'grouped';
        $group = $show === 'grouped' ? ($filters['group'] ?? null) : null;
        // One day at a time, today unless picked; a search looks through every day.
        $tz = config('segmentation.timezone');
        $today = CarbonImmutable::now($tz)->startOfDay();
        $day = isset($filters['day']) ? CarbonImmutable::parse($filters['day'], $tz)->min($today) : $today;
        $listDay = filled($filters['q'] ?? null) ? null : $day;

        $threads = $conversations->threads($craId, $show, $filters['q'] ?? null, max(1, $request->integer('page', 1)), $group, $listDay);

        return view('sms-reminders.conversations', [
            ...$conversations->page($user, $craId, $filters['phone'] ?? $threads->first()['phone_key'] ?? null, (bool) ($filters['all'] ?? false)),
            'box' => 'replies',
            'threads' => $threads,
            'clocks' => app(HandOverClock::class)->waiting($craId ? (int) $craId : null)->keyBy('phone_key'),
            'show' => $show,
            'group' => $group,
            'day' => $day,
            'listDay' => $listDay,
            'isToday' => $day->equalTo($today),
            'reorderedOnDay' => $conversations->reorderedOn($craId, $day),
            'groupCounts' => $show === 'grouped' ? $conversations->groupCounts($craId, $listDay) : [],
        ]);
    }

    /**
     * One customer's chat on its own, for the tracker's conversation panel.
     */
    public function chat(Request $request, string $phoneKey, SmsConversations $conversations): View
    {
        $latest = $this->latestFor($request->user(), $phoneKey);
        $filters = $request->validate(['all' => ['nullable', 'boolean']]);

        return view('sms-reminders.chat', [
            'thread' => $conversations->thread($phoneKey, (bool) ($filters['all'] ?? false)),
            'phone' => $phoneKey,
            'canDial' => (bool) $request->user()->call_webhook_url,
            'optedOut' => DoNotText::has($phoneKey),
            'templates' => SmsTemplate::where('user_id', $latest->user_id)->where('is_active', true)->orderBy('name')->get(['id', 'name', 'body']),
            'counts' => ['reply' => SmsReply::needsAnswer()->where('phone_key', $phoneKey)->count()],
        ]);
    }

    /**
     * A text typed in the chat, sent right away from the customer's CRA's phone. Not counted in the daily limit; any hour,
     * never to a number on the do-not-text list. Their open replies count as answered.
     */
    public function text(Request $request, string $phoneKey, SmsSender $sender): RedirectResponse
    {
        $latest = $this->latestFor($request->user(), $phoneKey);
        $data = $request->validate(['message' => ['required', 'string', 'max:480']], [], ['message' => 'text']);
        $cra = $latest->cra;
        $problem = match (true) {
            ! SmsSettings::enabled() => 'SMS Reminders is turned off in Settings → SMS Reminders, so nothing is sent.',
            ! $cra => 'This customer has no CRA, so there\'s no phone to text from.',
            DoNotText::has($phoneKey) => 'This customer asked not to be texted.',
            default => null,
        };

        if ($problem) {
            return back()->withErrors(['message' => $problem])->withInput();
        }

        $result = $sender->send($cra, $latest->phone_number, trim($data['message']));

        if ($result !== SmsSender::SENT) {
            return back()->withErrors(['message' => SmsSender::explain($result)])->withInput();
        }

        SmsMessage::create([
            'restock_reminder_id' => $latest->id,
            'phone_user_id' => $cra->id,
            'sent_by' => $request->user()->id,
            'phone_number' => $latest->phone_number,
            'body' => trim($data['message']),
            'sent_at' => now(),
        ]);
        // A YES stays open: texting them doesn't take them off Ready to order, only an order or Mark answered does.
        $this->answerReplies($phoneKey, $request->user(), keepYes: true);

        // Typing to the customer takes the chat over from the AI follow-up agent.
        if (SmsAiSettings::worksFor($cra)) {
            SmsAiTakeover::firstOrCreate(['phone_key' => $phoneKey], ['user_id' => $request->user()->id]);
        }

        // Back to the first page: the customer just texted is now at the top of the list.
        $previous = url()->previous();
        parse_str((string) parse_url($previous, PHP_URL_QUERY), $query);
        unset($query['page']);

        return redirect(strtok($previous, '?').($query ? '?'.http_build_query($query) : ''));
    }

    /**
     * The customer reordered: texts and follow-ups still waiting are cancelled, they leave No response, their replies are answered.
     */
    public function reordered(Request $request, string $phoneKey): RedirectResponse
    {
        $latest = $this->latestFor($request->user(), $phoneKey);
        PancakeOrderCreator::markReordered($phoneKey, $request->user());

        return back()->with('status', ($latest->customer_name ?: 'The customer').' is marked reordered. Their waiting texts are cancelled.');
    }

    /**
     * Undo Mark reordered (a wrong click, or the order was cancelled).
     */
    public function undoReordered(Request $request, string $phoneKey, RestockReminders $reminders): RedirectResponse
    {
        $latest = $this->latestFor($request->user(), $phoneKey);
        if (! $latest->reordered_at) {
            return back()->withErrors(['reordered' => 'This customer isn\'t marked reordered.']);
        }
        $restored = $reminders->undoReordered($latest, $request->user());

        return back()->with('status', ($latest->customer_name ?: 'The customer').' is no longer marked reordered.'
            .($restored ? ' '.$restored.' cancelled '.Str::plural('text', $restored).' back on the list.' : ''));
    }

    /**
     * Text a customer who replied STOP (or asked not to be texted) again.
     */
    public function allow(Request $request, string $phoneKey, RestockReminders $reminders): RedirectResponse
    {
        $latest = $this->latestFor($request->user(), $phoneKey);
        $restored = $reminders->allowAgain($phoneKey, $request->user());

        return back()->with('status', ($latest->customer_name ?: 'The customer').' can be texted again.'
            .($restored ? ' '.$restored.' cancelled '.Str::plural('text', $restored).' back on the list.' : ''));
    }

    /**
     * Why a text didn't bring a reorder, typed by the CRA (e.g. "may stocks pa"); empty clears it, so the customer's
     * reply shows again.
     */
    public function reason(Request $request, RestockReminder $restockReminder): RedirectResponse
    {
        abort_unless($this->mayOpen($request->user(), $restockReminder), 403);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:200']]);

        $restockReminder->update(['no_reorder_reason' => filled($data['reason'] ?? null) ? trim($data['reason']) : null]);

        return back()->with('status', 'No-reorder reason saved.');
    }

    /**
     * Mark ready to order: the CRA reads the customer's latest reply as a YES the app didn't catch ("yes po tama po,
     * pasensya na…", an iPhone "Loved" reaction). The reply becomes an open YES, so the customer shows in Ready to
     * order unless they already have a Pancake order since that day.
     */
    public function ready(Request $request, string $phoneKey, SmsReplyFollowUps $followUps): RedirectResponse
    {
        $latest = $this->latestFor($request->user(), $phoneKey);
        $reply = SmsReply::where('phone_key', $phoneKey)->whereNotNull('restock_reminder_id')->latest('received_at')->latest('id')->first();
        if (! $reply) {
            return back()->withErrors(['ready' => 'This customer hasn\'t replied yet, so there is nothing to mark.']);
        }

        $reply->update(['kind' => SmsReply::YES, 'follow_up_on' => null, 'handled_at' => null, 'handled_by' => null]);
        // On Ready to order the CRA calls them: their waiting automatic follow-ups are cancelled.
        $followUps->apply($reply);
        $reply->update(['action' => 'Marked ready to order by '.$request->user()->displayName().' · automatic follow-ups stopped']);

        $name = $latest->customer_name ?: 'The customer';
        $replyDay = $reply->received_at->timezone(config('segmentation.timezone'))->toDateString();
        if (PancakeOrder::counted()->where('phone_key', $phoneKey)->where('ordered_on', '>=', $replyDay)->exists()) {
            return back()->with('status', $name.' is marked ready to order, but already has a Pancake order since their reply, so they won\'t show in Ready to order.');
        }

        return redirect()->route('sms-reminders.ready.index', array_filter(['cra' => $request->input('cra'), 'phone' => $phoneKey]))
            ->with('status', $name.' is marked ready to order.');
    }

    /**
     * Mark the customer's open replies answered without texting (e.g. after a call).
     */
    public function answered(Request $request, string $phoneKey): RedirectResponse
    {
        $this->latestFor($request->user(), $phoneKey);
        $this->answerReplies($phoneKey, $request->user());

        return back()->with('status', 'Replies marked answered.');
    }

    /**
     * Remind CRA (supervisors): the CRA's bell rings again with "<supervisor> is waiting on <customer>".
     */
    public function remind(Request $request, string $phoneKey, HandOverClock $clock): RedirectResponse
    {
        $latest = $this->latestFor($request->user(), $phoneKey);

        return back()->with('status', $clock->remind($phoneKey, $request->user())
            ? 'Reminded '.($latest->cra?->displayName() ?? 'the CRA').' about '.($latest->customer_name ?: 'the customer').'.'
            : 'Nothing to remind: the customer was already answered.');
    }

    /**
     * The Call button: dials the customer on the signed-in user's phone, with their lead so the recording comes back to it.
     */
    public function call(Request $request, string $phoneKey, PhoneDialer $dialer): JsonResponse
    {
        $latest = $this->latestFor($request->user(), $phoneKey);
        $lead = $latest->cra ? CallRecording::matchLead($phoneKey, $latest->cra) : null;

        return $dialer->dial($request->user(), $latest->phone_number, $lead?->id, $latest->customer_name ?: 'the customer');
    }

    private function answerReplies(string $phoneKey, User $by, bool $keepYes = false): void
    {
        SmsReply::where('phone_key', $phoneKey)->whereNull('handled_at')->where('kind', '!=', SmsReply::STOP)
            ->when($keepYes, fn (Builder $query) => $query->where('kind', '!=', SmsReply::YES))
            ->update(['handled_at' => now(), 'handled_by' => $by->id]);
    }

    /**
     * The customer's latest text, when $user may act on them (their own customer, or sms_reminders.view_all).
     */
    private function latestFor(User $user, string $phoneKey): RestockReminder
    {
        $latest = RestockReminder::with('cra')->where('phone_key', $phoneKey)->orderByDesc('remind_on')->orderByDesc('id')->firstOrFail();
        abort_unless($this->mayOpen($user, $latest), 403);

        return $latest;
    }

    private function mayOpen(User $user, RestockReminder $latest): bool
    {
        return $latest->user_id === $user->id || $user->can('sms_reminders.view_all');
    }
}
