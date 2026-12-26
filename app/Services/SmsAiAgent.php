<?php

namespace App\Services;

use App\Models\CallRecording;
use App\Models\DoNotText;
use App\Models\OrderDraft;
use App\Models\PancakeOrder;
use App\Models\Product;
use App\Models\RestockReminder;
use App\Models\SmsAiCall;
use App\Models\SmsAiFlow;
use App\Models\SmsAiTakeover;
use App\Models\SmsDeclineReason;
use App\Models\SmsMessage;
use App\Models\SmsReply;
use App\Models\SmsSurvey;
use App\Models\User;
use App\Support\SmsAiFlowSettings;
use App\Support\SmsAiSettings;
use App\Support\SmsSettings;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The AI follow-up agent's answers: a customer's reply to a CRA's follow-up (SmsReplyUploadController, right after the
 * reply is saved, or at the start of her shift for one that came in before it) is read by Claude (SmsAiBrain), which
 * only says what the reply means. SmsAiOrderFlow decides what happens: promos, the order confirmation, the draft for
 * Ready to order, asking why not, or the CRA. Every text it sends is the system's, signed with her name in texts. It
 * answers no product questions, prices or complaints: those go to the CRA. Customers she took over, replies outside its
 * hours (sms_ai.hours, answered when they start) and every reply once the month's spend limit is reached go by
 * SmsReplyReader's rules instead. A STOP is opted out at once and asked why once (askWhyOnStop); a YES with no order by
 * the next day gets one nudge (nudgeQuietYeses).
 */
class SmsAiAgent
{
    /** Why a customer who went quiet mid-order is handed to the CRA (handOverQuietOrders). */
    /** Texts of one customer this close together are answered once, with the last. */
    private const TOGETHER_MINUTES = 2;

    public const WENT_QUIET = 'Said yes to the AI, then went quiet';

    /** What a reply can mean that closes an earlier YES of theirs. */
    private const CLOSES_YES = [SmsReply::HAS_STOCK, SmsReply::LATER, SmsReply::ORDERED, SmsReply::NOT_INTERESTED, SmsReply::STOP, SmsReply::WRONG_NUMBER];

    /** Category => [label, AUTO switch (null: always)]. */
    public const CATEGORIES = [
        'ready_to_order' => ['Wants to order', 'ready_to_order'],
        'picked' => ['Picked an order', 'ready_to_order'],
        'no_promo' => ['No to the promos', 'ready_to_order'],
        'confirmed' => ['Confirmed the order', 'ready_to_order'],
        'change' => ['Changed the order', 'ready_to_order'],
        'reason' => ['Gave a reason', 'later'],
        'not_interested' => ['Not ordering', 'later'],
        'later' => ['Later', 'later'],
        'has_stock' => ['Still has stock', 'later'],
        'already_ordered' => ['Says they ordered', 'later'],
        'opt_out' => ['Opted out', 'opt_out'],
        'wrong_number' => ['Wrong number', 'opt_out'],
        'unclear' => ['Unclear', 'unclear'],
        'wants_call' => ['To Call', null],
        'complaint' => ['Complaint', null],
        'feedback' => ['Feedback', null],
        'acknowledged' => ['Acknowledged', null],
        'needs_cra' => ['Needs CRA', null],
    ];

    public function __construct(private SmsAiBrain $brain, private SmsSender $sender, private SmsReplyFollowUps $followUps, private SmsAiOrderFlow $flow, private SmsSurveys $surveys) {}

    /**
     * Whether the AI answers this reply now: the CRA's agent is on, it's within its hours, the reply came in after her agent was
     * switched on, no CRA has touched the customer's chat (touchedByCra), the customer wasn't taken over and the month's
     * spend limit isn't reached. STOP keeps its own instant confirmation.
     */
    public function handles(SmsReply $reply): bool
    {
        $cra = $reply->cra;

        return $reply->kind !== SmsReply::STOP && $reply->restock_reminder_id !== null
            && SmsAiSettings::worksFor($cra) && SmsAiSettings::answersNow($cra)
            && $cra->sms_ai_on_at !== null && $reply->received_at !== null && $reply->received_at->greaterThanOrEqualTo($cra->sms_ai_on_at)
            && ! $this->touchedByCra($reply)
            && (! SmsAiTakeover::has($reply->phone_key) || self::handedOver($reply->phone_key) !== null) && SmsAiSettings::underLimit();
    }

    /**
     * The flow of a customer the AI handed to the CRA who still waits for her: nobody pressed Take over and she hasn't
     * talked to them on the phone since. The AI keeps reading their replies (SmsAiOrderFlow::waitingForCra), so "may
     * stock pa" or "wag muna" reschedules them. One who confirmed an order isn't: that call is hers.
     */
    private static function handedOver(string $phoneKey): ?SmsAiFlow
    {
        if (! SmsAiTakeover::where('phone_key', $phoneKey)->whereNull('user_id')->exists()) {
            return null;
        }

        $flow = SmsAiFlow::where('phone_key', $phoneKey)->latest('id')->first();

        return $flow?->stage === SmsAiFlow::HANDED_OVER
            && ! CallRecording::where('phone_key', $phoneKey)->where('called_at', '>', $flow->updated_at)
                ->where('duration_seconds', '>=', RestockReminders::TALK_SECONDS)->exists() ? $flow : null;
    }

    /**
     * Whether a CRA has touched this customer's chat: typed them a text, or marked one of their replies handled. The chat
     * is then hers and the AI never answers in it.
     */
    public function touchedByCra(SmsReply $reply): bool
    {
        return self::chatTouchedByCra($reply->phone_key);
    }

