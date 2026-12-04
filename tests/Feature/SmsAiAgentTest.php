<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SmsAiCall;
use App\Models\SmsAiTakeover;
use App\Models\SmsMessage;
use App\Models\SmsReply;
use App\Models\User;
use App\Services\SmsAiBrain;
use App\Support\SmsAiSettings;
use App\Support\SmsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

/**
 * The AI follow-up agent: it answers replies for CRAs who have it on (sorting them, texting back as the CRA), leaves
 * the rest to the rules, sends follow-ups only during the shift with a gap between texts, and the Simulation is for
 * super admins only.
 */
class SmsAiAgentTest extends TestCase
{
    use RefreshDatabase;

    private User $anna;

    private FakeSmsBrain $brain;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Asia/Manila'));
        config(['services.anthropic.key' => 'test-key']);
        Setting::put(SmsSettings::ENABLED, '1');
        Http::fake(['trigger.macrodroid.com/*' => Http::response('ok')]);
        $this->brain = new FakeSmsBrain;
        $this->app->instance(SmsAiBrain::class, $this->brain);

        Product::create(['name' => 'CanPro Guyabano', 'consumption_days' => 30, 'ai_notes' => 'Inumin 2x a day after meals.']);
        $this->anna = User::create(['email' => 'anna@example.com', 'display_name' => 'Anna', 'sms_name' => 'Gina', 'role_id' => Role::firstWhere('slug', Role::CRA)->id,
            'is_active' => true, 'exclusive_from' => '2026-11-01', 'sms_ai_enabled' => true, 'shift_start' => '06:00', 'shift_end' => '15:00']);
        $this->anna->forceFill(['call_webhook_url' => 'https://trigger.macrodroid.com/device-1/call', 'sms_confirmed_at' => now(), 'sms_marked_ready_by' => $this->anna->id])->save();
    }

    private function text(string $phone, string $status = RestockReminder::SENT, string $remindOn = '2026-11-20'): RestockReminder
    {
        $this->seq++;

        return RestockReminder::create([
            'phone_key' => substr($phone, -10), 'phone_number' => $phone, 'customer_name' => 'Maria Santos', 'product_id' => Product::first()->id,
            'products' => 'CanPro Guyabano', 'customer_type' => 'repeat', 'run_out_on' => '2026-11-27', 'remind_on' => $remindOn, 'kind' => RestockReminder::REMINDER,
            'follow_up_number' => 0, 'user_id' => $this->anna->id, 'status' => $status, 'message' => 'Hi Maria! Malapit na maubos ang CanPro Guyabano mo.',
            'sent_at' => $status === RestockReminder::SENT ? now()->subHour() : null, 'queued_at' => $status === RestockReminder::QUEUED ? now() : null,
        ]);
    }

    private function reply(string $phone, string $message): void
    {
        $this->withToken($this->anna->issueRecordingToken())->postJson(route('api.sms-replies.store'), ['number' => $phone, 'message' => $message])->assertCreated();
    }

    /**
     * @return list<string> texts handed to the phone
     */
    private function textsSent(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0])->filter(fn (Request $request) => str_contains($request->url(), '/sms'))
            ->map(fn (Request $request) => (string) ($request->data()['message'] ?? ''))->values()->all();
    }

    public function test_a_customer_ready_to_order_gets_the_ais_answer_and_waits_for_the_cras_call(): void
    {
        $this->text('09170000001');
        $this->brain->decision = ['category' => 'ready_to_order', 'reply' => 'Opo Maria, tatawagan ka ni Gina ngayon para i-confirm.', 'follow_up_on' => null, 'order' => '2 box CanPro Guyabano', 'summary' => 'Wants 2 box'];

        $this->reply('09170000001', 'pwede po 2 box ulit');

        $reply = SmsReply::sole();
        $this->assertSame([SmsReply::YES, 'ready_to_order', 'Wants 2 box · Order: 2 box CanPro Guyabano'], [$reply->kind, $reply->ai_category, $reply->ai_summary]);
        $this->assertNull($reply->handled_at);
        $this->assertSame(['Opo Maria, tatawagan ka ni Gina ngayon para i-confirm.'], $this->textsSent());
        $this->assertTrue(SmsMessage::sole()->is_ai);
        $this->assertStringContainsString("CRA's name in texts: Gina", $this->brain->contexts[0]);
        $this->assertStringContainsString('CanPro Guyabano: Inumin 2x a day after meals.', $this->brain->contexts[0]);
        $this->assertSame(1, SmsAiCall::count());
    }

    public function test_an_answered_question_needs_nothing_more_from_the_cra(): void
    {
        $this->text('09170000001');
        $this->brain->decision = ['category' => 'question', 'reply' => '2x a day po after meals.', 'follow_up_on' => null, 'order' => null, 'summary' => 'Asked how to take it'];

        $this->reply('09170000001', 'ilang beses po iinumin?');

        $this->assertNotNull(SmsReply::sole()->handled_at);
        $this->assertSame(['2x a day po after meals.'], $this->textsSent());
    }

    public function test_a_category_switched_off_waits_for_the_cra_unanswered(): void
    {
        SmsAiSettings::setAuto(['ready_to_order', 'later', 'opt_out', 'unclear']);
        $this->text('09170000001');
        $this->brain->decision = ['category' => 'question', 'reply' => '2x a day po.', 'follow_up_on' => null, 'order' => null, 'summary' => 'Asked how to take it'];

        $this->reply('09170000001', 'ilang beses po iinumin?');

        $reply = SmsReply::sole();
        $this->assertSame([SmsReply::OTHER, null], [$reply->kind, $reply->handled_at]);
        $this->assertSame([], $this->textsSent());
    }

    public function test_an_opt_out_stops_every_text_still_to_go(): void
    {
        $this->text('09170000001');
        $waiting = $this->text('09170000001', RestockReminder::QUEUED, '2026-11-27');
        $this->brain->decision = ['category' => 'opt_out', 'reply' => 'Noted po, hindi na kayo makakatanggap ng texts.', 'follow_up_on' => null, 'order' => null, 'summary' => 'Asked to stop'];

        $this->reply('09170000001', 'wag nyo na po ako i-text');

        $this->assertDatabaseHas('do_not_texts', ['phone_key' => '9170000001']);
        $this->assertSame(RestockReminder::SKIPPED, $waiting->fresh()->status);
    }

    public function test_the_ai_leaves_replies_to_the_rules_when_it_should_not_answer(): void
    {
        $this->text('09170000001');
        $this->text('09170000002');
        $this->text('09170000003');
        SmsAiTakeover::create(['phone_key' => '9170000001', 'user_id' => $this->anna->id]);
        $this->reply('09170000001', 'Meron pa po ako');

        $this->travelTo(CarbonImmutable::parse('2026-11-20 22:30', 'Asia/Manila'));
        $this->reply('09170000002', 'Meron pa po ako');

        $this->travelTo(CarbonImmutable::parse('2026-11-21 10:00', 'Asia/Manila'));
        SmsAiCall::create(['model' => 'claude-opus-5-5', 'cost_usd' => 10]);
        $this->reply('09170000003', 'Meron pa po ako');

        $this->assertSame([], $this->brain->contexts);
        $this->assertSame([SmsReply::HAS_STOCK], SmsReply::pluck('kind')->unique()->values()->all());
        $this->assertSame(0, SmsReply::whereNotNull('ai_category')->count());
    }

    public function test_a_segmentation_cra_is_left_to_the_rules_while_that_tracker_is_off(): void
    {
        $this->anna->update(['exclusive_from' => null]);
        $this->text('09170000001');

        $this->reply('09170000001', 'Meron pa po ako');

        $this->assertSame([], $this->brain->contexts);
        $this->assertSame(SmsReply::HAS_STOCK, SmsReply::sole()->kind);
    }

    public function test_when_claude_fails_the_reply_goes_by_the_rules(): void
    {
        $this->text('09170000001');
        $this->brain->fails = true;

        $this->reply('09170000001', 'Meron pa po ako');

        $this->assertSame(SmsReply::HAS_STOCK, SmsReply::sole()->kind);
        $this->assertNotNull(SmsReply::sole()->action);
        $this->assertNotNull(SmsAiCall::sole()->error);
    }

    public function test_follow_ups_go_out_only_during_her_shift_with_a_gap_between_texts(): void
    {
        $first = $this->text('09170000001', RestockReminder::QUEUED);
        $second = $this->text('09170000002', RestockReminder::QUEUED);

        $this->artisan('reminders:send');
        $this->artisan('reminders:send');

        $this->assertNotNull($first->fresh()->handed_at);
        $this->assertNull($second->fresh()->handed_at);

        $this->travelTo(CarbonImmutable::parse('2026-11-20 16:00', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->assertNull($second->fresh()->handed_at);

        $this->travelTo(CarbonImmutable::parse('2026-11-21 08:00', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->assertNotNull($second->fresh()->handed_at);
    }

    public function test_only_a_super_admin_opens_the_simulation(): void
    {
        $admin = User::create(['email' => 'admin@example.com', 'role_id' => Role::superAdmin()->id, 'is_active' => true]);
        $supervisor = User::create(['email' => 'lead@example.com', 'role_id' => Role::firstWhere('slug', Role::CRA_SUPERVISOR)->id, 'is_active' => true]);

        $this->actingAs($supervisor)->get(route('sms-reminders.simulation.index'))->assertForbidden();
        $this->actingAs($this->anna)->get(route('sms-reminders.simulation.index'))->assertForbidden();
        $this->actingAs($admin)->get(route('sms-reminders.simulation.index'))->assertOk()->assertSee('New simulation');
    }

    public function test_a_simulated_chat_shows_the_ais_answer_and_sends_nothing(): void
    {
        $admin = User::create(['email' => 'admin@example.com', 'role_id' => Role::superAdmin()->id, 'is_active' => true]);
        $this->brain->decision = ['category' => 'ready_to_order', 'reply' => 'Opo, tatawagan ka ni Gina.', 'follow_up_on' => null, 'order' => '1 box', 'summary' => 'Wants 1 box'];
        $this->actingAs($admin);

        $this->post(route('sms-reminders.simulation.start'), ['cra_id' => $this->anna->id, 'product_id' => Product::first()->id, 'customer_name' => 'Liza Ramos',
            'body' => 'Hi {first_name}, si {cra_name} po ito. Kumusta ang {product} mo?'])->assertRedirect();
        $this->post(route('sms-reminders.simulation.order'))->assertRedirect();
        $this->post(route('sms-reminders.simulation.message'), ['body' => 'order po ulit'])->assertRedirect();

        $this->get(route('sms-reminders.simulation.index'))->assertOk()
            ->assertSee('Hi Liza, si Gina po ito. Kumusta ang CanPro Guyabano mo?')
            ->assertSee('AI sorted: Ready to order · 1 box')
            ->assertSee('Opo, tatawagan ka ni Gina.');
        $this->assertStringContainsString('A new order of theirs was created today in POS.', $this->brain->contexts[0]);
        $this->assertSame([], $this->textsSent());
        $this->assertTrue(SmsAiCall::sole()->simulated);
    }
}

/**
 * Claude stand-in: answers with $decision, records what it was given, or fails.
 */
class FakeSmsBrain implements SmsAiBrain
{
    /** @var array<string, mixed> */
    public array $decision = ['category' => 'needs_cra', 'reply' => null, 'follow_up_on' => null, 'order' => null, 'summary' => ''];

    public bool $fails = false;

    /** @var list<string> */
    public array $contexts = [];

    public function decide(string $system, string $context, array $schema): array
    {
        $this->contexts[] = $context;

        if ($this->fails) {
            throw new RuntimeException('Claude is unreachable.');
        }

        return ['decision' => $this->decision, 'model' => 'claude-opus-5-5', 'input_tokens' => 1000, 'output_tokens' => 100];
    }
}
