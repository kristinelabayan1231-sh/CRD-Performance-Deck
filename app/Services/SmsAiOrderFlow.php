<?php

namespace App\Services;

use App\Models\RestockReminder;
use App\Models\SmsAiFlow;
use App\Models\SmsReply;
use App\Support\PancakeBundle;
use App\Support\SmsAiFlowSettings;
use App\Support\SmsSettings;
use Carbon\CarbonImmutable;
use Closure;

/**
 * What the AI follow-up agent does with a customer's reply, given where it is with them (SmsAiFlow) and what Claude read
 * the reply to mean: a yes gets the CRA's promos in effect (or "same as your last order?"), their pick gets the order
 * confirmation, their YES saves the order as a draft for the CRA's call (Ready to order), one change is taken and the
 * next goes to the CRA; a no gets "why?" and the reason is saved. Every text comes from the AI conversation flow
 * (SmsAiFlowSettings: the published version, else config/sms_ai.php) or the CRA's promo message, never from Claude, so
 * prices and addresses are always the system's. step() saves and sends nothing:
 * SmsAiAgent does that for real replies, the Simulation keeps the state in the session.
 */
class SmsAiOrderFlow
{
    /**
     * The state of a customer with no flow yet.
     *
     * @return array{stage: ?string, offered: list<array<string, mixed>>, items: list<array<string, mixed>>, form: ?array<string, mixed>, changes: int, reason_id: ?int, note: ?string}
     */
    public static function blank(): array
    {
        return ['stage' => null, 'offered' => [], 'items' => [], 'form' => null, 'changes' => 0, 'reason_id' => null, 'note' => null];
    }

    /**
     * @param  array{stage: ?string, offered: list<array<string, mixed>>, items: list<array<string, mixed>>, form: ?array<string, mixed>, changes: int, reason_id: ?int, note: ?string}  $state
     * @param  array{category: string, summary: string, promo_number: ?int, same_as_last: bool, items: list<array{product: string, quantity: int}>, new_address: ?string, follow_up_on: ?string, reason_category: ?string}  $decision
     * @param  array{first_name: string, cra_name: string, product_id: ?int, product_name: string, promos: list<array{promo_id: int, name: string, price: int, quantity: int}>, promo_body: string, catalog: list<array{id: int, name: string, srp: int}>, last_order: Closure(): ?array<string, mixed>, bundles?: Closure(int): list<array{variation_id: string, product_id: ?string, label: string, count: ?int, price: int}>, body: string, today: CarbonImmutable}  $ctx
     * @return array{state: array<string, mixed>, texts: list<string>, effects: array{kind: string, handled: bool, follow_up_on: ?string, reason: ?array{id: ?int, category: string, text: string}, opt_out: ?string, confirmed: bool, takeover: bool, event: string}}
     */
    public function step(array $state, array $decision, array $ctx): array
    {
        $category = $decision['category'];

        $waitsForCra = $state['stage'] === SmsAiFlow::HANDED_OVER || ($state['stage'] === null && ($ctx['opted_out'] ?? false));

        // Only "ok" / "salamat" with nothing of ours waiting for their answer: closed, no text and no label. While the
        // CRA has their chat, it stays hers.
        if ($category === 'acknowledged' && ! in_array($state['stage'], [SmsAiFlow::OFFERED, SmsAiFlow::ASKED_SAME, SmsAiFlow::CONFIRMING], true)) {
            return $this->result($waitsForCra ? $state : [...$state, 'stage' => SmsAiFlow::DONE], [], SmsReply::OTHER, true);
        }

        // How the product worked for them: no text now; they get the survey on a Sunday (SmsSurveys). Not when opted out.
        if ($category === 'feedback' && ! ($ctx['opted_out'] ?? false)) {
            return $this->result($waitsForCra ? $state : [...$state, 'stage' => SmsAiFlow::DONE], [], SmsReply::OTHER, true,
                event: 'Feedback: survey on Sunday', survey: true);
        }

        // Handed to the CRA and she hasn't stepped in yet, or opted out and texting again: read, but no order is started.
        if ($waitsForCra) {
            return $this->waitingForCra($state, $decision, $ctx);
        }

        // After STOP: their answer to why is saved. Still has stock goes back on the follow-ups; the rest stay opted out.
        if ($state['stage'] === SmsAiFlow::STOP_ASKED) {
            return $this->stopAnswered($state, $decision, $ctx);
        }

        if (in_array($category, ['opt_out', 'wrong_number'], true)) {
            return $this->optOut($state, $category, $ctx);
        }

        // They asked for a call: "To Call", to the CRA whatever was going on.
        if ($category === 'wants_call') {
            return $this->handOver($state, 'To Call', $ctx, askedForCall: true);
        }

        // A complaint is never a yes, even as the answer to promos: Needs an answer, with no text.
        if ($category === 'complaint') {
            return $this->handOver($state, $decision['summary'] ?: 'Complaint', $ctx, ordering: false);
        }

        return match ($state['stage']) {
            SmsAiFlow::OFFERED, SmsAiFlow::ASKED_SAME => $this->choosing($state, $decision, $ctx),
            SmsAiFlow::CONFIRMING => $this->confirming($state, $decision, $ctx),
            SmsAiFlow::REASON_ASKED => $this->reasonGiven($state, $decision, $ctx),
            default => $this->fresh($state, $decision, $ctx),
        };
    }