    /** touchedByCra() for a customer's number (the chat header shows who answers). */
    public static function chatTouchedByCra(string $phoneKey): bool
    {
        return SmsMessage::whereIn('restock_reminder_id', RestockReminder::where('phone_key', $phoneKey)->select('id'))->whereNotNull('sent_by')->exists()
            || SmsReply::where('phone_key', $phoneKey)->whereNotNull('handled_by')->exists();
    }

    /**
     * The 10:05 PM check: customers who said yes to the AI but haven't answered its order step (promos, same as last order?,
     * the confirmation) since before today, nor its follow-ups (followUpQuietOrders; or quiet over two days when those
     * couldn't go out), go where the AI conversation flow says: Ready to order for the CRA's call (a hand-over, the
     * default), the CRA's Needs an answer, or a follow-up in N days. A yes gets no automatic follow-ups, so they'd
     * otherwise be on no list. Those who ordered since or opted out are closed instead; those only sent a list text with
     * promos, who never replied, are left alone.
     *
     * @return int customers handed over
     */
    public function handOverQuietOrders(): int
    {
        $tz = config('segmentation.timezone');
        $before = CarbonImmutable::now($tz)->startOfDay()->utc();
        $handed = 0;

        $end = SmsAiFlowSettings::quiet();

        SmsAiFlow::answered()->whereIn('stage', SmsAiFlow::ORDERING)->where('updated_at', '<', $before)
            ->where(function ($query) use ($before) {
                // Every follow-up of their path sent (the last at least 2 hours ago), or quiet over two days.
                foreach (array_keys(SmsAiFlowSettings::QUIET_PATHS) as $stage) {
                    $count = count(SmsAiFlowSettings::quietTexts($stage));
                    $query->orWhere(fn ($q) => $q->where('stage', $stage)->where('follow_ups', '>=', $count)
                        ->where(fn ($last) => $last->whereNull('followed_up_at')->orWhere('followed_up_at', '<=', now()->subHours(2))));
                }
                $query->orWhere('updated_at', '<', $before->subDays(2));
            })
            ->orderBy('id')->get()
            ->each(function (SmsAiFlow $flow) use ($tz, $end, &$handed) {
                $since = CarbonImmutable::parse($flow->created_at)->timezone($tz)->toDateString();
                if (DoNotText::has($flow->phone_key) || PancakeOrder::counted()->where('phone_key', $flow->phone_key)->where('ordered_on', '>=', $since)->exists()) {
                    $flow->update(['stage' => SmsAiFlow::DONE]);

                    return;
                }

                $reply = SmsReply::where('phone_key', $flow->phone_key)->whereNotNull('restock_reminder_id')
                    ->where('received_at', '<=', $flow->updated_at)->latest('received_at')->latest('id')->first();
                $note = trim((string) $end['end_note']) ?: self::WENT_QUIET;

                // Follow up again in N days: the AI is done; their next automatic follow-up moves to that day.
                if ($end['end'] === 'follow_up') {
                    $flow->update(['stage' => SmsAiFlow::DONE, 'note' => $note]);
                    if ($reply) {
                        $reply->update(['kind' => SmsReply::LATER, 'handled_at' => now(), 'handled_by' => null,
                            'follow_up_on' => SmsSettings::now()->addDays(max(1, (int) $end['end_days']))->toDateString()]);
                        $this->followUps->apply($reply);
                    }
                    $handed++;

                    return;
                }

                // Ready to order (a YES for the CRA's call) or the CRA's Needs an answer.
                $flow->update(['stage' => SmsAiFlow::HANDED_OVER, 'note' => $note]);
                $reply?->update(['kind' => $end['end'] === 'cra' ? SmsReply::OTHER : SmsReply::YES, 'handled_at' => null, 'handled_by' => null,
                    'action' => trim(($reply->action ? $reply->action.' · ' : '').'Handed to the CRA: '.$note)]);
                SmsAiTakeover::firstOrCreate(['phone_key' => $flow->phone_key], ['user_id' => null]);
                $handed++;
            });

        return $handed;
    }

    /**
     * Read and answer a customer's reply. False when the AI couldn't (no key, Claude unreachable…): the reply then goes
     * by the rules (SmsReplyFollowUps) and waits for the CRA as before.
     */
    public function answer(SmsReply $reply): bool
    {
        // One customer's replies one at a time: two texts sent together ("Sorry po", "Hindi na ako mag order") arrive in
        // two uploads at once. Not answered within the wait: left unread for the every-minute run.
        try {
            return Cache::lock('sms_ai.answer.'.$reply->phone_key, 60)->block(20, fn () => $this->answerOne($reply));
        } catch (LockTimeoutException) {
            return true;
        }
    }

