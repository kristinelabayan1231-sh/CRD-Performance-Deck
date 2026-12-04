<?php

namespace App\Services;

use App\Models\DoNotText;
use App\Models\Product;
use App\Models\RestockReminder;
use App\Models\SmsAiCall;
use App\Models\SmsAiTakeover;
use App\Models\SmsMessage;
use App\Models\SmsReply;
use App\Models\User;
use App\Support\SmsAiSettings;
use App\Support\SmsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Throwable;

/**
 * The AI follow-up agent's answers: a customer's reply to a CRA's follow-up (SmsReplyUploadController, right after the
 * reply is saved) is read by Claude (SmsAiBrain), sorted (ready to order, needs the CRA, a question, later, still has
 * stock, opt out, wrong number, not interested, already ordered, unclear) and answered from the CRA's phone, signed
 * with her name in texts. What the AI may answer on its own is set in Settings → SMS Reminders; the rest waits for the
 * CRA, and so do customers she took over, replies outside 6 AM–10 PM and every reply once the month's spend limit is
 * reached (they go by SmsReplyReader's rules instead). It never talks prices or discounts, nor handles complaints.
 */
class SmsAiAgent
{
    /** Category => [label, SmsReply kind, waits for the CRA, AUTO switch]. */
    public const CATEGORIES = [
        'ready_to_order' => ['Ready to order', SmsReply::YES, true, 'ready_to_order'],
        'needs_cra' => ['Needs CRA', SmsReply::OTHER, true, null],
        'question' => ['Question · AI answered', SmsReply::OTHER, false, 'question'],
        'later' => ['Later', SmsReply::LATER, false, 'later'],
        'has_stock' => ['Still has stock', SmsReply::HAS_STOCK, false, 'later'],
        'already_ordered' => ['Says they ordered', SmsReply::ORDERED, false, 'later'],
        'not_interested' => ['Not interested', SmsReply::NOT_INTERESTED, false, 'opt_out'],
        'opt_out' => ['Opted out', SmsReply::STOP, false, 'opt_out'],
        'wrong_number' => ['Wrong number', SmsReply::WRONG_NUMBER, false, 'opt_out'],
        'unclear' => ['Unclear', SmsReply::OTHER, false, 'unclear'],
    ];

    public function __construct(private SmsAiBrain $brain, private SmsSender $sender, private SmsReplyFollowUps $followUps) {}

    /**
     * Whether the AI answers this reply: the CRA's agent is on, it is 6 AM–10 PM, the customer wasn't taken over and the
     * month's spend limit isn't reached. STOP keeps its own instant confirmation.
     */
    public function handles(SmsReply $reply): bool
    {
        return $reply->kind !== SmsReply::STOP && $reply->restock_reminder_id !== null
            && SmsAiSettings::worksFor($reply->cra) && SmsAiSettings::answersNow()
            && ! SmsAiTakeover::has($reply->phone_key) && SmsAiSettings::underLimit();
    }

    /**
     * Read and answer a customer's reply. False when the AI couldn't (no key, Claude unreachable…): the reply then goes
     * by the rules (SmsReplyFollowUps) and waits for the CRA as before.
     */
    public function answer(SmsReply $reply): bool
    {
        $reply->loadMissing(['reminder', 'cra']);
        $text = $reply->reminder;
        $cra = $reply->cra;

        try {
            $decision = $this->decide($cra, $this->contextFor($reply, $text, $cra), $reply->id);
        } catch (Throwable $e) {
            report($e);
            SmsAiCall::create(['user_id' => $cra?->id, 'sms_reply_id' => $reply->id, 'model' => (string) config('sms_ai.model'), 'error' => mb_substr($e->getMessage(), 0, 250)]);
            $this->followUps->apply($reply);

            return false;
        }

        $this->apply($reply, $text, $cra, $decision);

        return true;
    }

    /**
     * Simulation (super admin): what the AI would answer the last customer text of a made-up conversation. Nothing is
     * sent or saved but the call's cost.
     *
     * @param  array{cra: User, first_name: string, products: list<string>, lines: list<array{from: string, body: string, at: string}>, ordered: bool}  $simulation
     * @return array{category: string, label: string, reply: ?string, follow_up_on: ?string, order: ?string, summary: string, waits_for_cra: bool}
     */
    public function simulate(array $simulation): array
    {
        $context = $this->context($simulation['cra']->smsName(), $simulation['first_name'], $simulation['products'],
            $simulation['lines'], $simulation['ordered'] ? ['A new order of theirs was created today in POS.'] : []);
        $decision = $this->decide($simulation['cra'], $context, null, simulated: true);
        $allowed = $this->allowedOnItsOwn($decision['category']);

        return [...$decision, 'label' => self::CATEGORIES[$decision['category']][0],
            'reply' => $allowed ? $decision['reply'] : null,
            'waits_for_cra' => self::CATEGORIES[$decision['category']][2] || ! $allowed];
    }