    /**
     * A reply while they wait for the CRA (or after they opted out). Not now, still has stock, ordered, a no or STOP is
     * answered as usual, which closes their open YES (SmsAiAgent::apply) and sets the next follow-up. Wanting to order
     * waits in Ready to order for her call, anything else in Needs an answer, both with no text. With a complaint open,
     * or opted out, a not now gets no text either and they keep waiting for her.
     */
    private function waitingForCra(array $state, array $decision, array $ctx): array
    {
        $category = $decision['category'];

        if (in_array($category, ['opt_out', 'wrong_number'], true)) {
            return $this->optOut(self::blank(), $category, $ctx);
        }

        if (in_array($category, ['later', 'has_stock', 'already_ordered', 'not_interested'], true)) {
            // Their YES cancelled the follow-ups, so "still has stock" with no day needs one of its own.
            if ($category === 'has_stock' && ! $this->stockDay($decision, $ctx)) {
                $decision['follow_up_on'] = $this->followUpOn($decision, $ctx, 'later');
            }
            $step = $category === 'not_interested' ? $this->declined(self::blank(), $decision, $ctx) : $this->notNow(self::blank(), $decision, $ctx);

            return ($ctx['complaint_open'] ?? false) || ($ctx['opted_out'] ?? false) ? [...$step, 'state' => $state, 'texts' => []] : $step;
        }

        $wantsToOrder = in_array($category, ['ready_to_order', 'picked', 'confirmed'], true);
        $note = $decision['summary'] ?: ($wantsToOrder ? 'Wants to order' : 'Needs the CRA');

        return $this->result([...$state, 'stage' => SmsAiFlow::HANDED_OVER, 'note' => $state['note'] ?? mb_substr($note, 0, 250)], [],
            $wantsToOrder ? SmsReply::YES : SmsReply::OTHER, false, takeover: true, event: $wantsToOrder ? 'Wants to order: waits for the CRA\'s call' : 'Waits for the CRA');
    }

    /**
     * The day to text a customer who still has stock: the one they named, else just before what they have left runs out
     * ("may 3 bottle pa"); null when they said neither.
     */
    private function stockDay(array $decision, array $ctx): ?string
    {
        $named = $decision['follow_up_on'] ? CarbonImmutable::parse($decision['follow_up_on']) : null;

        return $named?->isAfter($ctx['today']) ? $named->toDateString()
            : SmsReplyFollowUps::stockDay($decision['pieces_left'] ?? null, $ctx['days_each'] ?? null, $ctx['today'])?->toDateString();
    }

    /**
     * A reply with no order or question of ours open. One the AI can't read goes straight to the CRA.
     */
    private function fresh(array $state, array $decision, array $ctx): array
    {
        // "Yes, how much?" / "Magkano po?" / "Hm discount": they want it and ask the price; the promos in effect answer it
        // (none: to the CRA's Ready to order), whether the AI read it as a question or as unclear. Any other yes with a
        // question ("Yes, COD po ba?") goes to Ready to order for her call.
        if (in_array($decision['category'], ['needs_cra', 'unclear', 'no_promo'], true) && self::asksPrice($ctx['body'])) {
            return $ctx['promos'] !== [] ? $this->startOrder(self::blank(), $ctx) : $this->handOver($state, $decision['summary'] ?: 'Asked the price', $ctx, ordering: true);
        }
        if ($decision['category'] === 'needs_cra' && self::saysYes($ctx['body'])) {
            return $this->handOver($state, $decision['summary'] ?: 'Said yes with a question', $ctx, ordering: true);
        }
        // Only a greeting ("Hello", "Hi po"): ask after their product and invite an order instead of leaving them waiting.
        if (self::isGreeting($ctx['body'])) {
            $text = $this->promosAllowed($ctx) ? 'greeting' : 'greeting_no_promo';

            return $this->result([...$state, 'stage' => SmsAiFlow::DONE], [$this->text($text, $ctx, ['{product}' => $ctx['product_name']])],
                SmsReply::OTHER, true, event: 'Greeted back with '.($text === 'greeting' ? 'the promo invite' : 'an order invite'));
        }

        return match ($decision['category']) {
            'ready_to_order', 'picked', 'confirmed' => $this->startOrder(self::blank(), $ctx),
            'not_interested', 'reason' => $this->declined(self::blank(), $decision, $ctx),
            'later', 'has_stock', 'already_ordered' => $this->notNow(self::blank(), $decision, $ctx),
            'unclear', 'no_promo', 'change' => $this->handOver($state, 'Unclear', $ctx, ordering: false),
            default => $this->handOver($state, $decision['summary'] ?: 'Needs the CRA', $ctx, ordering: false),
        };
    }