    private function answerOne(SmsReply $reply): bool
    {
        // Each reply is read once, however often it's handed in: claimed in one query, so the upload's own run and the
        // every-minute run (answerWaitingReplies) can't both answer it and send the same text twice.
        if (SmsReply::whereKey($reply->id)->whereNull('ai_read_at')->update(['ai_read_at' => now()]) === 0) {
            return true;
        }

        // Another text of theirs came right after this one: it's answered (Claude reads both in the chat), so this one
        // gets no answer of its own and the customer one text, not two.
        $next = SmsReply::where('phone_key', $reply->phone_key)->whereKeyNot($reply->id)->where('id', '>', $reply->id)
            ->where('received_at', '<=', $reply->received_at->copy()->addMinutes(self::TOGETHER_MINUTES))->exists();
        if ($next) {
            $reply->update(['ai_summary' => 'Read together with their next text', 'handled_at' => now()]);

            return true;
        }

        $reply->loadMissing(['reminder', 'cra']);
        $text = $reply->reminder;
        $cra = $reply->cra;
        // Answers to a feedback survey (Sundays) are read by the survey; a reply with no answer in it goes on as usual.
        $survey = SmsSurvey::askingFor($reply->phone_key);
        if ($survey && $this->surveys->answer($reply, $survey)) {
            return true;
        }

        $flowRow = self::handedOver($reply->phone_key) ?? SmsAiFlow::openFor($reply->phone_key);
        $state = $flowRow?->state() ?? SmsAiOrderFlow::blank();
        $ctx = $this->facts($reply, $text, $cra);

        try {
            $decision = self::quickDecision($state, (string) $reply->body)
                ?? $this->decide($cra, $this->context($ctx, $state, $this->conversation($reply)), $reply->id);
        } catch (Throwable $e) {
            report($e);
            SmsAiCall::create(['user_id' => $cra?->id, 'sms_reply_id' => $reply->id, 'model' => (string) config('sms_ai.model'), 'error' => mb_substr($e->getMessage(), 0, 250)]);
            // Marked read so a waiting reply isn't retried every minute; the rules take it and it waits for the CRA.
            $reply->update(['ai_read_at' => now(), 'ai_summary' => 'The AI couldn\'t read it: left to the rules']);
            $this->followUps->apply($reply);

            return false;
        }

        // A kind of reply switched off in Settings: nothing is sent, it waits for the CRA.
        if (! $this->allowedOnItsOwn($decision['category'])) {
            $reply->update(['kind' => SmsReply::OTHER, 'ai_category' => $decision['category'], 'ai_summary' => $decision['summary'], 'ai_read_at' => now()]);

            return true;
        }

        $this->apply($reply, $text, $cra, $flowRow, $decision, $this->flow->step($state, $decision, $ctx));

        return true;
    }

    /**
     * Simulation (super admin): what the AI would do with the last customer text of a made-up chat. Nothing is sent or
     * saved but the call's cost; the flow's state lives in the session.
     *
     * @param  array{cra: User, first_name: string, product: Product, customer_name: string, lines: list<array{from: string, body: string, at: string}>, state: ?array<string, mixed>}  $simulation
     * @return array{decision: array<string, mixed>, label: string, step: array<string, mixed>, allowed: bool}
     */
    public function simulate(array $simulation): array
    {
        $product = $simulation['product'];
        $lastLine = end($simulation['lines']);
        $ctx = $this->baseFacts($simulation['cra'], $simulation['first_name'], $product->id, $product->name, (string) ($lastLine['body'] ?? ''),
            fn () => ['bill_full_name' => $simulation['customer_name'], 'address' => '(their address from the last Pancake order)', 'location' => '',
                'items' => [['product_id' => null, 'variation_id' => 'sample', 'name' => $product->name, 'quantity' => 1, 'price' => (int) round((float) $product->srp)]]]);
        $state = $simulation['state'] ?? SmsAiOrderFlow::blank();
        $decision = $this->decide($simulation['cra'], $this->context($ctx, $state, $simulation['lines']), null, simulated: true);
        $allowed = $this->allowedOnItsOwn($decision['category']);

        return [
            'decision' => $decision,
            'label' => self::CATEGORIES[$decision['category']][0],
            'allowed' => $allowed,
            'step' => $allowed ? $this->flow->step($state, $decision, $ctx) : ['state' => $state, 'texts' => [], 'effects' => ['event' => 'Switched off in Settings: waits for the CRA']],
        ];
    }