    /**
     * @return array{category: string, reply: ?string, follow_up_on: ?string, order: ?string, summary: string}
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
        $reply = trim((string) ($decision['reply'] ?? ''));
        $followUpOn = rescue(fn () => isset($decision['follow_up_on']) && $decision['follow_up_on'] ? CarbonImmutable::parse($decision['follow_up_on'])->toDateString() : null, null, false);

        return [
            'category' => $category,
            'reply' => $reply === '' ? null : mb_substr($reply, 0, 480),
            'follow_up_on' => $followUpOn,
            'order' => ($decision['order'] ?? null) ?: null,
            'summary' => trim((string) ($decision['summary'] ?? '')),
        ];
    }

    /**
     * Do what the AI decided: the reply's kind and follow-ups, an opt-out, and its answer from the CRA's phone.
     *
     * @param  array{category: string, reply: ?string, follow_up_on: ?string, order: ?string, summary: string}  $decision
     */
    private function apply(SmsReply $reply, RestockReminder $text, ?User $cra, array $decision): void
    {
        [, $kind, $waitsForCra] = self::CATEGORIES[$decision['category']];
        $allowed = $this->allowedOnItsOwn($decision['category']);

        // A category left off in Settings changes nothing: the reply waits for the CRA's answer.
        $reply->update([
            'kind' => $allowed ? $kind : SmsReply::OTHER,
            'follow_up_on' => $decision['follow_up_on'] ?? $reply->follow_up_on?->toDateString(),
            'ai_category' => $decision['category'],
            'ai_summary' => trim($decision['summary'].($decision['order'] ? ' · Order: '.$decision['order'] : '')),
            'ai_read_at' => now(),
        ]);
        if ($allowed) {
            $this->followUps->apply($reply);
        }

        if ($allowed && in_array($decision['category'], ['opt_out', 'wrong_number'], true) && ! DoNotText::has($reply->phone_key)) {
            DoNotText::create(['phone_key' => $reply->phone_key, 'reason' => $decision['category'] === 'opt_out' ? 'Asked to stop (AI)' : 'Wrong number (AI)']);
            RestockReminder::where('phone_key', $reply->phone_key)->changeable()->update(['status' => RestockReminder::SKIPPED, 'error' => 'Opted out']);
        }

        if (! $allowed || ! $decision['reply'] || ! $cra) {
            return;
        }

        if ($this->sender->send($cra, $reply->phone_number, $decision['reply']) === SmsSender::SENT) {
            SmsMessage::create(['restock_reminder_id' => $text->id, 'phone_user_id' => $cra->id, 'sent_by' => null,
                'phone_number' => $reply->phone_number, 'body' => $decision['reply'], 'sent_at' => now(), 'is_ai' => true]);
        }

        // Answered and nothing left for the CRA (ready to order and needs-CRA replies still wait for her call).
        if (! $waitsForCra) {
            $reply->update(['handled_at' => now()]);
        }
    }

    private function allowedOnItsOwn(string $category): bool
    {
        $switch = self::CATEGORIES[$category][3];

        return $switch === null || in_array($switch, SmsAiSettings::auto(), true);
    }

    /**
     * The conversation as the AI reads it: the customer, their products and notes, and the texts so far, oldest first.
     */
    private function contextFor(SmsReply $reply, RestockReminder $text, ?User $cra): string
    {
        $tz = config('segmentation.timezone');
        $texts = RestockReminder::where('phone_key', $reply->phone_key)->where('status', RestockReminder::SENT)->whereNotNull('sent_at')->get();
        $lines = collect()
            ->concat($texts->map(fn (RestockReminder $sent) => ['from' => 'CRA', 'body' => (string) $sent->message, 'at' => $sent->sent_at]))
            ->concat(SmsMessage::whereIn('restock_reminder_id', RestockReminder::where('phone_key', $reply->phone_key)->select('id'))->get()
                ->map(fn (SmsMessage $message) => ['from' => $message->is_ai ? 'CRA (AI)' : 'CRA', 'body' => $message->body, 'at' => $message->sent_at]))
            ->concat(SmsReply::where('phone_key', $reply->phone_key)->get()
                ->map(fn (SmsReply $earlier) => ['from' => 'Customer', 'body' => $earlier->body, 'at' => $earlier->received_at]))
            ->filter(fn (array $line) => $line['at'] !== null)
            ->sortBy(fn (array $line) => $line['at']->getTimestamp())
            ->take(-1 * (int) config('sms_ai.history'))
            ->map(fn (array $line) => ['from' => $line['from'], 'body' => $line['body'], 'at' => $line['at']->timezone($tz)->format('M j, g:i A')])
            ->values()->all();

        return $this->context($cra?->smsName() ?? 'your CRA', $text->firstName() ?: '', collect($text->coveredItems())->pluck('name')->unique()->values()->all(), $lines, []);
    }