    /**
     * Whether the reply asks the price or the promo ("how much?", "magkano po", "ano promo", "presyo").
     */
    public static function asksPrice(string $body): bool
    {
        return (bool) preg_match('/\b(how\s*much|magkano|mag\s*kano|presyo|price|promo|discount|hm)\b/iu', $body);
    }

    /**
     * Whether the reply is only a greeting: "Hello", "Hi po", "Good morning maam", "Magandang umaga po", "Musta?" (any
     * case, punctuation or emoji), nothing else.
     */
    public static function isGreeting(string $body): bool
    {
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($body), -1, PREG_SPLIT_NO_EMPTY);
        $greetings = ['hello', 'helo', 'hellow', 'hellooo', 'helloo', 'hi', 'hii', 'hiii', 'hey', 'good', 'gud', 'morning', 'afternoon', 'evening', 'eve', 'day',
            'am', 'pm', 'magandang', 'umaga', 'hapon', 'gabi', 'tanghali', 'kumusta', 'kamusta', 'musta', 'mustah'];
        $fillers = ['po', 'poh', 'maam', 'ma', 'am', 'mam', 'madam', 'miss', 'sir', 'ate', 'kuya', 'te', 'there', 'ulit'];
        $core = ['hello', 'helo', 'hellow', 'hellooo', 'helloo', 'hi', 'hii', 'hiii', 'hey', 'kumusta', 'kamusta', 'musta', 'mustah'];
        // "Good" / "magandang" only with a time of day ("good morning", "gud pm", "magandang gabi").
        $timeOfDay = ['morning', 'afternoon', 'evening', 'eve', 'day', 'am', 'pm', 'umaga', 'hapon', 'gabi', 'tanghali'];
        $timed = array_intersect($words, ['good', 'gud', 'magandang']) !== [] && array_intersect($words, $timeOfDay) !== [];