    /**
     * Save what the step decided and send its texts from the CRA's phone.
     *
     * @param  array<string, mixed>  $decision
     * @param  array{state: array<string, mixed>, texts: list<string>, effects: array<string, mixed>}  $step
     */
    private function apply(SmsReply $reply, RestockReminder $text, ?User $cra, ?SmsAiFlow $flowRow, array $decision, array $step): void
    {
        $effects = $step['effects'];
        $state = $step['state'];

        $reply->update([
            'kind' => $effects['kind'],
            'follow_up_on' => $effects['follow_up_on'] ?? $reply->follow_up_on?->toDateString(),
            'ai_category' => $decision['category'],
            'ai_summary' => trim($decision['summary'].($effects['event'] ? ' · '.$effects['event'] : ''), ' ·'),
            'ai_read_at' => now(),
            'handled_at' => $effects['handled'] ? now() : null,
        ]);

        // Still has stock after STOP: off the opt-out list, and follow-up 1 on its day (then day 7 and 14 as usual).
        // Follow-ups off: back on the lists (their next list text), with no follow-up of its own.
        if (($effects['opt_in'] ?? false) && $effects['follow_up_on']) {
            DoNotText::where('phone_key', $reply->phone_key)->delete();
        }
        if (($effects['opt_in'] ?? false) && $effects['follow_up_on'] && RestockReminder::followUpsOn()) {
            RestockReminder::create([
                ...$text->only(['phone_key', 'phone_number', 'customer_name', 'product_id', 'products', 'covers', 'customer_type', 'run_out_on', 'user_id']),
                'remind_on' => $effects['follow_up_on'], 'kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1,
                'note' => 'Stopped, still has stock', 'status' => RestockReminder::PENDING,
            ]);
        }

        if ($effects['reason']) {
            $saved = $effects['reason']['id'] ? SmsDeclineReason::find($effects['reason']['id']) : null;
            $fields = ['category' => $effects['reason']['category'], 'reason' => mb_substr($effects['reason']['text'], 0, 1000), 'sms_reply_id' => $reply->id];
            if ($saved) {
                $saved->update($fields);
            } else {
                $saved = SmsDeclineReason::create([...$fields, 'phone_key' => $reply->phone_key, 'user_id' => $text->user_id, 'product_id' => $text->product_id]);
            }
            $state['reason_id'] = $saved->id;
        }

        $this->followUps->apply($reply);

        // Not now after all: an earlier YES still open is answered by this, off Ready to order.
        if ($effects['handled'] && in_array($effects['kind'], self::CLOSES_YES, true)) {
            SmsReply::where('phone_key', $reply->phone_key)->wantsToReorder()->whereKeyNot($reply->id)->update(['handled_at' => now()]);
        }

        if ($effects['opt_out'] && ! DoNotText::has($reply->phone_key)) {
            DoNotText::create(['phone_key' => $reply->phone_key, 'reason' => $effects['opt_out'] === 'opt_out' ? 'Replied asking to stop (AI)' : 'Replied: wrong number (AI)']);
            RestockReminder::where('phone_key', $reply->phone_key)->changeable()->update(['status' => RestockReminder::SKIPPED, 'error' => 'Opted out']);
        }

        // Their new answer settled what they were handed over for: the AI answers them again.
        if ($flowRow?->stage === SmsAiFlow::HANDED_OVER && $state['stage'] !== SmsAiFlow::HANDED_OVER) {
            SmsAiTakeover::where('phone_key', $reply->phone_key)->whereNull('user_id')->delete();
        }

        $draft = null;
        if ($effects['confirmed']) {
            $draft = OrderDraft::create(['phone_key' => $reply->phone_key, 'user_id' => $text->user_id, 'is_ai' => true,
                'data' => $this->flow->draftData($state, SmsSettings::now())]);
        }

        if ($state['stage'] !== null) {
            $flowRow ??= new SmsAiFlow(['phone_key' => $reply->phone_key, 'user_id' => $text->user_id, 'restock_reminder_id' => $text->id, 'product_id' => $text->product_id]);
            $flowRow->fill(['stage' => $state['stage'], 'offered' => $state['offered'], 'items' => $state['items'], 'form' => $state['form'], 'changes' => $state['changes'],
                'sms_decline_reason_id' => $state['reason_id'], 'note' => $state['note'], 'order_draft_id' => $draft?->id ?? $flowRow->order_draft_id,
                'follow_ups' => 0, 'followed_up_at' => null])->save();
        }

        if ($effects['survey'] ?? false) {
            SmsSurveys::queue($reply);
        }
        if ($effects['opt_out']) {
            SmsSurveys::cancelFor($reply->phone_key);
        }

        // Confirmed or handed over: the CRA owns the chat from here (Hand back to AI undoes it).
        if ($effects['takeover']) {
            SmsAiTakeover::firstOrCreate(['phone_key' => $reply->phone_key], ['user_id' => null]);
        }

        if (! $cra) {
            return;
        }

        foreach ($step['texts'] as $body) {
            if ($this->sender->send($cra, $reply->phone_number, $body) === SmsSender::SENT) {
                SmsMessage::create(['restock_reminder_id' => $text->id, 'phone_user_id' => $cra->id, 'sent_by' => null,
                    'phone_number' => $reply->phone_number, 'body' => $body, 'sent_at' => now(), 'is_ai' => true]);
            }
        }
    }

    /**
     * Whether a STOP is asked why (askWhyOnStop) instead of the plain confirmation: the CRA's agent is on and it's within
     * its hours. The question is a fixed text, so the spend limit doesn't matter.
     */
    public function asksWhyOnStop(SmsReply $reply): bool
    {
        return $reply->kind === SmsReply::STOP && $reply->restock_reminder_id !== null
            && SmsAiSettings::worksFor($reply->cra) && SmsAiSettings::answersNow($reply->cra);
    }

    /**
     * STOP: opted out at once (follow-ups cancelled), with one text asking why; their answer is read like any reply
     * (SmsAiOrderFlow::stopAnswered).
     */
    public function askWhyOnStop(SmsReply $reply): void
    {
        $reply->loadMissing(['reminder', 'cra']);
        $text = $reply->reminder;
        $cra = $reply->cra;
        $step = SmsAiOrderFlow::stopAsked([], $text->firstName() ?: '', $cra?->smsName() ?? '', (string) $reply->body);

        $this->apply($reply, $text, $cra, null, ['category' => 'opt_out', 'summary' => 'Asked to stop the texts'], $step);
    }

    /**
     * A list text or follow-up with promos went out: the customer's pick ("1") continues from there, as after the AI's
     * own promo message.
     *
     * @param  list<array{number: int, promo_id: int, name: string, price: int, quantity: int}>  $offered
     */
    public function offered(RestockReminder $text, array $offered): void
    {
        SmsAiFlow::create(['phone_key' => $text->phone_key, 'user_id' => $text->user_id, 'restock_reminder_id' => $text->id,
            'product_id' => $text->product_id, 'stage' => SmsAiFlow::OFFERED, 'offered' => $offered]);
    }