    /**
     * @param  list<string>  $products
     * @param  list<array{from: string, body: string, at: string}>  $lines
     * @param  list<string>  $facts
     */
    private function context(string $craName, string $firstName, array $products, array $lines, array $facts): string
    {
        $notes = Product::whereIn('name', $products)->pluck('ai_notes', 'name');
        $productLines = collect($products)->map(fn (string $name) => '- '.$name.': '.(trim((string) ($notes[$name] ?? '')) ?: '(no notes: do not answer questions about this product, hand them to the CRA)'))->join("\n");
        $conversation = collect($lines)->map(fn (array $line) => "[{$line['at']}] {$line['from']}: {$line['body']}")->join("\n");

        return implode("\n\n", array_filter([
            'Today: '.SmsSettings::now()->format('l, M j, Y g:i A').' (Manila).',
            "CRA's name in texts: {$craName}",
            'Customer first name: '.($firstName ?: '(unknown)'),
            "Products of their last order, with the notes you may answer from:\n".($productLines ?: '- (none)'),
            $facts === [] ? null : "Facts:\n- ".implode("\n- ", $facts),
            "Conversation so far, oldest first (the last line is the reply to answer):\n".$conversation,
        ]));
    }

    private function instructions(): string
    {
        return <<<'TXT'
        You answer text messages (SMS) for a Filipino health-products retention team. A CRA (customer retention agent) texted a
        repeat customer a follow-up about restocking the product they bought; the customer replied. You read the reply, sort
        it, and write the CRA's answer.

        Sort the last customer text into exactly one category:
        - ready_to_order: they want to order or reorder now (e.g. "pwede po 2 box ulit", "yes", "order ako").
        - needs_cra: prices, discounts, promos, payment, complaints, refunds, missing or wrong deliveries, health problems or
          side effects, anything you can't answer from the product notes, or anything sensitive.
        - question: a question the product notes answer (how to take it, ingredients, sizes, delivery time).
        - later: they will order later or name a later date ("next month", "sa 15 na lang").
        - has_stock: they still have some left.
        - already_ordered: they say they already ordered or received it.
        - not_interested: they don't want it any more.
        - opt_out: they ask to stop the texts.
        - wrong_number: the number isn't the customer's.
        - unclear: you can't tell what they mean.

        Write the reply as the CRA, in the customer's language (Taglish is fine), warm, polite ("po", "opo"), short: one SMS,
        at most 300 characters, plain text, no emojis, no links. Use the CRA's name in texts when you mention her. Never say
        you are an AI or a bot. Never state prices, discounts, stock levels, delivery dates or health claims beyond the
        product notes; never promise anything the notes don't say. For each category:
        - ready_to_order: confirm the product and quantity they asked for and say the CRA will call them today to confirm the
          order. Put the product and quantity in "order".
        - needs_cra: a short acknowledgement that the CRA will call or text them soon, nothing more.
        - question: answer only from the product notes; if the notes don't cover it, use needs_cra instead.
        - later / has_stock: thank them and say you will remind them then. Put the day to text them again in follow_up_on
          (YYYY-MM-DD): the date they named, else 14 days from today for has_stock and 7 days for later.
        - already_ordered / not_interested: thank them briefly.
        - opt_out / wrong_number: one short confirmation that they won't get texts any more (wrong number: apologise).
        - unclear: ask once, briefly, what they mean. If the CRA already asked them that, use needs_cra with no reply.
        Set reply to null only when no text should go out.

        summary: one short English line for the CRA about what the customer wants and what you did.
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
                'reply' => ['type' => ['string', 'null']],
                'follow_up_on' => ['type' => ['string', 'null']],
                'order' => ['type' => ['string', 'null']],
                'summary' => ['type' => 'string'],
            ],
            'required' => ['category', 'reply', 'follow_up_on', 'order', 'summary'],
            'additionalProperties' => false,
        ];
    }

    /**
     * Each category's label, for the Conversations filters and badges.
     *
     * @return Collection<string, string>
     */
    public static function labels(): Collection
    {
        return collect(self::CATEGORIES)->map(fn (array $category) => $category[0]);
    }
}