        return $words !== [] && (array_intersect($words, $core) !== [] || $timed)
            && array_diff($words, $greetings, $fillers) === [];
    }

    /**
     * Whether the reply opens with a yes (sms_reminders.yes_words, "yes po", "opo", "sige").
     */
    public static function saysYes(string $body): bool
    {
        $first = strtoupper((string) preg_split('/[^\p{L}]+/u', trim($body), 2, PREG_SPLIT_NO_EMPTY)[0] ?? '');

        return $first !== '' && in_array($first, array_map('strtoupper', config('sms_reminders.yes_words')), true);
    }

    /**
     * They want to order: the promos in effect for their product, else "same as your last order?".
     */
    private function startOrder(array $state, array $ctx): array
    {
        if ($this->promosAllowed($ctx)) {
            $offered = array_values(array_map(fn (array $promo, int $index) => ['number' => $index + 1, ...$promo], $ctx['promos'], array_keys($ctx['promos'])));
            $body = trim(strtr($ctx['promo_body'], [
                '{first_name}' => $ctx['first_name'], '{product}' => $ctx['product_name'], '{cra_name}' => $ctx['cra_name'], '{promos}' => self::promoLines($offered),
            ]));

            return $this->result([...$state, 'stage' => SmsAiFlow::OFFERED, 'offered' => $offered], [$body], SmsReply::YES, true, event: 'Sent the promos in effect');
        }

        return $this->askSame($state, $ctx, $ctx['promos'] === [] ? 'No promo in effect' : 'Promos not for this customer (flow conditions)');
    }

    /**
     * "Promos in effect?" with the supervisors' conditions (AI conversation flow), e.g. not for one delivery area.
     */
    private function promosAllowed(array $ctx): bool
    {
        return $ctx['promos'] !== [] && SmsAiFlowSettings::promosAllowed(
            fn () => self::provinceOf((string) ((($ctx['last_order'])() ?? [])['location'] ?? '')), $ctx['product_id'], $ctx['cra_id'] ?? null, SmsSettings::now());
    }

    private function askSame(array $state, array $ctx, string $why): array
    {
        $form = $state['form'] ?? ($ctx['last_order'])();
        $last = collect(self::lastOrderItems($form))->map(fn (array $item) => $item['quantity'].' '.$item['name'])->join(', ') ?: $ctx['product_name'];

        return $this->result([...$state, 'stage' => SmsAiFlow::ASKED_SAME, 'form' => $form], [$this->text('same_as_last', $ctx, ['{last_order}' => $last])],
            SmsReply::YES, true, event: $why.': asked if same as the last order');
    }

    /**
     * After the promos or "same as last?": their pick goes to the order confirmation.
     */
    private function choosing(array $state, array $decision, array $ctx): array
    {
        $category = $decision['category'];

        if ($category === 'no_promo') {
            return $state['stage'] === SmsAiFlow::OFFERED
                ? $this->askSame($state, $ctx, "Didn't want the promos")
                : $this->handOver($state, 'Said no to the same order', $ctx);
        }

        if (in_array($category, ['not_interested', 'reason'], true)) {
            return $this->declined(self::blank(), $decision, $ctx);
        }

        if (in_array($category, ['later', 'has_stock', 'already_ordered'], true)) {
            return $this->notNow(self::blank(), $decision, $ctx);
        }

        // A plain "yes" to a list of promos: with one promo that's their pick; with more, which one is asked once.
        $plainYes = $category === 'ready_to_order' && ! $decision['promo_number'] && ! $decision['same_as_last'] && $decision['items'] === [];
        if ($state['stage'] === SmsAiFlow::OFFERED && $plainYes) {
            if (count($state['offered']) === 1) {
                $decision = [...$decision, 'promo_number' => 1];
            } elseif ($state['note'] !== SmsAiFlow::ASKED_PICK) {
                $numbers = collect($state['offered'])->pluck('number');

                return $this->result([...$state, 'note' => SmsAiFlow::ASKED_PICK], [$this->text('which_promo', $ctx, [
                    '{choices}' => collect($state['offered'])->map(fn (array $promo) => $promo['number'].') '.$promo['name'].' P'.number_format((int) $promo['price']))->join(' o '),
                    '{numbers}' => $numbers->slice(0, -1)->join(', ').' o '.$numbers->last(),
                ])], SmsReply::YES, true, event: 'Said yes to the promos: asked which one');
            }
        }

        if (in_array($category, ['picked', 'confirmed', 'ready_to_order'], true)) {
            $items = $this->itemsFor($state, $decision, $ctx);

            return $items === null
                ? $this->handOver($state, 'Not one of the choices', $ctx)
                : $this->confirmation($state, $items, $ctx);
        }

        return $this->handOver($state, $category === 'unclear' ? 'Not one of the choices' : ($decision['summary'] ?: 'Needs the CRA'), $ctx);
    }

    /**
     * After the order confirmation: YES saves the draft; one change is taken, the next goes to the CRA.
     */
    private function confirming(array $state, array $decision, array $ctx): array
    {
        $category = $decision['category'];

        if ($category === 'confirmed') {
            return $this->result([...$state, 'stage' => SmsAiFlow::CONFIRMED], [$this->text('confirmed', $ctx)], SmsReply::YES, false,
                confirmed: true, takeover: true, event: 'Confirmed by customer: draft saved for the CRA');
        }

        if (in_array($category, ['change', 'picked', 'no_promo'], true)) {
            if ($state['changes'] >= SmsAiFlowSettings::changesAllowed()) {
                return $this->handOver($state, 'Changed the order again', $ctx);
            }

            $items = $decision['promo_number'] || $decision['same_as_last'] || $decision['items'] !== [] ? $this->itemsFor($state, $decision, $ctx) : $state['items'];
            $address = trim((string) $decision['new_address']);
            if ($items === null || ($items === $state['items'] && $address === '')) {
                return $this->handOver($state, 'A change the AI could not read', $ctx);
            }

            $form = $state['form'];
            if ($address !== '') {
                // A new address loses the last order's location ids: the CRA checks it on the call.
                $form = [...$form, 'address' => $address, 'location' => '', 'province_id' => null, 'district_id' => null, 'commune_id' => null, 'address_changed' => true];
            }

            return $this->confirmation([...$state, 'form' => $form, 'changes' => $state['changes'] + 1], $items, $ctx, 'Changed the order: confirmation sent again');
        }

        if (in_array($category, ['not_interested', 'reason'], true)) {
            return $this->declined(self::blank(), $decision, $ctx);
        }

        return $this->handOver($state, $decision['summary'] ?: 'Needs the CRA', $ctx);
    }

    /**
     * Their answer to "why?": the reason is saved and the next follow-up stays 7 days out.
     */
    private function reasonGiven(array $state, array $decision, array $ctx): array
    {
        $category = $decision['category'];
        if (in_array($category, ['ready_to_order', 'picked', 'confirmed'], true)) {
            return $this->startOrder(self::blank(), $ctx);
        }

        if ($category === 'needs_cra') {
            return $this->handOver($state, $decision['summary'] ?: 'Needs the CRA', $ctx, ordering: false);
        }

        $date = $this->followUpOn($decision, $ctx, 'no');
        $reason = ['id' => $state['reason_id'], 'category' => $this->reasonCategory($decision), 'text' => $ctx['body']];

        return $this->result([...$state, 'stage' => SmsAiFlow::DONE], [$this->text('thanks_reason', $ctx, ['{date}' => $this->day($date)])], SmsReply::LATER, true,
            followUpOn: $date, reason: $reason, event: 'Reason saved: '.$reason['category']);
    }

    /**
     * A no: the reason is saved when they gave one, else asked; the next follow-up is 7 days out either way.
     */
    private function declined(array $state, array $decision, array $ctx): array
    {
        $date = $this->followUpOn($decision, $ctx, 'no');
        $category = $decision['reason_category'];

        if ($category && $category !== 'no_answer') {
            return $this->result([...$state, 'stage' => SmsAiFlow::DONE], [$this->text('thanks_reason', $ctx, ['{date}' => $this->day($date)])], SmsReply::LATER, true,
                followUpOn: $date, reason: ['id' => null, 'category' => $this->reasonCategory($decision), 'text' => $ctx['body']], event: 'Said no: reason saved');
        }

        return $this->result([...$state, 'stage' => SmsAiFlow::REASON_ASKED], [$this->text('ask_why', $ctx)], SmsReply::LATER, true,
            followUpOn: $date, reason: ['id' => null, 'category' => 'no_answer', 'text' => $ctx['body']], event: 'Said no: asked why');
    }

    /**
     * Later, still has stock or already ordered: saved as their reason; the next follow-up moves to their day (or stops).
     */
    private function notNow(array $state, array $decision, array $ctx): array
    {
        $category = $decision['category'];
        $reason = ['id' => null, 'category' => $category, 'text' => $ctx['body']];

        if ($category === 'already_ordered') {
            return $this->result([...$state, 'stage' => SmsAiFlow::DONE], [$this->text('already_ordered', $ctx)], SmsReply::ORDERED, true,
                reason: $reason, event: 'Says they ordered: follow-ups stopped');
        }

        // Still has stock: no reply; their follow-ups stay on schedule unless they named a day or how many they have left.
        if ($category === 'has_stock') {
            $named = $this->stockDay($decision, $ctx);

            if (! RestockReminder::followUpsOn()) {
                return $this->result([...$state, 'stage' => SmsAiFlow::DONE], [], SmsReply::HAS_STOCK, true, reason: $reason, event: 'Still has stock');
            }

            return $this->result([...$state, 'stage' => SmsAiFlow::DONE], [], SmsReply::HAS_STOCK, true, followUpOn: $named, reason: $reason,
                event: $named ? 'Still has stock: next follow-up '.$this->day($named) : 'Still has stock: follow-ups stay on schedule');
        }

        // Follow-ups off: told to text when ready, no follow-up set.
        $date = RestockReminder::followUpsOn() ? $this->followUpOn($decision, $ctx, $category) : null;
        $next = $date ? 'next follow-up '.$this->day($date).' (not told)' : 'no follow-up (follow-ups are off)';

        // They'll text us themselves: told to text when ready and save the number; the follow-up is set but not mentioned.
        if ($decision['will_text_us'] ?? false) {
            return $this->result([...$state, 'stage' => SmsAiFlow::DONE], [$this->text('will_text', $ctx)],
                SmsReply::LATER, true, followUpOn: $date, reason: $reason, event: 'Will text us: '.$next);
        }

        // Later: told to text when ready; the follow-up is set but not mentioned.
        return $this->result([...$state, 'stage' => SmsAiFlow::DONE], [$this->text('later', $ctx, ['{date}' => $date ? $this->day($date) : ''])],
            SmsReply::LATER, true, followUpOn: $date, reason: $reason, event: ucfirst($next));
    }

    /**
     * Opted out at once. Asking to stop gets one question why (stopAsked); a wrong number only the apology.
     */
    private function optOut(array $state, string $category, array $ctx): array
    {
        if ($category === 'opt_out') {
            return self::stopAsked([...$state, 'stage' => null], $ctx['first_name'], $ctx['cra_name'], $ctx['body'], $state['reason_id']);
        }

        return $this->result([...$state, 'stage' => SmsAiFlow::DONE], [$this->text($category, $ctx)], SmsReply::WRONG_NUMBER, true,
            reason: ['id' => $state['reason_id'], 'category' => 'wrong_number', 'text' => $ctx['body']], optOut: $category, event: 'Wrong number');
    }

    /**
     * STOP: opted out now, the follow-ups stopped; one text asking why (1 may stock pa, 2 hindi na kailangan, 3 iba pa),
     * no promo.
     *
     * @param  array<string, mixed>  $state
     * @return array{state: array<string, mixed>, texts: list<string>, effects: array<string, mixed>}
     */
    public static function stopAsked(array $state, string $firstName, string $craName, string $body, ?int $reasonId = null): array
    {
        $flow = new self;
        $ctx = ['first_name' => $firstName, 'cra_name' => $craName];

        return $flow->result([...self::blank(), ...$state, 'stage' => SmsAiFlow::STOP_ASKED], [$flow->text('stop_ask', $ctx)], SmsReply::STOP, true,
            reason: ['id' => $reasonId, 'category' => 'opted_out', 'text' => $body], optOut: 'opt_out', event: 'Opted out: asked why');
    }

    /**
     * Their answer to why they stopped, with no reply. Still has stock: off the opt-out list and back on the follow-ups
     * (the 1st one first_follow_up_days on, then day 7 and 14). Anything else: the reason is saved and they stay opted
     * out with no more texts.
     */
    private function stopAnswered(array $state, array $decision, array $ctx): array
    {
        $category = $decision['category'];

        if ($category === 'has_stock') {
            $date = $this->stockDay($decision, $ctx) ?? $ctx['today']->addDays(RestockReminder::followUpGap(1))->toDateString();

            return $this->result([...$state, 'stage' => SmsAiFlow::DONE], [], SmsReply::HAS_STOCK, true, followUpOn: $date, optIn: true,
                reason: ['id' => $state['reason_id'], 'category' => 'has_stock', 'text' => $ctx['body']], event: 'Stopped, still has stock: follow-ups again from '.$this->day($date));
        }

        if ($category === 'opt_out') {
            return $this->result([...$state, 'stage' => SmsAiFlow::DONE], [], SmsReply::STOP, true, event: 'Stays opted out');
        }

        // They want to order after all: Ready to order for the CRA's call, with no text (they're opted out).
        if (in_array($category, ['ready_to_order', 'picked', 'confirmed'], true)) {
            return $this->waitingForCra([...$state, 'note' => null], $decision, $ctx);
        }

        $reason = in_array($category, ['not_interested', 'reason', 'later', 'already_ordered', 'complaint'], true) ? $this->reasonCategory($decision) : 'opted_out';

        return $this->result([...$state, 'stage' => SmsAiFlow::DONE], [], SmsReply::NOT_INTERESTED, true,
            reason: ['id' => $state['reason_id'], 'category' => $reason, 'text' => $ctx['body']], event: 'Stays opted out: reason saved');
    }

    /**
     * To the CRA: the AI stops answering this customer. One from taking an order waits in Ready to order. Mid-order they
     * hear a call will process it; one who asked for a call hears a call is coming; anything else (feedback, a
     * complaint, a question, a vague reply) gets no text: CRAs call to confirm orders, not to answer those.
     */
    private function handOver(array $state, string $note, array $ctx, ?bool $ordering = null, bool $askedForCall = false): array
    {
        $ordering ??= in_array($state['stage'], SmsAiFlow::ORDERING, true);
        $text = match (true) {
            $ordering => 'hand_over',
            $askedForCall => 'hand_over_other',
            default => null,
        };

        return $this->result([...$state, 'stage' => SmsAiFlow::HANDED_OVER, 'note' => mb_substr($note, 0, 250)], $text ? [$this->text($text, $ctx)] : [],
            $ordering ? SmsReply::YES : SmsReply::OTHER, false, takeover: true, event: 'Handed to the CRA: '.$note);
    }

    /**
     * The order confirmation, written from their last Pancake order's name and address; no address goes to the CRA.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function confirmation(array $state, array $items, array $ctx, string $event = 'Order confirmation sent'): array
    {
        $form = $state['form'] ?? ($ctx['last_order'])();
        $address = trim(collect([$form['address'] ?? null, $form['location'] ?? null])->filter()->join(', '));
        if ($form === null || $address === '') {
            return $this->handOver([...$state, 'form' => $form], 'No address on their last order', $ctx, ordering: true);
        }

        $state = [...$state, 'stage' => SmsAiFlow::CONFIRMING, 'items' => $items, 'form' => $form];
        [$street, $landmark] = self::splitLandmark((string) ($form['address'] ?? ''));
        // A price only when every item has one (a promo, or Pancake's bundle of that many); else the CRA's call confirms it.
        $allPriced = collect($items)->every(fn (array $item) => ! empty($item['promo']) || ($item['priced'] ?? false));
        [$min, $max] = self::deliveryDays((string) ($form['location'] ?? ''));
        $text = $this->text('confirmation', $ctx, [
            '{name}' => trim((string) ($form['bill_full_name'] ?? '')) ?: $ctx['first_name'],
            '{address}' => trim(collect([$street, $form['location'] ?? null])->filter()->join(', ')),
            '{landmark}' => $landmark ?: '-',
            '{contact}' => trim((string) ($form['bill_phone_number'] ?? '')),
            '{order}' => collect($items)->map(fn (array $item) => $item['quantity'].'x '.$item['name'].($item['promo'] ? ' ('.$item['promo'].')' : ''))->join(', '),
            '{total}' => $allPriced
                ? strtr(SmsAiFlowSettings::text('total_promo'), ['{amount}' => number_format((int) collect($items)->sum('total'))])
                : SmsAiFlowSettings::text('total_no_promo'),
            '{delivery_days}' => strtr(SmsAiFlowSettings::text('delivery_days'), ['{min}' => $min, '{max}' => $max]),
        ]);

        return $this->result($state, [$text], SmsReply::YES, true, event: $event);
    }

    /**
     * What they picked: a promo by its number, the same as their last order, or a number of pieces of a product (their
     * promo of that many, else Pancake's bundle of that many at its price, else as they said it with no price: the
     * CRA's call confirms the bill); null when it's none of these (the CRA takes it). Each item keeps the Pancake
     * variation the draft orders (bundle × 1, else the single piece × how many) when there is one.
     *
     * @return list<array<string, mixed>>|null
     */
    private function itemsFor(array $state, array $decision, array $ctx): ?array
    {
        $number = (int) ($decision['promo_number'] ?? 0);
        if ($number > 0) {
            $promo = collect($state['offered'])->firstWhere('number', $number);

            return $promo ? [$this->promoItem($promo, $state, $ctx)] : null;
        }

        if ($decision['same_as_last'] || ($state['stage'] === SmsAiFlow::ASKED_SAME && $decision['category'] === 'confirmed' && $decision['items'] === [])) {
            $items = self::lastOrderItems($state['form'] ?? ($ctx['last_order'])());

            return $items === [] ? null : $items;
        }

        $items = [];
        foreach ($decision['items'] as $wanted) {
            $product = $this->catalogProduct((string) $wanted['product'], $ctx);
            $quantity = (int) $wanted['quantity'];
            if (! $product || $quantity < 1 || $quantity > 20) {
                return null;
            }

            $promo = $product['id'] === $ctx['product_id'] ? collect($state['offered'])->first(fn (array $promo) => (int) $promo['quantity'] === $quantity) : null;
            if ($promo) {
                $items[] = $this->promoItem($promo, $state, $ctx);

                continue;
            }

            $line = $this->posLine($product['id'], $quantity, $state, $ctx);
            $bundle = ($line['pos_quantity'] ?? null) === 1;
            $items[] = ['product_id' => $product['id'], 'name' => $product['name'], 'quantity' => $quantity, 'total' => $bundle ? $line['unit_price'] : null,
                'promo' => null, 'priced' => $bundle, ...$line];
        }

        return $items === [] ? null : $items;
    }

    /**
     * A promo they picked: its price, ordered as Pancake's bundle of that many (the difference as a discount).
     *
     * @param  array{name: string, price: int, quantity: int}  $promo
     * @return array<string, mixed>
     */
    private function promoItem(array $promo, array $state, array $ctx): array
    {
        $quantity = (int) $promo['quantity'];

        return ['product_id' => $ctx['product_id'], 'name' => $ctx['product_name'], 'quantity' => $quantity, 'total' => (int) $promo['price'], 'promo' => $promo['name'],
            'priced' => true, ...($ctx['product_id'] ? $this->posLine($ctx['product_id'], $quantity, $state, $ctx) : [])];
    }

    /**
     * The Pancake line for $pieces of our product: its bundle of that many × 1, else its single piece × $pieces; none
     * when Pancake has neither (or several products have it and none was on their last order).
     *
     * @return array{variation_id?: string, pancake_product_id?: ?string, label?: string, pos_quantity?: int, unit_price?: int}
     */
    private function posLine(int $productId, int $pieces, array $state, array $ctx): array
    {
        $variations = collect(isset($ctx['bundles']) ? ($ctx['bundles'])($productId) : []);
        $theirs = collect(($state['form'] ?? [])['items'] ?? [])->pluck('product_id')->filter()->map(fn ($id) => (string) $id)->all();

        foreach ([[$pieces, 1], [1, $pieces]] as [$count, $times]) {
            $matches = $variations->where('count', $count);
            $match = $matches->first(fn (array $variation) => in_array((string) $variation['product_id'], $theirs, true))
                ?? ($matches->pluck('product_id')->unique()->count() === 1 ? $matches->first() : null);
            if ($match) {
                return ['variation_id' => $match['variation_id'], 'pancake_product_id' => $match['product_id'], 'label' => $match['label'],
                    'pos_quantity' => $times, 'unit_price' => (int) $match['price']];
            }
        }

        return [];
    }

    /**
     * Their last order's items as the customer reads them: a bundle of one product in pieces ("2-HERBAL DROPS" × 1 =
     * 2 GALLVEX HERBAL DROPS), a mix by its code; each keeps its Pancake line.
     *
     * @param  array<string, mixed>|null  $form
     * @return list<array<string, mixed>>
     */
    public static function lastOrderItems(?array $form): array
    {
        return collect($form['items'] ?? [])->map(function (array $item) {
            $label = (string) $item['name'];
            $count = PancakeBundle::count($label);
            $times = (int) $item['quantity'];

            return ['product_id' => null, 'name' => $count ? (trim((string) ($item['product'] ?? '')) ?: $label) : $label, 'quantity' => $count ? $count * $times : $times,
                'total' => $times * (int) $item['price'], 'promo' => null, 'priced' => false,
                'variation_id' => $item['variation_id'] ?? null, 'pancake_product_id' => $item['product_id'] ?? null, 'label' => $label,
                'pos_quantity' => $times, 'unit_price' => (int) $item['price']];
        })->values()->all();
    }

    /**
     * The product they named: theirs when they named none (or it), else one product of the catalog by its name.
     *
     * @return array{id: int, name: string, srp: int}|null
     */
    private function catalogProduct(string $named, array $ctx): ?array
    {
        $named = mb_strtolower(trim($named));
        $theirs = collect($ctx['catalog'])->firstWhere('id', $ctx['product_id']);
        $fits = fn (array $product) => $named !== '' && (str_contains(mb_strtolower($product['name']), $named) || str_contains($named, mb_strtolower($product['name'])));

        if ($named === '' || ($theirs && $fits($theirs))) {
            return $theirs;
        }

        $matches = collect($ctx['catalog'])->filter($fits);

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * The draft's form for Ready to order: their last order's form with the confirmed items as their Pancake lines (a
     * promo's price as a discount), and a note of what they confirmed. An item with no Pancake line is left in the note
     * for the CRA ("Add in POS"); a bundle is never ordered more than once for a number of pieces.
     *
     * @return array<string, mixed>
     */
    public function draftData(array $state, CarbonImmutable $confirmedAt): array
    {
        $form = $state['form'] ?? [];
        $items = [];
        $discount = 0;
        $missing = [];

        foreach ($state['items'] as $item) {
            if (empty($item['variation_id'])) {
                $missing[] = $item['quantity'].'x '.$item['name'];

                continue;
            }

            $times = (int) ($item['pos_quantity'] ?? $item['quantity']);
            $unit = (int) ($item['unit_price'] ?? 0);
            $items[] = ['product_id' => $item['pancake_product_id'] ?? null, 'variation_id' => $item['variation_id'], 'name' => $item['label'] ?? $item['name'],
                'quantity' => $times, 'price' => $unit];
            if (! empty($item['promo'])) {
                $discount += max(0, $unit * $times - (int) $item['total']);
            }
        }

        $note = 'Confirmed by text '.$confirmedAt->format('M j, g:i A').': '.str_replace("\n", '; ', self::itemLines($state['items'])).' (AI-assisted)'
            .($missing ? ' · Add in POS: '.implode(', ', $missing) : '')
            .(($form['address_changed'] ?? false) ? ' · New address by text: check it' : '');

        // Orders are always free shipping, as the confirmation told them.
        return [...$form, 'items' => $items, 'discount' => $discount, 'shipping_fee' => 0, 'free_shipping' => true, 'note' => mb_substr($note, 0, 500)];
    }

    /**
     * The street part of an address and its landmark: "LM: …" / "Landmark: …", or what's in brackets
     * ("Purok Roxas (Barangay Hall)").
     *
     * @return array{0: string, 1: ?string}
     */
    public static function splitLandmark(string $address): array
    {
        $address = trim(preg_replace('/\s+/', ' ', $address));
        if (preg_match('/^(.*?)\b(?:LM|Landmark)\s*[:\-]\s*(.+)$/i', $address, $match)) {
            return [trim($match[1], ' ,;-'), trim($match[2], ' ,;')];
        }
        if (preg_match('/\(([^)]+)\)/', $address, $match)) {
            return [trim(preg_replace('/\s+/', ' ', str_replace($match[0], ' ', $address)), ' ,;-'), trim($match[1])];
        }

        return [$address, null];
    }

    /**
     * Delivery days [min, max] for an address's location ("Barangay, City, Province"), by its province's area in the
     * AI conversation flow (Visayas, Mindanao, any added area, else NCR / Luzon); no province, the fallback.
     *
     * @return array{0: int, 1: int}
     */
    public static function deliveryDays(string $location): array
    {
        return SmsAiFlowSettings::deliveryDaysFor(self::provinceOf($location));
    }

    /** The province of a location ("Barangay, City, Province"), as the area lists hold it. */
    public static function provinceOf(string $location): string
    {
        return SmsAiFlowSettings::normalizeProvince((string) collect(explode(',', $location))->map(fn (string $part) => trim($part))->filter()->last());
    }

    /**
     * "1) 2 bottles + 1 free - P899", one line per promo.
     *
     * @param  list<array{number: int, name: string, price: int}>  $offered
     */
    public static function promoLines(array $offered): string
    {
        return collect($offered)->map(fn (array $promo) => $promo['number'].') '.$promo['name'].' - P'.number_format((int) $promo['price']))->join("\n");
    }

    /**
     * "3x CanPro Guyabano (2 box + 1 free) - P899", one line per item.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public static function itemLines(array $items): string
    {
        return collect($items)->map(fn (array $item) => $item['quantity'].'x '.$item['name'].($item['promo'] ? ' ('.$item['promo'].')' : '')
            .($item['total'] !== null ? ' - P'.number_format((int) $item['total']) : ''))->join("\n");
    }

    private function reasonCategory(array $decision): string
    {
        $category = $decision['reason_category'] ?? null;

        return $category && $category !== 'no_answer' ? $category : 'other';
    }

    private function followUpOn(array $decision, array $ctx, string $kind): string
    {
        $named = $decision['follow_up_on'] ? CarbonImmutable::parse($decision['follow_up_on']) : null;

        return ($named && $named->isAfter($ctx['today']) ? $named : $ctx['today']->addDays(SmsAiFlowSettings::followUpDays($kind)))->toDateString();
    }

    private function day(string $date): string
    {
        return CarbonImmutable::parse($date)->format('M j');
    }

    /**
     * @param  array<string, string>  $extra
     */
    private function text(string $key, array $ctx, array $extra = []): string
    {
        return trim(strtr(SmsAiFlowSettings::text($key), ['{first_name}' => $ctx['first_name'], '{cra_name}' => $ctx['cra_name'], ...$extra]));
    }

    /**
     * @param  list<string>  $texts
     * @param  array{id: ?int, category: string, text: string}|null  $reason
     */
    private function result(array $state, array $texts, string $kind, bool $handled, ?string $followUpOn = null, ?array $reason = null,
        ?string $optOut = null, bool $confirmed = false, bool $takeover = false, string $event = '', bool $optIn = false, bool $survey = false): array
    {
        return [
            'state' => $state,
            'texts' => $texts,
            'effects' => ['kind' => $kind, 'handled' => $handled, 'follow_up_on' => $followUpOn, 'reason' => $reason, 'opt_out' => $optOut,
                'confirmed' => $confirmed, 'takeover' => $takeover, 'event' => $event, 'opt_in' => $optIn, 'survey' => $survey],
        ];
    }
}