    /**
     * Customers of these CRAs quiet mid-order (promos, "same as last?", the order confirmation): follow-up 1 a set time
     * after the AI's last text, each next one on a later day from a set hour, by where they stopped (the AI conversation
     * flow's follow-ups, up to 3 a path), never the order confirmation again. Not those who never replied (only sent a list
     * text with promos), replied since, ordered, opted out, or whose chat the CRA took. Up to $most a run.
     *
     * @param  list<int>  $craIds
     * @return int follow-ups sent
     */
    public function followUpQuietOrders(array $craIds, int $most): int
    {
        if ($craIds === []) {
            return 0;
        }

        $now = SmsSettings::now();
        $tz = config('segmentation.timezone');
        $quiet = SmsAiFlowSettings::quiet();
        $flows = SmsAiFlow::answered()->with(['cra', 'reminder'])->whereIn('user_id', $craIds)->whereIn('stage', SmsAiFlow::ORDERING)
            ->where('follow_ups', '<', SmsAiFlowSettings::MAX_FOLLOW_UPS)
            ->where('updated_at', '<=', now()->subMinutes(max(1, (int) $quiet['first_after_minutes'])))
            ->where('updated_at', '>=', now()->subDays(SmsAiFlow::EXPIRES_DAYS))
            ->orderBy('updated_at')->limit($most * 10)->get();
        $sent = 0;

        foreach ($flows as $flow) {
            if ($sent >= $most) {
                break;
            }

            // Follow-up 2 on waits for a later day, from its hour.
            if ($flow->follow_ups > 0 && ($flow->followed_up_at->timezone($tz)->toDateString() >= $now->toDateString()
                || $now->format('H:i') < (string) $quiet['later_at'])) {
                continue;
            }

            $since = CarbonImmutable::parse($flow->updated_at);
            // Not $quiet: that holds the follow-up settings the next flow still reads (reusing the name stopped every run on 2026-12-11).
            $stillQuiet = $flow->cra && $flow->reminder
                && ! DoNotText::has($flow->phone_key) && ! SmsAiTakeover::has($flow->phone_key) && ! self::chatTouchedByCra($flow->phone_key)
                && ! SmsReply::where('phone_key', $flow->phone_key)->where('received_at', '>', $since)->exists()
                && ! PancakeOrder::counted()->where('phone_key', $flow->phone_key)
                    ->where('ordered_on', '>=', CarbonImmutable::parse($flow->created_at)->timezone($tz)->toDateString())->exists();
            $body = SmsAiFlowSettings::quietTexts($flow->stage)[$flow->follow_ups] ?? null;
            if (! $stillQuiet || ! is_string($body)) {
                continue;
            }

            $body = trim(strtr($body, ['{first_name}' => $flow->reminder->firstName() ?: 'po', '{cra_name}' => $flow->cra->smsName()]));
            if ($this->sender->send($flow->cra, $flow->reminder->phone_number, $body) === SmsSender::SENT) {
                SmsMessage::create(['restock_reminder_id' => $flow->restock_reminder_id, 'phone_user_id' => $flow->cra->id, 'sent_by' => null,
                    'phone_number' => $flow->reminder->phone_number, 'body' => $body, 'sent_at' => now(), 'is_ai' => true]);
                // Not touching updated_at: it stays the time of their last answer.
                SmsAiFlow::whereKey($flow->id)->toBase()->update(['follow_ups' => $flow->follow_ups + 1, 'followed_up_at' => now()]);
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Customers of these CRAs who said YES before today (the last 3 days), still have no order and haven't been nudged:
     * one text asking if the order is still on, up to $most a run. Not those who confirmed an order by text, are in the
     * middle of one with the AI, were texted by their CRA since, opted out, or wrote anything but another yes since
     * ("wag na po, may 3 bottle pa ako"): that waits for an answer, not a nudge.
     *
     * @param  list<int>  $craIds
     * @return int nudges sent
     */
    public function nudgeQuietYeses(array $craIds, int $most): int
    {
        if ($craIds === []) {
            return 0;
        }

        $tz = config('segmentation.timezone');
        $todayStart = SmsSettings::now()->startOfDay()->utc();
        $yeses = SmsReply::with(['reminder', 'cra'])->wantsToReorder()->whereIn('user_id', $craIds)->whereNull('nudged_at')
            ->where('received_at', '<', $todayStart)->where('received_at', '>=', $todayStart->subDays(3))
            ->orderBy('received_at')->limit($most * 10)->get()->unique('phone_key');
        $sent = 0;

        foreach ($yeses as $yes) {
            if ($sent >= $most) {
                break;
            }

            $since = CarbonImmutable::parse($yes->received_at);
            $quiet = ! DoNotText::has($yes->phone_key) && $yes->ai_category !== 'complaint'
                && SmsReply::where('phone_key', $yes->phone_key)->latest('received_at')->latest('id')->value('kind') === SmsReply::YES
                && ! SmsReply::where('phone_key', $yes->phone_key)->whereNotNull('nudged_at')->where('received_at', '>=', $since->subDays(3))->exists()
                && ! PancakeOrder::counted()->where('phone_key', $yes->phone_key)->where('ordered_on', '>=', $since->timezone($tz)->toDateString())->exists()
                && ! SmsAiFlow::where('phone_key', $yes->phone_key)->whereIn('stage', [...SmsAiFlow::OPEN, SmsAiFlow::CONFIRMED])->where('updated_at', '>=', $since)->exists()
                && ! SmsMessage::whereIn('restock_reminder_id', RestockReminder::where('phone_key', $yes->phone_key)->select('id'))
                    ->whereNotNull('sent_by')->where('sent_at', '>=', $since)->exists();

            // Looked at once either way, so a customer isn't checked every minute.
            SmsReply::where('phone_key', $yes->phone_key)->wantsToReorder()->whereNull('nudged_at')->update(['nudged_at' => now()]);

            if (! $quiet || ! $yes->cra || ! $yes->reminder) {
                continue;
            }

            $body = trim(strtr(SmsAiFlowSettings::text('yes_nudge'), ['{first_name}' => $yes->reminder->firstName() ?: 'po', '{cra_name}' => $yes->cra->smsName()]));
            if ($this->sender->send($yes->cra, $yes->phone_number, $body) === SmsSender::SENT) {
                SmsMessage::create(['restock_reminder_id' => $yes->restock_reminder_id, 'phone_user_id' => $yes->cra->id, 'sent_by' => null,
                    'phone_number' => $yes->phone_number, 'body' => $body, 'sent_at' => now(), 'is_ai' => true]);
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * A reply read without Claude: 1, 2 or 3 to the STOP question. Null: Claude reads it.
     *
     * @param  array<string, mixed>  $state
     * @return array{category: string, summary: string, promo_number: ?int, same_as_last: bool, items: list<array{product: string, quantity: int}>, new_address: ?string, follow_up_on: ?string, pieces_left: ?int, reason_category: ?string, will_text_us: bool}|null
     */
    public static function quickDecision(array $state, string $body): ?array
    {
        $answer = mb_strtolower(trim($body, " \t\n\r.!"));
        $category = match ($state['stage']) {
            SmsAiFlow::STOP_ASKED => ['1' => 'has_stock', '2' => 'not_interested', '3' => 'reason'][$answer] ?? null,
            default => null,
        };

        return $category === null ? null : ['category' => $category, 'summary' => 'Replied "'.trim($body).'"', 'promo_number' => null, 'same_as_last' => false,
            'items' => [], 'new_address' => null, 'follow_up_on' => null, 'pieces_left' => null, 'reason_category' => $category === 'not_interested' ? 'not_needed' : null,
            'will_text_us' => false];
    }

    /**
     * @return array{category: string, summary: string, promo_number: ?int, same_as_last: bool, items: list<array{product: string, quantity: int}>, new_address: ?string, follow_up_on: ?string, pieces_left: ?int, reason_category: ?string, will_text_us: bool}
     */
    private function decide(?User $cra, string $context, ?int $replyId, bool $simulated = false): array
    {
        $result = $this->brain->decide($this->instructions(), $context, $this->schema());
        [$in, $out] = config('sms_ai.prices')[$result['model']] ?? [0, 0];
        SmsAiCall::create([
            'user_id' => $cra?->id, 'sms_reply_id' => $replyId, 'model' => $result['model'], 'simulated' => $simulated,
            'input_tokens' => $result['input_tokens'], 'output_tokens' => $result['output_tokens'],
            'cost_usd' => ($result['input_tokens'] * $in + $result['output_tokens'] * $out) / 1_000_000,
        ]);

        $decision = $result['decision'];
        $category = isset(self::CATEGORIES[$decision['category'] ?? null]) ? $decision['category'] : 'needs_cra';
        $reason = $decision['reason_category'] ?? null;

        return [
            'category' => $category,
            'summary' => trim((string) ($decision['summary'] ?? '')),
            'promo_number' => isset($decision['promo_number']) && (int) $decision['promo_number'] > 0 ? (int) $decision['promo_number'] : null,
            'same_as_last' => (bool) ($decision['same_as_last'] ?? false),
            'items' => collect($decision['items'] ?? [])->filter(fn ($item) => is_array($item) && (int) ($item['quantity'] ?? 0) > 0)
                ->map(fn (array $item) => ['product' => (string) ($item['product'] ?? ''), 'quantity' => (int) $item['quantity']])->values()->all(),
            'new_address' => trim((string) ($decision['new_address'] ?? '')) ?: null,
            'follow_up_on' => rescue(fn () => ($decision['follow_up_on'] ?? null) ? CarbonImmutable::parse($decision['follow_up_on'])->toDateString() : null, null, false),
            'pieces_left' => (int) ($decision['pieces_left'] ?? 0) > 0 ? (int) $decision['pieces_left'] : null,
            'reason_category' => is_string($reason) && isset(SmsDeclineReason::CATEGORIES[$reason]) ? $reason : null,
            'will_text_us' => (bool) ($decision['will_text_us'] ?? false),
        ];
    }

    private function allowedOnItsOwn(string $category): bool
    {
        $switch = self::CATEGORIES[$category][1];

        // Settings' switches, then the AI conversation flow's finer ones (Customer replies).
        return ($switch === null || in_array($switch, SmsAiSettings::auto(), true)) && SmsAiFlowSettings::answers($category);
    }

    /**
     * What the flow needs about this customer: names, their product, the CRA's promos in effect for it, the catalog
     * (for a clear order of another product), and their last Pancake order, read only when needed.
     *
     * @return array<string, mixed>
     */
    private function facts(SmsReply $reply, RestockReminder $text, ?User $cra): array
    {
        $item = collect($text->coveredItems())->first();
        $productId = (int) ($item['product_id'] ?? $text->product_id) ?: null;
        $lastOrder = null;
        $loaded = false;

        return [...$this->baseFacts($cra, $text->firstName() ?: '', $productId, (string) ($item['name'] ?? $text->products), (string) $reply->body,
            function () use (&$lastOrder, &$loaded, $reply, $text) {
                if (! $loaded) {
                    $loaded = true;
                    $lastOrder = rescue(fn () => app(PancakeOrderCreator::class)->prefill($reply->phone_key, $text));
                }

                return $lastOrder;
            }),
            // An earlier yes still open: on Ready to order, no follow-ups, the CRA calls them.
            'opted_out' => DoNotText::has($reply->phone_key),
            // A complaint she hasn't answered: nothing they say next gets an automatic text.
            'complaint_open' => SmsReply::needsAnswer()->where('phone_key', $reply->phone_key)->whereKeyNot($reply->id)->where('ai_category', 'complaint')->exists(),
            'said_yes' => SmsReply::wantsToReorder()->where('phone_key', $reply->phone_key)->whereKeyNot($reply->id)->exists(),
        ];
    }

    /**
     * @param  Closure(): ?array<string, mixed>  $lastOrder
     * @return array<string, mixed>
     */
    private function baseFacts(?User $cra, string $firstName, ?int $productId, string $productName, string $body, Closure $lastOrder): array
    {
        $promos = $cra && $productId ? app(SmsPromos::class)->inEffect($cra, $productId)
            ->map(fn ($promo) => ['promo_id' => $promo->id, 'name' => $promo->name, 'price' => $promo->price, 'quantity' => $promo->quantity])->values()->all() : [];

        return [
            'first_name' => $firstName,
            'cra_name' => $cra?->smsName() ?? '',
            'cra_id' => $cra?->id,
            'product_id' => $productId,
            'product_name' => $productName,
            // How long one piece lasts: "may 3 bottle pa" is followed up when those run out.
            'days_each' => $productId ? Product::whereKey($productId)->value('consumption_days') : null,
            'promos' => $promos,
            'promo_body' => $cra ? SmsPromos::bodyFor($cra) : (string) config('sms_reminders.promo_body'),
            'catalog' => Product::crd()->whereNotNull('srp')->orderBy('name')->get(['id', 'name', 'srp'])
                ->map(fn (Product $product) => ['id' => $product->id, 'name' => $product->name, 'srp' => (int) round((float) $product->srp)])->all(),
            'last_order' => $lastOrder,
            // Pancake's variations of a product, by how many pieces each holds: an order of "2 bottles" is its 2-piece bundle.
            'bundles' => fn (int $productId) => rescue(fn () => app(PancakeBundles::class)->forProduct($productId), [], false),
            'body' => $body,
            'today' => SmsSettings::now()->startOfDay(),
        ];
    }

    /**
     * The conversation so far, oldest first.
     *
     * @return list<array{from: string, body: string, at: string}>
     */
    private function conversation(SmsReply $reply): array
    {
        $tz = config('segmentation.timezone');
        $texts = RestockReminder::where('phone_key', $reply->phone_key)->where('status', RestockReminder::SENT)->whereNotNull('sent_at')->get();

        return collect()
            ->concat($texts->map(fn (RestockReminder $sent) => ['from' => 'CRA', 'body' => (string) $sent->message, 'at' => $sent->sent_at]))
            ->concat(SmsMessage::whereIn('restock_reminder_id', RestockReminder::where('phone_key', $reply->phone_key)->select('id'))->get()
                ->map(fn (SmsMessage $message) => ['from' => $message->sent_by ? 'CRA (typed)' : 'CRA', 'body' => $message->body, 'at' => $message->sent_at]))
            ->concat(SmsReply::where('phone_key', $reply->phone_key)->get()
                ->map(fn (SmsReply $earlier) => ['from' => 'Customer', 'body' => $earlier->body, 'at' => $earlier->received_at]))
            ->filter(fn (array $line) => $line['at'] !== null)
            ->sortBy(fn (array $line) => $line['at']->getTimestamp())
            ->take(-1 * (int) config('sms_ai.history'))
            ->map(fn (array $line) => ['from' => $line['from'], 'body' => $line['body'], 'at' => $line['at']->timezone($tz)->format('M j, g:i A')])
            ->values()->all();
    }

    /**
     * What Claude reads: the customer, what we are waiting for from them, the products they may name and the texts.
     *
     * @param  array<string, mixed>  $ctx
     * @param  array<string, mixed>  $state
     * @param  list<array{from: string, body: string, at: string}>  $lines
     */
    private function context(array $ctx, array $state, array $lines): string
    {
        $waiting = match ($state['stage']) {
            SmsAiFlow::OFFERED => ($state['note'] === SmsAiFlow::ASKED_PICK ? 'They said yes; we asked which promo. ' : '')
                ."We sent these promos and wait for their pick (a number):\n".SmsAiOrderFlow::promoLines($state['offered']),
            SmsAiFlow::ASKED_SAME => 'We asked if they will order the same as their last order: '
                .(collect(SmsAiOrderFlow::lastOrderItems($state['form'] ?? null))->map(fn (array $item) => $item['quantity'].' '.$item['name'])->join(', ') ?: $ctx['product_name']),
            SmsAiFlow::CONFIRMING => "We sent this order confirmation and wait for their YES or a change:\n".SmsAiOrderFlow::itemLines($state['items'])
                ."\nAddress: ".trim(($state['form']['address'] ?? '').' '.($state['form']['location'] ?? '')),
            SmsAiFlow::REASON_ASKED => 'We asked why they will not order now.',
            SmsAiFlow::STOP_ASKED => 'They asked to stop the texts; we asked why: 1) still has stock (has_stock) 2) does not need it any more (not_interested) 3) other (reason).',
            SmsAiFlow::HANDED_OVER => 'We handed them to their CRA, who has not answered or called yet. Why: '.($state['note'] ?: '(not noted)')
                ."\nThey may be answering our text that someone will call. If they only want the call at another time today or soon, that is wants_call, not later.",
            SmsAiFlow::ASKED_UNCLEAR => 'We asked them once what they meant.',
            default => ($ctx['said_yes'] ?? false)
                ? 'They already said yes to reordering: they are on Ready to order, get no more restock follow-ups, and their CRA will call to confirm the order.'
                : 'We texted a restock follow-up. Nothing else is open.',
        };
        $conversation = collect($lines)->map(fn (array $line) => "[{$line['at']}] {$line['from']}: {$line['body']}")->join("\n");

        return implode("\n\n", [
            'Today: '.SmsSettings::now()->format('l, M j, Y g:i A').' (Manila).',
            'Customer first name: '.($ctx['first_name'] ?: '(unknown)'),
            "Their product: {$ctx['product_name']}",
            'Other products they may name: '.(collect($ctx['catalog'])->pluck('name')->join(', ') ?: '(none)'),
            "What we are waiting for: {$waiting}",
            "Conversation so far, oldest first (the last line is the reply to read):\n".$conversation,
        ]);
    }

    private function instructions(): string
    {
        return <<<'TXT'
        You read text messages (SMS) for a Filipino health-products retention team. A CRA texted a repeat customer about
        restocking their product; read the customer's LAST text and say what it means. You never write to the customer:
        the system sends its own texts. Customers write in Tagalog, Taglish or English.

        Pick exactly one category:
        - ready_to_order: they want to order or reorder ("yes", "order po ako", "pwede po 2 box ulit"), or ask if their
          product is still available ("available pa ba?", "meron pa ba kayo?", "may stock pa kayo?"; names are often
          misspelled), even if they asked us to stop before. Asking about a different product is needs_cra.
        - picked: after promos or "same as last order?", they chose: a promo number (promo_number), the same as their last
          order (same_as_last true), or a clear quantity of a product (items, e.g. "1 bottle lang" = 1 of their product).
        - no_promo: after the promos, they don't want any promo but haven't said no to ordering; after "same as last
          order?", a no.
        - confirmed: after the order confirmation (or "same as last order?"), they say it's right / yes / ok.
        - change: after the order confirmation, they change something: a new address (new_address, as they wrote it), a
          different promo (promo_number), quantity or product (items).
        - reason: after we asked why they won't order, their answer (set reason_category).
        - not_interested: they won't order now or don't want it any more. Set reason_category only when they write why;
          a plain no ("hindi na ako mag order", "sorry po", "no thanks", "not interested") gives none: null.
        - later: not now ("wag muna", "next time na lang"), or they will order later or name a later date (follow_up_on, YYYY-MM-DD).
        - has_stock: they still have some left (follow_up_on if they say when, pieces_left if they say how many bottles,
          boxes or packs: "wag na po may 3 bottle pa ako" = has_stock, pieces_left 3).
        - already_ordered: they say they already ordered or received it.
        - opt_out: they ask to stop the texts. wrong_number: the number isn't the customer's.
        - wants_call: they ask to be called ("call po kayo", "tawagan nyo po ako", "pa-call po").
        - complaint: unhappy with the delivery or service, or worried about the product: "fake", side effects, refunds,
          missing, damaged or wrong deliveries. Not a yes, whatever we asked before. When
          they also clearly say they won't order any more, it is not_interested; when we asked why, it is reason.
        - feedback: they share how the product worked for them, with no question and no order: no or poor results
          ("walang bisa", "di gumaling", "ganon pa rin", "lagi ngang talo"), or a good or bad opinion of it. They get a
          short survey on Sunday. Delivery, refund, side effect or service problems are complaint, not feedback.
        - acknowledged: only an acknowledgement with nothing to answer ("ok", "ok po", "sige", "salamat", "noted", a thumbs
          up), when no promo, order or question of ours is waiting for their answer. After promos or an order
          confirmation, "ok" is picked or confirmed, not acknowledged.
        - needs_cra: any question (how to take it, ingredients, delivery, health), prices or discounts not in the promos
          sent, anything else a person must answer. But a
          yes or a question about the price, discount or promo before we sent any ("yes, how much?", "magkano po?", "hm
          discount" (hm = how much), "oo, anong promo?") is ready_to_order: our promos answer it.
        - unclear: you can't tell what they mean.

        promo_number only for a number of the promos sent. items only when they name a quantity; product is the product's
        name as listed (empty for their own product). reason_category: has_stock, later, price, no_results, side_effect, not_needed,
        switched, already_ordered, other, or null when they give no reason (never guess one). will_text_us: true when they
        say they'll text, chat or message us themselves when they want to order ("mag-text na lang ako", "chat ko na lang
        kayo sa messenger"), else false. summary: one short English line for the CRA.
        TXT;
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'category' => ['type' => 'string', 'enum' => array_keys(self::CATEGORIES)],
                'summary' => ['type' => 'string'],
                'promo_number' => self::nullable(['type' => 'integer']),
                'same_as_last' => ['type' => 'boolean'],
                'items' => ['type' => 'array', 'items' => [
                    'type' => 'object',
                    'properties' => ['product' => ['type' => 'string'], 'quantity' => ['type' => 'integer']],
                    'required' => ['product', 'quantity'],
                    'additionalProperties' => false,
                ]],
                'new_address' => self::nullable(['type' => 'string']),
                'follow_up_on' => self::nullable(['type' => 'string']),
                'pieces_left' => self::nullable(['type' => 'integer']),
                'reason_category' => self::nullable(['type' => 'string', 'enum' => array_keys(SmsDeclineReason::CATEGORIES)]),
                'will_text_us' => ['type' => 'boolean'],
            ],
            'required' => ['category', 'summary', 'promo_number', 'same_as_last', 'items', 'new_address', 'follow_up_on', 'pieces_left', 'reason_category', 'will_text_us'],
            'additionalProperties' => false,
        ];
    }

    /**
     * A field Claude may leave empty: anyOf the type and null (structured outputs reject a type list with an enum).
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function nullable(array $schema): array
    {
        return ['anyOf' => [$schema, ['type' => 'null']]];
    }

    /**
     * Each category's label, for the Conversations badges and the Simulation.
     *
     * @return Collection<string, string>
     */
    public static function labels(): Collection
    {
        return collect(self::CATEGORIES)->map(fn (array $category) => $category[0]);
    }
}
