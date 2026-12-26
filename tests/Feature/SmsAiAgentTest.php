<?php

namespace Tests\Feature;

use App\Models\CallRecording;
use App\Models\DoNotText;
use App\Models\OrderDraft;
use App\Models\Product;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SmsAiCall;
use App\Models\SmsAiFlow;
use App\Models\SmsAiFlowVersion;
use App\Models\SmsAiTakeover;
use App\Models\SmsDeclineReason;
use App\Models\SmsMessage;
use App\Models\SmsPromo;
use App\Models\SmsReply;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Services\PancakeBundles;
use App\Services\PancakeOrderCreator;
use App\Services\RestockReminders;
use App\Services\SmsAiAgent;
use App\Services\SmsAiBrain;
use App\Services\SmsAiOrderFlow;
use App\Support\SmsAiFlowSettings;
use App\Support\SmsAiSettings;
use App\Support\SmsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

/**
 * The AI follow-up agent: Claude only reads what a reply means; the system takes the order by text (promos, the order
 * confirmation, a draft for the CRA's call), asks why on a no and saves the reason, hands the rest to the CRA, answers
 * only during her shift (replies before it wait), and leaves replies to the rules when it shouldn't answer.
 */
class SmsAiAgentTest extends TestCase
{
    use RefreshDatabase;

    private User $anna;

    private FakeSmsBrain $brain;

    private Product $canPro;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // These cover the follow-ups (sms_reminders.follow_ups, off by default): SmsSimpleSendingTest covers sending without them.
        config(['sms_reminders.follow_ups' => true]);

        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Asia/Manila'));
        config(['services.anthropic.key' => 'test-key']);
        Setting::put(SmsSettings::ENABLED, '1');
        Http::fake(['trigger.macrodroid.com/*' => Http::response('ok')]);
        $this->brain = new FakeSmsBrain;
        $this->app->instance(SmsAiBrain::class, $this->brain);
        // No Pancake variations unless a test sets them (bundles()): the tests never reach Pancake.
        $this->mock(PancakeBundles::class, fn (MockInterface $mock) => $mock->shouldReceive('forProduct')->andReturn([]));

        $this->canPro = Product::create(['name' => 'CanPro Guyabano', 'keywords' => 'CanPro', 'consumption_days' => 30, 'srp' => 499]);
        $this->anna = User::create(['email' => 'anna@example.com', 'display_name' => 'Anna', 'sms_name' => 'Gina', 'role_id' => Role::firstWhere('slug', Role::CRA)->id,
            'is_active' => true, 'exclusive_from' => '2026-11-01', 'sms_ai_enabled' => true, 'shift_start' => '06:00', 'shift_end' => '15:00']);
        $this->anna->forceFill(['call_webhook_url' => 'https://trigger.macrodroid.com/device-1/call', 'sms_confirmed_at' => now(), 'sms_marked_ready_by' => $this->anna->id, 'sms_ai_on_at' => now()->subDay()])->save();
    }

    private function text(string $phone, string $status = RestockReminder::SENT, string $remindOn = '2026-11-20'): RestockReminder
    {
        $this->seq++;

        return RestockReminder::create([
            'phone_key' => substr($phone, -10), 'phone_number' => $phone, 'customer_name' => 'Maria Santos', 'product_id' => $this->canPro->id,
            'products' => 'CanPro Guyabano', 'customer_type' => 'repeat', 'run_out_on' => '2026-11-27', 'remind_on' => $remindOn, 'kind' => RestockReminder::REMINDER,
            'follow_up_number' => 0, 'user_id' => $this->anna->id, 'status' => $status, 'message' => 'Hi Maria! Malapit na maubos ang CanPro Guyabano mo.',
            'sent_at' => $status === RestockReminder::SENT ? now()->subHour() : null, 'queued_at' => $status === RestockReminder::QUEUED ? now() : null,
        ]);
    }

    private function reply(string $phone, string $message): void
    {
        $this->withToken($this->anna->issueRecordingToken())->postJson(route('api.sms-replies.store'), ['number' => $phone, 'message' => $message])->assertCreated();
    }

    private function promos(): void
    {
        SmsPromo::create(['user_id' => $this->anna->id, 'product_id' => $this->canPro->id, 'name' => '2 box + 1 free', 'price' => 899, 'quantity' => 3, 'is_active' => true]);
        SmsPromo::create(['user_id' => $this->anna->id, 'product_id' => $this->canPro->id, 'name' => '3 box + 2 free', 'price' => 1399, 'quantity' => 5, 'is_active' => true]);
    }

    /**
     * Their last Pancake order, as Ready to order's Create order fills it in.
     */
    private function lastOrder(?array $items = null): void
    {
        $items ??= [['product_id' => 'p1', 'variation_id' => 'v1', 'name' => 'CanPro Guyabano', 'quantity' => 2, 'price' => 499]];
        $this->mock(PancakeOrderCreator::class, fn (MockInterface $mock) => $mock->shouldReceive('prefill')->andReturn([
            'bill_full_name' => 'Maria Santos', 'bill_phone_number' => '09170000001', 'address' => '123 Rizal St.', 'province_id' => '1', 'district_id' => '2', 'commune_id' => '3',
            'location' => 'San Isidro, Antipolo, Rizal', 'items' => $items,
            'page_id' => 'page', 'warehouse_id' => 'w1', 'shipping_fee' => 120, 'free_shipping' => false, 'discount' => 0, 'note' => null, 'note_print' => null, 'last_order' => 'Nov 4, 2026',
        ]));
    }

    /**
     * Pancake's CanPro variations: 1 box (v1), the 2-box and 3-box bundles, and a mix.
     */
    private function bundles(bool $twoBox = true): void
    {
        $variations = [
            ['variation_id' => 'v1', 'product_id' => 'p1', 'name' => 'CanPro Guyabano', 'label' => '1 CanPro', 'count' => 1, 'price' => 499],
            ['variation_id' => 'v2', 'product_id' => 'p1', 'name' => 'CanPro Guyabano', 'label' => '2 CanPro', 'count' => 2, 'price' => 799],
            ['variation_id' => 'v3', 'product_id' => 'p1', 'name' => 'CanPro Guyabano', 'label' => '3 CanPro', 'count' => 3, 'price' => 1099],
            ['variation_id' => 'vm', 'product_id' => 'p1', 'name' => 'CanPro Guyabano', 'label' => '2 CanPro + 1 Ginseng Soap', 'count' => null, 'price' => 500],
        ];
        $variations = array_values(array_filter($variations, fn (array $variation) => $twoBox || $variation['count'] !== 2));
        $this->mock(PancakeBundles::class, fn (MockInterface $mock) => $mock->shouldReceive('forProduct')->with($this->canPro->id)->andReturn($variations));
    }

    /**
     * @return list<string> texts handed to the phone
     */
    private function textsSent(): array
    {
        return Http::recorded()->map(fn (array $pair) => $pair[0])->filter(fn (Request $request) => str_contains($request->url(), '/sms'))
            ->map(fn (Request $request) => (string) ($request->data()['message'] ?? ''))->values()->all();
    }

    private function flow(): SmsAiFlow
    {
        return SmsAiFlow::latest('id')->firstOrFail();
    }

    public function test_stop_opts_out_at_once_asks_why_and_may_stock_pa_goes_back_on_the_follow_ups_with_no_reply(): void
    {
        $this->text('09170000001');

        $this->reply('09170000001', 'STOP');
        $this->assertTrue(DoNotText::has('9170000001'));
        $this->assertSame(['Noted po, hindi na po namin kayo ite-text. Pwede po bang malaman bakit? 1) May stock pa po 2) Hindi na kailangan 3) Iba pa'], $this->textsSent());

        $this->reply('09170000001', '1');
        $this->assertFalse(DoNotText::has('9170000001'));
        $this->assertSame('has_stock', SmsDeclineReason::sole()->category);
        $followUp = RestockReminder::where('kind', RestockReminder::FOLLOW_UP)->sole();
        $this->assertSame(['2026-11-23', 1, RestockReminder::PENDING], [$followUp->remind_on->toDateString(), $followUp->follow_up_number, $followUp->status]);
        // No reply to their answer; 1, 2 and 3 are read without Claude.
        $this->assertCount(1, $this->textsSent());
        $this->assertSame(0, SmsAiCall::count());
    }

    public function test_after_stop_any_answer_but_may_stock_pa_keeps_them_opted_out_with_no_more_texts(): void
    {
        $this->text('09170000001');

        $this->reply('09170000001', 'STOP');
        $this->reply('09170000001', '2');

        $this->assertTrue(DoNotText::has('9170000001'));
        $this->assertSame('not_needed', SmsDeclineReason::sole()->category);
        $this->assertCount(1, $this->textsSent());
    }

    public function test_a_plain_yes_to_several_promos_is_asked_which_one_once(): void
    {
        $this->text('09170000001');
        $this->promos();
        $this->lastOrder();
        $this->brain->says('ready_to_order', [], 'ready_to_order', [], 'picked', ['promo_number' => 2]);

        $this->reply('09170000001', 'Opo');
        $this->reply('09170000001', 'Yes po');
        $this->assertSame('Salamat po! Alin po ang gusto ninyo: 1) 2 box + 1 free P899 o 2) 3 box + 2 free P1,399? Reply 1 o 2 lang po.', $this->textsSent()[1]);
        $this->assertSame(SmsAiFlow::OFFERED, $this->flow()->stage);

        $this->reply('09170000001', '2');
        $this->assertStringContainsString("Order: 5x CanPro Guyabano (3 box + 2 free)\nTotal Bill: Php 1,399 (FREE SHIPPING)", $this->textsSent()[2]);
    }

    public function test_a_first_time_buyer_gets_her_first_text_with_the_ticked_promos_and_their_number_starts_the_order(): void
    {
        $this->promos();
        $ticked = SmsPromo::where('name', '3 box + 2 free')->sole();
        SmsTemplate::create(['user_id' => $this->anna->id, 'name' => 'First', 'purpose' => SmsTemplate::FIRST_TIME, 'product_id' => $this->canPro->id, 'is_active' => true,
            'body' => 'Hi {first_name}! Promo po: {promos} Reply 1 po. - {cra_name}', 'promo_ids' => [$ticked->id]]);
        $first = $this->text('09170000001', RestockReminder::QUEUED);
        $first->update(['customer_type' => 'first']);
        $this->lastOrder();
        $this->brain->says('picked', ['promo_number' => 1]);

        $this->artisan('reminders:send');
        $this->assertSame('Hi Maria! Promo po: 1) 3 box + 2 free - P1,399 Reply 1 po. - Gina Reply STOP to opt out.', $this->textsSent()[0]);
        $this->assertSame([['number' => 1, 'promo_id' => $ticked->id, 'name' => '3 box + 2 free', 'price' => 1399, 'quantity' => 5]], $this->flow()->offered);

        $first->update(['status' => RestockReminder::SENT, 'sent_at' => now()]);
        $this->reply('09170000001', '1');
        $this->assertStringContainsString("Order: 5x CanPro Guyabano (3 box + 2 free)\nTotal Bill: Php 1,399 (FREE SHIPPING)", $this->textsSent()[1]);
    }

    public function test_a_repeat_customer_keeps_the_normal_reminder_and_a_first_text_with_no_promo_in_effect_is_not_used(): void
    {
        SmsTemplate::create(['user_id' => $this->anna->id, 'name' => 'First', 'purpose' => SmsTemplate::FIRST_TIME, 'is_active' => true, 'body' => 'Promo po: {promos}']);
        $repeat = $this->text('09170000001', RestockReminder::QUEUED);
        $first = $this->text('09170000002', RestockReminder::QUEUED);
        $first->update(['customer_type' => 'first']);

        $this->assertNull(app(RestockReminders::class)->templateFor($first));
        $this->promos();
        $this->assertNull(app(RestockReminders::class)->templateFor($repeat->fresh()));
        $this->assertSame('First', app(RestockReminders::class)->templateFor($first->fresh())?->name);
    }

    public function test_a_lapsed_customer_gets_the_built_in_first_text_listing_every_promo_and_their_number_starts_the_order(): void
    {
        $this->promos();
        $first = $this->text('09170000001', RestockReminder::QUEUED);
        $first->update(['run_out_on' => '2026-09-30']);
        $this->lastOrder();
        $this->brain->says('picked', ['promo_number' => 2]);

        $this->artisan('reminders:send');
        $this->assertSame("Hi Maria! Kumusta po ang CanPro Guyabano nyo? Baka paubos na po. Promo po ngayon:\n1) 2 box + 1 free - P899\n2) 3 box + 2 free - P1,399\nReply lang po ng number ng gusto nyo. - Gina Reply STOP to opt out.",
            $this->textsSent()[0]);
        $this->assertSame([1, 2], array_column($this->flow()->offered, 'number'));
        $this->assertNull($first->fresh()->sms_template_id);

        $first->update(['status' => RestockReminder::SENT, 'sent_at' => now()]);
        $this->reply('09170000001', '2');
        $this->assertStringContainsString("Order: 5x CanPro Guyabano (3 box + 2 free)\nTotal Bill: Php 1,399 (FREE SHIPPING)", $this->textsSent()[1]);
    }

    public function test_the_built_in_promo_text_skips_repeat_customers_not_lapsed_cras_without_promos_and_cras_with_their_own_first_text(): void
    {
        $repeat = $this->text('09170000001', RestockReminder::QUEUED);
        $first = $this->text('09170000002', RestockReminder::QUEUED);
        $first->update(['customer_type' => 'first']);

        // No promos yet: the plain text.
        $this->assertTrue(app(RestockReminders::class)->firstPromosFor($first)->isEmpty());

        $this->promos();
        $reminders = app(RestockReminders::class);
        $this->assertTrue($reminders->firstPromosFor($repeat)->isEmpty());
        $this->assertSame(['2 box + 1 free', '3 box + 2 free'], $reminders->firstPromosFor($first)->pluck('name')->all());

        SmsTemplate::create(['user_id' => $this->anna->id, 'name' => 'Own', 'purpose' => SmsTemplate::FIRST_TIME, 'is_active' => true, 'body' => 'Promo po: {promos}']);
        $this->assertTrue(app(RestockReminders::class)->firstPromosFor($first->fresh())->isEmpty());
        $this->assertStringStartsWith('Promo po: 1) 2 box + 1 free', app(RestockReminders::class)->messageFor($first->fresh()));
    }

    public function test_supervisors_change_the_built_in_promo_text_in_settings(): void
    {
        $admin = User::create(['email' => 'admin@example.com', 'display_name' => 'Admin', 'role_id' => Role::firstWhere('slug', Role::SUPER_ADMIN)->id, 'is_active' => true]);
        $this->promos();
        $first = $this->text('09170000001', RestockReminder::QUEUED);
        $first->update(['customer_type' => 'first']);

        $this->actingAs($admin)->put(route('settings.sms-reminders.update'), [
            'send_time' => '07:00', 'daily_cap' => 300, 'windows' => [['from' => '07:00', 'until' => '12:00']],
            'first_promo_body' => 'Hello {first_name}! Promo: {promos} Reply number - {cra_name}',
        ])->assertRedirect();

        $this->assertSame("Hello Maria! Promo: 1) 2 box + 1 free - P899\n2) 3 box + 2 free - P1,399 Reply number - Gina Reply STOP to opt out.", app(RestockReminders::class)->messageFor($first));
    }

    public function test_the_ai_texts_customers_who_just_ran_out_before_lapsed_ones(): void
    {
        $lapsed = $this->text('09170000001', RestockReminder::QUEUED);
        $lapsed->update(['run_out_on' => '2026-09-30']);
        $justRanOut = $this->text('09170000002', RestockReminder::QUEUED);
        $justRanOut->update(['run_out_on' => '2026-11-17']);

        $this->artisan('reminders:send');

        $this->assertNotNull($justRanOut->fresh()->handed_at);
        $this->assertNull($lapsed->fresh()->handed_at);
    }

    public function test_a_lapsed_customer_gets_one_follow_up_then_no_response(): void
    {
        $text = $this->text('09170000001');
        $text->update(['run_out_on' => '2026-10-01', 'sent_at' => now()]);

        $this->travelTo(CarbonImmutable::parse('2026-11-20 21:00', 'Asia/Manila'));
        $this->artisan('reminders:follow-up');
        $followUp = RestockReminder::where('kind', RestockReminder::FOLLOW_UP)->sole();
        $this->assertSame('2026-11-23', $followUp->remind_on->toDateString());

        $followUp->update(['status' => RestockReminder::SENT, 'sent_at' => CarbonImmutable::parse('2026-11-23 10:00', 'Asia/Manila')]);
        $this->travelTo(CarbonImmutable::parse('2026-11-23 21:00', 'Asia/Manila'));
        $this->artisan('reminders:follow-up');
        $this->assertNotNull($followUp->fresh()->no_response_at);
        $this->assertSame(1, RestockReminder::where('kind', RestockReminder::FOLLOW_UP)->count());
    }

    public function test_a_yes_with_no_order_by_the_next_morning_gets_one_nudge(): void
    {
        $text = $this->text('09170000001');
        SmsReply::create(['user_id' => $this->anna->id, 'restock_reminder_id' => $text->id, 'phone_key' => '9170000001', 'phone_number' => '09170000001',
            'body' => 'YES', 'kind' => SmsReply::YES, 'received_at' => now(), 'ai_read_at' => now()]);

        $this->travelTo(CarbonImmutable::parse('2026-11-21 08:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->assertSame([], $this->textsSent());

        $this->travelTo(CarbonImmutable::parse('2026-11-21 09:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->artisan('reminders:send');
        $this->assertSame(['Hi Maria, tuloy pa po ba ang order ninyo? Reply YES at may tatawag po na personal order assistant para i-process ito. Salamat po!'], $this->textsSent());
        $this->assertTrue(SmsMessage::sole()->is_ai);
    }

    public function test_a_yes_followed_by_another_kind_of_reply_gets_no_nudge(): void
    {
        $text = $this->text('09170000001');
        foreach ([['YES', SmsReply::YES, 20], ['salamat, may tanong pa po ako', SmsReply::OTHER, 10]] as [$body, $kind, $minutesAgo]) {
            SmsReply::create(['user_id' => $this->anna->id, 'restock_reminder_id' => $text->id, 'phone_key' => '9170000001', 'phone_number' => '09170000001',
                'body' => $body, 'kind' => $kind, 'received_at' => now()->subMinutes($minutesAgo), 'ai_read_at' => now()]);
        }

        $this->travelTo(CarbonImmutable::parse('2026-11-21 09:30', 'Asia/Manila'));
        $this->artisan('reminders:send');

        $this->assertSame([], $this->textsSent());
    }

    public function test_a_complaint_after_the_promos_waits_for_an_answer_not_in_ready_to_order_and_stops_automatic_texts(): void
    {
        $this->text('09170000001');
        $this->promos();
        $this->brain->says('ready_to_order', [], 'complaint', ['summary' => 'No effect']);

        $this->reply('09170000001', 'order po');
        $this->reply('09170000001', 'di gumaling mata ko');

        $this->assertCount(1, $this->textsSent());
        $complaint = SmsReply::latest('id')->first();
        $this->assertSame([SmsReply::OTHER, null, 'complaint'], [$complaint->kind, $complaint->handled_at, $complaint->ai_category]);
        $this->assertSame(0, SmsReply::wantsToReorder()->count());

        $this->artisan('reminders:follow-up');
        $this->assertSame(0, RestockReminder::where('kind', RestockReminder::FOLLOW_UP)->count());

        $this->travelTo(CarbonImmutable::parse('2026-11-21 09:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->assertCount(1, $this->textsSent());
    }

    public function test_may_stock_pa_after_a_complaint_sets_the_follow_up_with_no_text_and_the_complaint_still_waits(): void
    {
        $this->text('09170000001');
        $this->brain->says('complaint', [], 'has_stock', ['pieces_left' => 3], 'later', []);

        $this->reply('09170000001', 'fake yata gamot');
        $this->reply('09170000001', 'Wag npo may 3botle pa ako');

        // 3 boxes of 30 days, 3 days before they run out.
        $this->assertSame('2027-02-15', RestockReminder::where('kind', RestockReminder::FOLLOW_UP)->sole()->remind_on->toDateString());
        $this->reply('09170000001', 'wag muna ngayon');

        $this->assertSame([], $this->textsSent());
        $this->assertSame(['complaint'], SmsReply::needsAnswer()->pluck('ai_category')->all());
        $this->assertTrue(SmsAiTakeover::has('9170000001'));
    }

    public function test_later_after_a_hand_over_takes_their_yes_off_ready_to_order_and_the_ai_answers_them_again(): void
    {
        $this->text('09170000001');
        $this->promos();
        $this->brain->says('ready_to_order', [], 'unclear', [], 'later', [], 'ready_to_order', []);

        $this->reply('09170000001', 'order po');
        $this->reply('09170000001', 'may 5 box po ba na mas mura?');
        $this->assertSame(1, SmsReply::wantsToReorder()->count());

        $this->reply('09170000001', 'wag muna po pala');
        $this->assertSame(0, SmsReply::wantsToReorder()->count());
        $this->assertSame('2026-11-27', RestockReminder::where('kind', RestockReminder::FOLLOW_UP)->sole()->remind_on->toDateString());
        $this->assertStringContainsString('Text ka lang dito', $this->textsSent()[2]);

        $this->reply('09170000001', 'sige order na ako');
        $this->assertStringContainsString('1) 2 box + 1 free', $this->textsSent()[3]);
    }

    public function test_a_yes_after_a_hand_over_goes_to_ready_to_order_with_no_text(): void
    {
        $this->text('09170000001');
        $this->brain->says('needs_cra', [], 'picked', ['items' => [['product' => '', 'quantity' => 1]]]);

        $this->reply('09170000001', 'paano po ito gamitin?');
        $this->reply('09170000001', 'Isa lang');

        $this->assertSame(['Isa lang'], SmsReply::wantsToReorder()->pluck('body')->all());
        $this->assertSame([], $this->textsSent());
    }

    public function test_the_ai_stops_reading_a_handed_over_customer_once_the_cra_took_over_or_called(): void
    {
        foreach (['09170000001', '09170000002'] as $phone) {
            $this->text($phone);
            $this->brain->says('needs_cra', []);
            $this->reply($phone, 'paano po ito gamitin?');
        }
        SmsAiTakeover::where('phone_key', '9170000001')->update(['user_id' => $this->anna->id]);
        CallRecording::create(['user_id' => $this->anna->id, 'phone_key' => '9170000002', 'phone_number' => '09170000002', 'called_at' => now()->addMinute(),
            'duration_seconds' => 40, 'drive_file_id' => 'drive-1', 'mime_type' => 'audio/mp4', 'size_bytes' => 1]);

        $this->reply('09170000001', 'okay lang po ba ito');
        $this->reply('09170000002', 'okay lang po ba ito');

        $this->assertSame(2, SmsAiCall::count());
    }

    public function test_a_customer_who_stopped_and_asks_if_it_is_available_waits_in_ready_to_order_with_no_promo_text(): void
    {
        $this->text('09170000001');
        $this->promos();
        DoNotText::create(['phone_key' => '9170000001', 'reason' => 'Replied STOP']);
        $this->brain->says('ready_to_order', ['summary' => 'Asks if still available']);

        $this->reply('09170000001', 'Available pa ba ang canpro?');

        $this->assertSame(1, SmsReply::wantsToReorder()->count());
        $this->assertSame([], $this->textsSent());
        $this->assertTrue(DoNotText::has('9170000001'));
    }

    public function test_replies_are_listed_latest_first_and_a_customer_the_cra_just_answered_stays_on_top(): void
    {
        $texts = [];
        foreach ([['09170000001', 'Ana Reyes', 'magkano po?', SmsReply::OTHER, 3, null], ['09170000002', 'Ben Cruz', 'meron pa po', SmsReply::HAS_STOCK, 1, now()],
            ['09170000003', 'Carla Diaz', 'gusto ko umorder', SmsReply::OTHER, 5, now()]] as [$phone, $name, $body, $kind, $hoursAgo, $handled]) {
            $texts[$name] = $text = $this->text($phone);
            $text->update(['customer_name' => $name, 'sent_at' => now()->subHours(6)]);
            SmsReply::create(['user_id' => $this->anna->id, 'restock_reminder_id' => $text->id, 'phone_key' => substr($phone, -10), 'phone_number' => $phone,
                'body' => $body, 'kind' => $kind, 'received_at' => now()->subHours($hoursAgo), 'handled_at' => $handled]);
        }
        // Carla replied first, but Anna answered her a moment ago: she is the latest, not last in "Answered".
        SmsMessage::create(['restock_reminder_id' => $texts['Carla Diaz']->id, 'phone_user_id' => $this->anna->id, 'sent_by' => $this->anna->id,
            'phone_number' => '09170000003', 'body' => 'Saan po location mo?', 'sent_at' => now()->subMinutes(5)]);

        $this->actingAs($this->anna)->get(route('sms-reminders.conversations.index'))->assertOk()
            ->assertSeeInOrder(['Carla Diaz', 'Ben Cruz', 'Ana Reyes', '3 h · Overdue']);
        $this->get(route('sms-reminders.conversations.index', ['group' => 'stock']))->assertOk()->assertSee('Ben Cruz')->assertDontSee('Ana Reyes');
    }

    public function test_a_yes_gets_her_promos_a_pick_gets_the_confirmation_and_their_yes_saves_a_draft_for_her_call(): void
    {
        $this->text('09170000001');
        $this->promos();
        $this->lastOrder();
        $this->brain->says('ready_to_order', [], 'picked', ['promo_number' => 1], 'confirmed', []);

        $this->bundles();

        $this->reply('09170000001', 'Opo, order po ako ulit');
        $this->assertStringContainsString("1) 2 box + 1 free - P899\n2) 3 box + 2 free - P1,399", $this->textsSent()[0]);
        $this->assertStringEndsWith('- Gina', $this->textsSent()[0]);
        $this->assertSame(SmsAiFlow::OFFERED, $this->flow()->stage);
        $this->assertNotNull(SmsReply::latest('id')->first()->handled_at);

        $this->reply('09170000001', '1 po');
        $this->assertSame("FINAL ORDER REQUEST\n\nName: Maria Santos\nAddress: 123 Rizal St., San Isidro, Antipolo, Rizal\nLandmark: -\nContact Number: 09170000001\nOrder: 3x CanPro Guyabano (2 box + 1 free)\nTotal Bill: Php 899 (FREE SHIPPING)\n\nDelivery Days: MINIMUM OF 2 - MAXIMUM OF 3 DAYS\n\nReply YES po kung tama, o i-text ang babaguhin. - Gina",
            $this->textsSent()[1]);

        $this->reply('09170000001', 'Yes po tama');
        $this->assertStringContainsString('May tatawag po sa inyo na personal order assistant', $this->textsSent()[2]);

        $draft = OrderDraft::sole();
        $this->assertTrue($draft->is_ai);
        // The promo's 3 boxes are Pancake's 3-box bundle once, its price brought down to the promo's.
        $this->assertSame([['product_id' => 'p1', 'variation_id' => 'v3', 'name' => '3 CanPro', 'quantity' => 1, 'price' => 1099]], $draft->data['items']);
        $this->assertSame(200, $draft->data['discount']);
        $this->assertSame(899, $draft->codTotal());
        $this->assertTrue($draft->data['free_shipping']);
        $this->assertStringContainsString('(AI-assisted)', $draft->data['note']);

        $confirmed = SmsReply::latest('id')->first();
        $this->assertSame([SmsReply::YES, null], [$confirmed->kind, $confirmed->handled_at]);
        $this->assertSame([SmsAiFlow::CONFIRMED, $draft->id], [$this->flow()->stage, $this->flow()->order_draft_id]);
        $this->assertTrue(SmsAiTakeover::has('9170000001'));
        $this->assertSame(3, SmsMessage::where('is_ai', true)->count());

        Http::preventStrayRequests();
        $this->actingAs($this->anna)->get(route('sms-reminders.ready.index'))->assertOk()
            ->assertSeeInOrder(['Confirmed by customer', 'Maria Santos', 'AI-assisted']);
    }

    public function test_yes_how_much_gets_her_promos_even_when_the_ai_reads_it_as_needing_the_cra(): void
    {
        $this->text('09170000001');
        $this->promos();
        $this->brain->says('needs_cra', ['summary' => 'Replied yes and asks how much it costs']);

        $this->reply('09170000001', 'Yes, how much?');

        $this->assertStringContainsString("1) 2 box + 1 free - P899\n2) 3 box + 2 free - P1,399", $this->textsSent()[0]);
        $this->assertSame(SmsAiFlow::OFFERED, $this->flow()->stage);
        $this->assertSame(SmsReply::YES, SmsReply::sole()->kind);
    }

    public function test_a_hello_gets_the_promo_invite_and_a_yes_then_gets_the_promos(): void
    {
        $this->text('09170000001');
        $this->promos();
        $this->brain->says('unclear', ['summary' => 'Only said hello'], 'ready_to_order', []);

        $this->reply('09170000001', 'Hello');

        $this->assertStringContainsString('May promo po kami ngayon, baka po gusto nyo umorder kung ubos na po ang stock nyo.', $this->textsSent()[0]);
        $this->assertSame(SmsAiFlow::DONE, $this->flow()->stage);
        $this->assertNotNull(SmsReply::sole()->handled_at);

        $this->reply('09170000001', 'yes po');
        $this->assertStringContainsString('1) 2 box + 1 free - P899', $this->textsSent()[1]);
        $this->assertSame(SmsAiFlow::OFFERED, $this->flow()->stage);
    }

    public function test_a_greeting_without_promos_still_invites_an_order_without_mentioning_a_promo(): void
    {
        $this->text('09170000001');
        $this->brain->says('unclear', ['summary' => 'Greeting only']);

        $this->reply('09170000001', 'Good morning po 😊');

        $this->assertStringContainsString('Baka po gusto nyo umorder ulit', $this->textsSent()[0]);
        $this->assertStringNotContainsString('promo', $this->textsSent()[0]);
    }

    public function test_only_a_reply_that_is_just_a_greeting_counts_as_one(): void
    {
        foreach (['Hello', 'hi po!', 'Hello maam', 'Good morning po', 'Magandang umaga po', 'Musta?', 'Gud pm ate 😊'] as $greeting) {
            $this->assertTrue(SmsAiOrderFlow::isGreeting($greeting), $greeting);
        }
        foreach (['Hello, may stock pa ako', 'Hi yes', 'Hello sino to?', 'po', 'Good', ''] as $reply) {
            $this->assertFalse(SmsAiOrderFlow::isGreeting($reply), $reply);
        }
    }

    public function test_hm_discount_read_as_unclear_still_gets_her_promos(): void
    {
        $this->text('09170000001');
        $this->promos();
        $this->brain->says('unclear', ['summary' => 'Unclear if she wants the discount or is asking about it']);

        $this->reply('09170000001', 'Hm discount');

        $this->assertStringContainsString('1) 2 box + 1 free - P899', $this->textsSent()[0]);
        $this->assertSame([SmsAiFlow::OFFERED, SmsReply::YES], [$this->flow()->stage, SmsReply::sole()->kind]);
    }

    public function test_a_yes_with_a_question_and_no_promos_goes_to_ready_to_order_not_needs_an_answer(): void
    {
        $this->text('09170000001');
        $this->text('09170000002');
        $this->brain->says('needs_cra', ['summary' => 'Asks the price'], 'needs_cra', ['summary' => 'Asks if COD']);

        $this->reply('09170000001', 'Magkano po?');
        $this->reply('09170000002', 'Yes po, COD po ba?');

        // They hear a call is coming that will answer it and take the order.
        $this->assertCount(2, $this->textsSent());
        $this->assertStringContainsString('may tatawag po sa inyo na personal order assistant', $this->textsSent()[1]);
        foreach (SmsReply::orderBy('id')->get() as $reply) {
            $this->assertSame([SmsReply::YES, null], [$reply->kind, $reply->handled_at]);
        }
        $this->assertSame(2, SmsReply::wantsToReorder()->count());
    }

    public function test_a_yes_to_the_ai_gets_no_follow_up_and_going_quiet_mid_order_hands_them_to_the_cra(): void
    {
        $this->text('09170000001');
        $this->text('09170000002');
        $this->promos();
        $this->lastOrder();
        $this->brain->says('ready_to_order', [], 'ready_to_order', []);
        $this->reply('09170000001', 'Opo, order po ako ulit');

        // The 9 PM check: a yes gets no follow-up, and an order step answered today stays with the AI.
        $this->travelTo(CarbonImmutable::parse('2026-11-20 21:00', 'Asia/Manila'));
        $this->artisan('reminders:follow-up');
        $this->assertSame(['9170000002'], RestockReminder::where('kind', RestockReminder::FOLLOW_UP)->pluck('phone_key')->all());
        $this->assertSame(SmsAiFlow::OFFERED, $this->flow()->stage);

        // Quiet: follow-up 1 two hours after the promos, follow-up 2 the next morning from 9 AM; never the promos again.
        $this->travelTo(CarbonImmutable::parse('2026-11-20 12:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->travelTo(CarbonImmutable::parse('2026-11-21 08:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->travelTo(CarbonImmutable::parse('2026-11-21 09:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->artisan('reminders:send');
        $this->assertSame(['Hello po, alin po sa promo ang kukunin nyo? o ilang bottle po ang gusto nila kunin?', 'Hello po, follow up ko lang po kung ilang bottle ang order nila?'],
            array_slice($this->textsSent(), 1));

        // Quiet after both: to Ready to order for her call, and the AI stops answering them.
        $this->travelTo(CarbonImmutable::parse('2026-11-21 21:00', 'Asia/Manila'));
        $this->artisan('reminders:follow-up');
        $this->assertSame([SmsAiFlow::HANDED_OVER, SmsAiAgent::WENT_QUIET], [$this->flow()->stage, $this->flow()->note]);
        $this->assertNull(SmsReply::where('phone_key', '9170000001')->sole()->handled_at);
        $this->assertTrue(SmsAiTakeover::has('9170000001'));
        $this->actingAs($this->anna)->get(route('sms-reminders.ready.index'))->assertOk()
            ->assertViewHas('threads', fn ($threads) => $threads->pluck('phone_key')->all() === ['9170000001'])->assertSee(SmsAiAgent::WENT_QUIET);

        // Texting again while on Ready to order: the AI is told they said yes and the CRA will call.
        SmsAiTakeover::where('phone_key', '9170000001')->delete();
        SmsAiFlow::query()->update(['stage' => SmsAiFlow::DONE]);
        $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00', 'Asia/Manila'));
        $this->reply('09170000001', 'Kailan po dadating?');
        $this->assertStringContainsString('They already said yes to reordering', end($this->brain->contexts));
    }

    public function test_a_customer_only_sent_a_promo_text_gets_no_mid_order_follow_up_and_never_goes_to_ready_to_order(): void
    {
        // 2026-12-20: list texts with promos open a flow, so customers who never replied were asked which promo they'd take.
        // A reply to an older text doesn't count as answering this one.
        $this->promos();
        $older = $this->text('09170000001');
        SmsReply::create(['user_id' => $this->anna->id, 'restock_reminder_id' => $older->id, 'phone_key' => '9170000001', 'phone_number' => '09170000001',
            'body' => 'Salamat po', 'kind' => SmsReply::HAS_STOCK, 'received_at' => now()->subMinutes(30)]);
        $older->delete();
        $first = $this->text('09170000001', RestockReminder::QUEUED);
        $first->update(['run_out_on' => '2026-09-30']);
        $this->artisan('reminders:send');
        $first->update(['status' => RestockReminder::SENT, 'sent_at' => now()]);
        $this->assertSame(SmsAiFlow::OFFERED, $this->flow()->stage);

        $this->travelTo(CarbonImmutable::parse('2026-11-20 13:00', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->travelTo(CarbonImmutable::parse('2026-11-21 09:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->assertCount(1, $this->textsSent());

        // Even those already sent both follow-ups, or quiet over two days, aren't handed to the CRA as a yes.
        $this->flow()->update(['follow_ups' => 2, 'followed_up_at' => now()]);
        $this->travelTo(CarbonImmutable::parse('2026-11-23 22:05', 'Asia/Manila'));
        $this->artisan('reminders:follow-up');
        $this->assertSame(SmsAiFlow::OFFERED, $this->flow()->stage);
        $this->assertFalse(SmsAiTakeover::has('9170000001'));
    }

    public function test_a_quiet_customer_after_the_order_confirmation_gets_two_follow_ups_and_their_yes_still_confirms(): void
    {
        $this->text('09170000001');
        $this->promos();
        $this->lastOrder();
        $this->brain->says('ready_to_order', [], 'picked', ['promo_number' => 1], 'confirmed', []);
        $this->reply('09170000001', 'order po');
        $this->reply('09170000001', '1 po');

        // Not before two hours: nothing.
        $this->travelTo(CarbonImmutable::parse('2026-11-20 11:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->assertCount(2, $this->textsSent());

        $this->travelTo(CarbonImmutable::parse('2026-11-20 12:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->artisan('reminders:send');
        $this->travelTo(CarbonImmutable::parse('2026-11-21 09:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->assertSame(['Hi Maria! confirm na po ba ito?', 'Hello po, pa reply nalang po ng Yes or Ok to confirm na tama ang details at mai process ko na po ito.'],
            array_slice($this->textsSent(), 2));
        $this->assertSame(1, collect($this->textsSent())->filter(fn (string $body) => str_starts_with($body, 'FINAL ORDER REQUEST'))->count());

        $this->reply('09170000001', 'Ok po');
        $this->assertSame(SmsAiFlow::CONFIRMED, $this->flow()->stage);
        $this->assertSame(1, OrderDraft::count());
    }

    public function test_two_quiet_customers_both_get_follow_up_2_the_next_day_and_the_queue_keeps_sending(): void
    {
        // 2026-12-11: with two customers quiet mid-order, the second one's follow-up 2 read the settings from a variable
        // the first one had overwritten, and every run stopped before any text was handed to a phone.
        $this->text('09170000001');
        $this->text('09170000002');
        $this->promos();
        $this->lastOrder();
        $this->brain->says('ready_to_order', [], 'ready_to_order', []);
        $this->reply('09170000001', 'order po');
        $this->reply('09170000002', 'order po');

        $this->travelTo(CarbonImmutable::parse('2026-11-20 12:30', 'Asia/Manila'));
        $this->artisan('reminders:send')->assertSuccessful();
        $this->assertSame([1, 1], SmsAiFlow::orderBy('id')->pluck('follow_ups')->all());

        // Next morning: both get follow-up 2, and a text waiting in the queue still goes to the phone.
        $this->travelTo(CarbonImmutable::parse('2026-11-21 09:30', 'Asia/Manila'));
        $waiting = $this->text('09170000003', RestockReminder::QUEUED, '2026-11-21');
        $this->artisan('reminders:send')->assertSuccessful();
        $this->assertSame([2, 2], SmsAiFlow::orderBy('id')->pluck('follow_ups')->all());
        $this->assertNotNull($waiting->fresh()->handed_at);
    }

    public function test_a_customer_who_answers_after_follow_up_1_starts_the_follow_ups_over(): void
    {
        $this->text('09170000001');
        $this->promos();
        $this->lastOrder();
        $this->brain->says('ready_to_order', [], 'picked', ['promo_number' => 1]);
        $this->reply('09170000001', 'order po');

        $this->travelTo(CarbonImmutable::parse('2026-11-20 12:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->reply('09170000001', '1 po');
        $this->assertSame([SmsAiFlow::CONFIRMING, 0], [$this->flow()->stage, $this->flow()->follow_ups]);

        // Next morning: follow-up 1 of the confirmation, not follow-up 2 of the promos.
        $this->travelTo(CarbonImmutable::parse('2026-11-21 09:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->assertSame('Hi Maria! confirm na po ba ito?', last($this->textsSent()));
    }

    public function test_the_confirmation_splits_the_landmark_and_gives_delivery_days_by_province(): void
    {
        $this->assertSame(['', 'inside easy drive driving compound 5 peso'], SmsAiOrderFlow::splitLandmark('LM: inside easy drive driving compound 5 peso '));
        $this->assertSame(['Purok Roxas', 'Barangay Hall'], SmsAiOrderFlow::splitLandmark('Purok Roxas (Barangay Hall)'));
        $this->assertSame(['123 Rizal St.', null], SmsAiOrderFlow::splitLandmark('123 Rizal St.'));

        $this->assertSame([3, 5], SmsAiOrderFlow::deliveryDays('Tabuc suba (jaro), Iloilo-city, Iloilo'));
        $this->assertSame([7, 10], SmsAiOrderFlow::deliveryDays('Patag, Cagayan-de-oro-city, Misamis-oriental'));
        $this->assertSame([7, 10], SmsAiOrderFlow::deliveryDays('Santo nino, Pagadian-city, Zamboanga-del-sur'));
        $this->assertSame([2, 3], SmsAiOrderFlow::deliveryDays('San Isidro, Antipolo, Rizal'));
        $this->assertSame([2, 3], SmsAiOrderFlow::deliveryDays('Poblacion, Makati-city, Metro-manila'));
        $this->assertSame([3, 5], SmsAiOrderFlow::deliveryDays(''));
    }

    public function test_with_no_promo_in_effect_the_ai_asks_if_it_is_the_same_as_the_last_order(): void
    {
        $this->text('09170000001');
        $this->lastOrder();
        $this->brain->says('ready_to_order', [], 'confirmed', []);

        $this->reply('09170000001', 'order po');
        $this->reply('09170000001', 'yes po same');

        $this->assertStringContainsString('Same po ba sa last order ninyo: 2 CanPro Guyabano?', $this->textsSent()[0]);
        $this->assertStringContainsString("Order: 2x CanPro Guyabano\nTotal Bill: Personal order assistant will call you to confirm total bill.", $this->textsSent()[1]);
        $this->assertSame(SmsAiFlow::CONFIRMING, $this->flow()->stage);
    }

    public function test_same_as_last_reads_a_bundle_in_pieces_and_orders_that_bundle_once(): void
    {
        $this->text('09170000001');
        $this->lastOrder([['product_id' => 'g1', 'variation_id' => 'g2', 'name' => '2-HERBAL DROPS', 'product' => 'GALLVEX HERBAL DROPS', 'quantity' => 1, 'price' => 800]]);
        $this->brain->says('ready_to_order', [], 'confirmed', [], 'confirmed', []);

        $this->reply('09170000001', 'order po');
        $this->assertStringContainsString('Same po ba sa last order ninyo: 2 GALLVEX HERBAL DROPS?', $this->textsSent()[0]);

        $this->reply('09170000001', 'opo same');
        $this->assertStringContainsString('Order: 2x GALLVEX HERBAL DROPS', $this->textsSent()[1]);

        $this->reply('09170000001', 'yes');
        $this->assertSame([['product_id' => 'g1', 'variation_id' => 'g2', 'name' => '2-HERBAL DROPS', 'quantity' => 1, 'price' => 800]], OrderDraft::sole()->data['items']);
    }

    public function test_pieces_not_in_a_promo_are_pancakes_bundle_of_that_many_at_its_price(): void
    {
        $this->text('09170000001');
        $this->promos();
        $this->lastOrder();
        $this->bundles();
        $this->brain->says('ready_to_order', [], 'picked', ['items' => [['product' => '', 'quantity' => 2]]], 'confirmed', []);

        $this->reply('09170000001', 'order po');
        $this->reply('09170000001', '2 bottle lng po');
        $this->assertStringContainsString("Order: 2x CanPro Guyabano\nTotal Bill: Php 799 (FREE SHIPPING)", $this->textsSent()[1]);

        $this->reply('09170000001', 'yes po');
        $draft = OrderDraft::sole();
        $this->assertSame([['product_id' => 'p1', 'variation_id' => 'v2', 'name' => '2 CanPro', 'quantity' => 1, 'price' => 799]], $draft->data['items']);
        $this->assertSame([0, 799], [$draft->data['discount'], $draft->codTotal()]);
    }

    public function test_pieces_with_no_bundle_of_that_many_go_as_said_and_the_cra_confirms_the_bill(): void
    {
        $this->text('09170000001');
        $this->lastOrder();
        $this->bundles(twoBox: false);
        $this->brain->says('ready_to_order', [], 'picked', ['items' => [['product' => '', 'quantity' => 2]]], 'confirmed', []);

        $this->reply('09170000001', 'order po');
        $this->reply('09170000001', '2 bottles po');
        $this->assertStringContainsString("Order: 2x CanPro Guyabano\nTotal Bill: Personal order assistant will call you to confirm total bill.", $this->textsSent()[1]);

        // The draft is 2 single boxes for the CRA to confirm on her call, never 2 of a bundle.
        $this->reply('09170000001', 'yes po');
        $this->assertSame([['product_id' => 'p1', 'variation_id' => 'v1', 'name' => '1 CanPro', 'quantity' => 2, 'price' => 499]], OrderDraft::sole()->data['items']);
    }

    public function test_a_clear_order_outside_the_promos_is_taken_at_the_products_srp(): void
    {
        $this->text('09170000001');
        $this->promos();
        $this->lastOrder();
        $this->brain->says('ready_to_order', [], 'picked', ['items' => [['product' => '', 'quantity' => 1]]]);

        $this->reply('09170000001', 'order po');
        $this->reply('09170000001', 'pde po 1 bottle lang');

        $this->assertStringContainsString("Order: 1x CanPro Guyabano\nTotal Bill: Personal order assistant will call you to confirm total bill.", $this->textsSent()[1]);
    }

    public function test_one_change_is_taken_and_the_next_goes_to_the_cra(): void
    {
        $this->text('09170000001');
        $this->promos();
        $this->lastOrder();
        $this->brain->says('ready_to_order', [], 'picked', ['promo_number' => 1], 'change', ['new_address' => 'Blk 5 Lot 2 Camella, Dasmariñas'], 'change', ['promo_number' => 2]);

        $this->reply('09170000001', 'order po');
        $this->reply('09170000001', '1 po');
        $this->reply('09170000001', 'iba na po address ko, Blk 5 Lot 2 Camella, Dasmariñas');
        $this->assertStringContainsString('Address: Blk 5 Lot 2 Camella, Dasmariñas', $this->textsSent()[2]);

        $this->reply('09170000001', 'ay promo 2 na lang po pala');

        $this->assertStringContainsString('may tatawag po sa inyo na personal order assistant', $this->textsSent()[3]);
        $this->assertSame([SmsAiFlow::HANDED_OVER, 'Changed the order again'], [$this->flow()->stage, $this->flow()->note]);
        $handed = SmsReply::latest('id')->first();
        $this->assertSame([SmsReply::YES, null], [$handed->kind, $handed->handled_at]);
        $this->assertTrue(SmsAiTakeover::has('9170000001'));
        $this->assertSame(0, OrderDraft::count());
    }

    public function test_a_reply_that_is_not_one_of_the_choices_goes_to_the_cra(): void
    {
        $this->text('09170000001');
        $this->promos();
        $this->brain->says('ready_to_order', [], 'unclear', []);

        $this->reply('09170000001', 'order po');
        $this->reply('09170000001', 'may 5 box po ba na mas mura?');

        $this->assertSame([SmsAiFlow::HANDED_OVER, 'Not one of the choices'], [$this->flow()->stage, $this->flow()->note]);
        $this->assertSame(SmsReply::YES, SmsReply::latest('id')->first()->kind);
    }

    public function test_a_no_is_asked_why_and_the_reason_is_saved_with_a_follow_up_in_7_days(): void
    {
        $this->text('09170000001');
        $this->brain->says('not_interested', [], 'reason', ['reason_category' => 'price']);

        $this->reply('09170000001', 'hindi na po muna');
        $this->assertStringContainsString('Pwede po malaman kung bakit hindi muna kayo o-order?', $this->textsSent()[0]);
        $first = SmsReply::sole();
        $this->assertSame([SmsReply::LATER, '2026-11-27'], [$first->kind, $first->follow_up_on->toDateString()]);
        $this->assertSame('no_answer', SmsDeclineReason::sole()->category);

        $this->reply('09170000001', 'medyo mahal po kasi ngayon, wala pa budget');

        $reason = SmsDeclineReason::sole();
        $this->assertSame(['price', 'medyo mahal po kasi ngayon, wala pa budget', $this->canPro->id], [$reason->category, $reason->reason, $reason->product_id]);
        // Thanked without the follow-up day, which is still set.
        $this->assertSame('Naiintindihan po namin, salamat sa pag-share! - Gina', $this->textsSent()[1]);
        $this->assertSame('2026-11-27', SmsReply::latest('id')->first()->follow_up_on->toDateString());
        $this->assertSame(SmsAiFlow::DONE, $this->flow()->stage);
    }

    public function test_a_plain_no_with_no_reason_is_asked_why(): void
    {
        $this->text('09170000001');
        $this->brain->says('not_interested', []);

        $this->reply('09170000001', 'Hindi na Ako mag order');

        $this->assertStringContainsString('Pwede po malaman kung bakit', $this->textsSent()[0]);
        $this->assertSame(SmsAiFlow::REASON_ASKED, $this->flow()->stage);
    }

    public function test_two_texts_sent_together_get_one_answer(): void
    {
        $text = $this->text('09170000001');
        $this->brain->says('not_interested', []);
        $together = fn (string $body) => SmsReply::create(['user_id' => $this->anna->id, 'restock_reminder_id' => $text->id, 'phone_key' => '9170000001',
            'phone_number' => '09170000001', 'body' => $body, 'kind' => SmsReply::OTHER, 'received_at' => now()]);
        $sorry = $together('Sorry po');
        $no = $together('Hindi na Ako mag order');

        // Both uploads answer at once, the first one first.
        app(SmsAiAgent::class)->answer($sorry);
        app(SmsAiAgent::class)->answer($no);

        $this->assertCount(1, $this->textsSent());
        $this->assertSame(1, SmsAiCall::count());
        $this->assertSame('Read together with their next text', $sorry->fresh()->ai_summary);
        $this->assertNotNull($no->fresh()->ai_read_at);
    }

    public function test_a_customer_who_will_text_us_is_followed_up_without_being_told_when(): void
    {
        $this->text('09170000001');
        $this->brain->says('later', ['will_text_us' => true]);

        $this->reply('09170000001', 'Mgttxt nlng Po Ako Inyo or sa messager nyo');

        $this->assertSame(['Okay Maria. Text ka lang kapag gusto mo na umo order. Paki save ng number na ito - Gina'], $this->textsSent());
        $reply = SmsReply::sole();
        $this->assertSame([SmsReply::LATER, '2026-11-27'], [$reply->kind, $reply->follow_up_on->toDateString()]);
    }

    public function test_a_customer_who_will_order_next_time_is_told_to_text_us_and_followed_up_without_being_told_when(): void
    {
        $this->text('09170000001');
        $this->brain->says('later', []);

        $this->reply('09170000001', 'mayron pa po next time na lang po ako mag oorder. salamat po.');

        $this->assertSame(['Salamat Maria. Text ka lang dito sa number na to kapag gusto mo na umorder. - Gina'], $this->textsSent());
        $reply = SmsReply::sole();
        $this->assertSame([SmsReply::LATER, '2026-11-27'], [$reply->kind, $reply->follow_up_on->toDateString()]);
    }

    public function test_a_product_question_or_feedback_goes_to_the_cra_with_no_text_from_the_ai(): void
    {
        $this->text('09170000001');
        $this->brain->says('needs_cra', ['summary' => 'Asks how to take it']);

        $this->reply('09170000001', 'ilang beses po iinumin sa isang araw?');

        $reply = SmsReply::sole();
        $this->assertSame([SmsReply::OTHER, null], [$reply->kind, $reply->handled_at]);
        $this->assertSame([], $this->textsSent());
        $this->assertSame([SmsAiFlow::HANDED_OVER, 'Asks how to take it'], [$this->flow()->stage, $this->flow()->note]);
        $this->assertTrue(SmsAiTakeover::has('9170000001'));
    }

    public function test_an_unclear_reply_goes_straight_to_the_cra_with_no_text(): void
    {
        $this->text('09170000001');
        $this->brain->says('unclear', []);

        $this->reply('09170000001', 'hmm sige');

        $this->assertSame([], $this->textsSent());
        $this->assertSame([SmsAiFlow::HANDED_OVER, 'Unclear'], [$this->flow()->stage, $this->flow()->note]);
        $this->assertTrue(SmsAiTakeover::has('9170000001'));
    }

    public function test_a_customer_asking_for_a_call_is_labelled_to_call_and_handed_to_the_cra(): void
    {
        $this->text('09170000001');
        $this->brain->says('wants_call', ['summary' => 'Asks for a call']);

        $this->reply('09170000001', 'Call po kayo pls');

        $this->assertSame(['Sige po Maria, may tatawag po sa inyo na personal order assistant para masagot ito. Salamat po!'], $this->textsSent());
        $this->assertSame('wants_call', SmsReply::sole()->ai_category);
        $this->assertSame('To Call', SmsAiAgent::labels()['wants_call']);
        $this->assertSame([SmsAiFlow::HANDED_OVER, 'To Call'], [$this->flow()->stage, $this->flow()->note]);
        $this->assertTrue(SmsAiTakeover::has('9170000001'));
    }

    public function test_a_kind_of_reply_switched_off_waits_for_the_cra_unanswered(): void
    {
        SmsAiSettings::setAuto(['ready_to_order', 'opt_out', 'unclear']);
        $this->text('09170000001');
        $this->brain->says('has_stock', []);

        $this->reply('09170000001', 'meron pa po ako');

        $reply = SmsReply::sole();
        $this->assertSame([SmsReply::OTHER, null, 'has_stock'], [$reply->kind, $reply->handled_at, $reply->ai_category]);
        $this->assertSame([], $this->textsSent());
    }

    public function test_an_opt_out_stops_every_text_still_to_go_and_is_saved_as_a_reason(): void
    {
        $this->text('09170000001');
        $waiting = $this->text('09170000001', RestockReminder::QUEUED, '2026-11-27');
        $this->brain->says('opt_out', []);

        $this->reply('09170000001', 'wag nyo na po ako i-text');

        $this->assertDatabaseHas('do_not_texts', ['phone_key' => '9170000001', 'reason' => 'Replied asking to stop (AI)']);
        $this->assertSame(RestockReminder::SKIPPED, $waiting->fresh()->status);
        $this->assertSame('opted_out', SmsDeclineReason::sole()->category);
    }

    public function test_a_reply_before_her_shift_waits_and_is_answered_when_it_starts(): void
    {
        $this->text('09170000001');
        $this->brain->says('has_stock', []);
        $this->travelTo(CarbonImmutable::parse('2026-11-20 05:30', 'Asia/Manila'));

        $this->reply('09170000001', 'Meron pa po ako');
        $this->assertSame([], $this->brain->contexts);

        $this->travelTo(CarbonImmutable::parse('2026-11-20 06:01', 'Asia/Manila'));
        $this->artisan('reminders:send');

        $this->assertCount(1, $this->brain->contexts);
        $this->assertNotNull(SmsReply::sole()->ai_read_at);
        // Still has stock: no reply, the follow-ups stay on schedule.
        $this->assertSame([], $this->textsSent());
        $this->assertSame(SmsReply::HAS_STOCK, SmsReply::sole()->kind);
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
        SmsAiCall::create(['model' => 'claude-haiku-5-5', 'cost_usd' => 10]);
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

    public function test_when_claude_fails_the_reply_goes_by_the_rules_and_is_not_retried(): void
    {
        $this->text('09170000001');
        $this->brain->fails = true;

        $this->reply('09170000001', 'Meron pa po ako');
        $this->artisan('reminders:send');

        $this->assertSame(SmsReply::HAS_STOCK, SmsReply::sole()->kind);
        $this->assertNotNull(SmsReply::sole()->ai_read_at);
        $this->assertSame(1, SmsAiCall::count());
    }

    public function test_follow_ups_go_out_from_6_am_to_10_pm_whatever_her_shift_with_a_gap_between_texts(): void
    {
        $first = $this->text('09170000001', RestockReminder::QUEUED);
        $second = $this->text('09170000002', RestockReminder::QUEUED);
        $third = $this->text('09170000003', RestockReminder::QUEUED);

        $this->artisan('reminders:send');
        $this->artisan('reminders:send');

        $this->assertNotNull($first->fresh()->handed_at);
        $this->assertNull($second->fresh()->handed_at);

        // After her shift (it ends at 3 PM) the AI still sends.
        $this->travelTo(CarbonImmutable::parse('2026-11-20 16:00', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->assertNotNull($second->fresh()->handed_at);

        // Not after 10 PM; again from 6 AM.
        $this->travelTo(CarbonImmutable::parse('2026-11-20 22:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->assertNull($third->fresh()->handed_at);

        $this->travelTo(CarbonImmutable::parse('2026-11-21 06:10', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->assertNotNull($third->fresh()->handed_at);
    }

    public function test_the_ai_sends_todays_follow_ups_first_and_leaves_old_carried_over_texts_to_the_cra(): void
    {
        $old = $this->text('09170000001', RestockReminder::PENDING, '2026-11-10');
        $yesterday = $this->text('09170000002', RestockReminder::PENDING, '2026-11-19');
        $followUp = $this->text('09170000003', RestockReminder::PENDING, '2026-11-20');
        $followUp->update(['kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1]);

        $this->artisan('reminders:send');

        $this->assertNotNull($followUp->fresh()->handed_at);
        $this->assertNull($yesterday->fresh()->handed_at);
        $this->assertSame(RestockReminder::QUEUED, $yesterday->fresh()->status);
        $this->assertSame(RestockReminder::PENDING, $old->fresh()->status);

        $this->travel(10)->minutes();
        $this->artisan('reminders:send');
        $this->travel(10)->minutes();
        $this->artisan('reminders:send');

        $this->assertNotNull($yesterday->fresh()->handed_at);
        $this->assertNull($old->fresh()->handed_at);
        $this->assertSame(RestockReminder::PENDING, $old->fresh()->status);
    }

    public function test_the_ai_sends_late_follow_ups_after_todays_instead_of_leaving_them_to_the_cra(): void
    {
        $late = $this->text('09170000001', RestockReminder::PENDING, '2026-11-08');
        $late->update(['kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1]);
        $todays = $this->text('09170000002', RestockReminder::PENDING, '2026-11-20');
        $todays->update(['kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1]);

        $this->artisan('reminders:send');
        $this->assertNotNull($todays->fresh()->handed_at);
        $this->assertSame(RestockReminder::QUEUED, $late->fresh()->status);

        $this->travel(10)->minutes();
        $this->artisan('reminders:send');
        $this->assertNotNull($late->fresh()->handed_at);
    }

    public function test_follow_ups_due_make_room_in_a_queue_full_of_list_texts(): void
    {
        $this->anna->forceFill(['sms_schedule' => ['daily_limit' => 2]])->save();
        $carried = $this->text('09170000001', RestockReminder::QUEUED, '2026-11-19');
        $today = $this->text('09170000002', RestockReminder::QUEUED);
        $followUp = $this->text('09170000003', RestockReminder::PENDING);
        $followUp->update(['kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1]);

        $this->artisan('reminders:send');

        // The follow-up goes out; yesterday's list text goes back to ticked for it, today's stays queued.
        $this->assertNotNull($followUp->fresh()->handed_at);
        $this->assertSame(RestockReminder::PENDING, $carried->fresh()->status);
        $this->assertSame(RestockReminder::QUEUED, $today->fresh()->status);
    }

    public function test_queued_texts_older_than_the_ai_sends_go_back_to_ticked_and_free_the_queue(): void
    {
        $this->anna->forceFill(['sms_schedule' => ['daily_limit' => 1]])->save();
        $old = $this->text('09170000001', RestockReminder::QUEUED, '2026-11-15');
        $today = $this->text('09170000002', RestockReminder::PENDING);

        $this->artisan('reminders:send');

        $this->assertSame(RestockReminder::PENDING, $old->fresh()->status);
        $this->assertNull($old->fresh()->queued_at);
        $this->assertNotNull($today->fresh()->handed_at);
    }

    public function test_the_ai_keeps_sending_through_the_shift_up_to_the_phones_daily_limit(): void
    {
        $this->anna->forceFill(['sms_schedule' => ['daily_limit' => 2]])->save();
        $texts = collect(['09170000001', '09170000002', '09170000003'])->map(fn (string $phone) => $this->text($phone, RestockReminder::QUEUED));

        foreach (range(1, 3) as $ignored) {
            $this->artisan('reminders:send');
            $this->travel(6)->minutes();
        }

        // Paced, 2 sent: the phone's daily limit, not a cap of its own.
        $this->assertSame(2, $texts->filter(fn (RestockReminder $text) => $text->fresh()->handed_at !== null)->count());
    }

    public function test_with_many_follow_ups_due_new_customers_still_get_half_the_days_texts(): void
    {
        $this->anna->forceFill(['sms_schedule' => ['daily_limit' => 4]])->save();
        $followUps = collect(range(1, 4))->map(function (int $n) {
            $text = $this->text('0917000001'.$n, RestockReminder::PENDING);
            $text->update(['kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1]);

            return $text;
        });
        $firstTexts = collect(range(1, 4))->map(fn (int $n) => $this->text('0917000002'.$n, RestockReminder::PENDING));

        foreach (range(1, 5) as $ignored) {
            $this->artisan('reminders:send');
            $this->travel(10)->minutes();
        }

        // The day's limit of 4: two follow-ups and two first texts, not four follow-ups.
        $handed = fn ($texts) => $texts->filter(fn (RestockReminder $text) => $text->fresh()->handed_at !== null)->count();
        $this->assertSame(2, $handed($followUps));
        $this->assertSame(2, $handed($firstTexts));
    }

    public function test_follow_ups_queued_past_their_half_go_back_to_ticked_for_new_customers(): void
    {
        $this->anna->forceFill(['sms_schedule' => ['daily_limit' => 4]])->save();
        $followUps = collect(range(1, 4))->map(function (int $n) {
            $text = $this->text('0917000001'.$n, RestockReminder::QUEUED);
            $text->update(['kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1]);

            return $text;
        });
        $firstTexts = collect(range(1, 4))->map(fn (int $n) => $this->text('0917000002'.$n, RestockReminder::PENDING));

        foreach (range(1, 5) as $ignored) {
            $this->artisan('reminders:send');
            $this->travel(10)->minutes();
        }

        // A queue already full of follow-ups still makes room: two of them wait for a later turn.
        $handed = fn ($texts) => $texts->filter(fn (RestockReminder $text) => $text->fresh()->handed_at !== null)->count();
        $this->assertSame(2, $handed($followUps));
        $this->assertSame(2, $handed($firstTexts));
        $this->assertSame(2, $followUps->filter(fn (RestockReminder $text) => $text->fresh()->status === RestockReminder::PENDING)->count());
    }

    public function test_follow_ups_use_the_whole_limit_when_no_new_customer_is_waiting(): void
    {
        $this->anna->forceFill(['sms_schedule' => ['daily_limit' => 3]])->save();
        $followUps = collect(range(1, 3))->map(function (int $n) {
            $text = $this->text('0917000001'.$n, RestockReminder::PENDING);
            $text->update(['kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1]);

            return $text;
        });

        foreach (range(1, 4) as $ignored) {
            $this->artisan('reminders:send');
            $this->travel(10)->minutes();
        }

        $this->assertSame(3, $followUps->filter(fn (RestockReminder $text) => $text->fresh()->handed_at !== null)->count());
    }

    public function test_the_answer_format_sent_to_claude_follows_the_structured_output_rules(): void
    {
        $this->text('09170000001');
        $this->reply('09170000001', 'order po');

        $problems = [];
        $check = function (array $node, string $path) use (&$check, &$problems): void {
            if (isset($node['type']) && ! is_string($node['type'])) {
                $problems[] = "{$path}: a list of types (use anyOf with null)";
            }
            foreach ($node['enum'] ?? [] as $value) {
                if (! is_string($value) || ($node['type'] ?? null) !== 'string') {
                    $problems[] = "{$path}: enum value ".var_export($value, true).' does not match the type';
                }
            }
            if (($node['type'] ?? null) === 'object') {
                if (($node['additionalProperties'] ?? null) !== false) {
                    $problems[] = "{$path}: objects need additionalProperties false";
                }
                if (array_diff(array_keys($node['properties'] ?? []), $node['required'] ?? []) !== []) {
                    $problems[] = "{$path}: every property must be required";
                }
            }
            foreach ($node['properties'] ?? [] as $name => $child) {
                $check($child, "{$path}.{$name}");
            }
            foreach ($node['anyOf'] ?? [] as $i => $child) {
                $check($child, "{$path}.anyOf[{$i}]");
            }
            if (isset($node['items'])) {
                $check($node['items'], "{$path}[]");
            }
        };
        $check($this->brain->schemas[0], 'schema');

        $this->assertSame([], $problems);
    }

    public function test_the_ai_stays_out_of_a_chat_whose_reply_the_cra_marked_handled(): void
    {
        $this->text('09170000001');
        SmsReply::create(['user_id' => $this->anna->id, 'phone_key' => '9170000001', 'phone_number' => '09170000001', 'body' => 'salamat po',
            'kind' => SmsReply::OTHER, 'received_at' => now()->subDays(2), 'handled_at' => now()->subDay(), 'handled_by' => $this->anna->id]);
        $this->brain->says('ready_to_order', []);

        $this->reply('09170000001', 'yes po');

        $this->assertSame([], $this->textsSent());
        $this->assertSame(0, SmsAiCall::count());
    }

    public function test_a_chat_the_cra_touched_says_she_answers_it_not_the_ai(): void
    {
        $text = $this->text('09170000001');
        $this->actingAs($this->anna)->get(route('sms-reminders.conversations.index', ['phone' => '9170000001', 'show' => 'all']))
            ->assertOk()->assertSee('AI is handling this chat');

        SmsMessage::create(['restock_reminder_id' => $text->id, 'phone_user_id' => $this->anna->id, 'sent_by' => $this->anna->id,
            'phone_number' => '09170000001', 'body' => 'Hello po', 'sent_at' => now()]);

        $this->get(route('sms-reminders.conversations.index', ['phone' => '9170000001', 'show' => 'all']))
            ->assertOk()->assertSee('The CRA answers this chat')->assertDontSee('AI is handling this chat')->assertDontSee('Hand back to AI');
    }

    public function test_an_admin_sets_each_cras_shift_and_ai_switch_in_settings(): void
    {
        $admin = User::create(['email' => 'admin@example.com', 'role_id' => Role::superAdmin()->id, 'is_active' => true]);

        $this->actingAs($this->anna)->put(route('settings.sms-reminders.shifts'), ['shifts' => [$this->anna->id => ['start' => '13:00', 'end' => '22:00']]])->assertForbidden();

        $this->actingAs($admin)->put(route('settings.sms-reminders.shifts'), ['shifts' => [$this->anna->id => ['start' => '22:00', 'end' => '13:00', 'ai' => 1]]])
            ->assertSessionHasErrors(['shifts' => "Anna's shift has to end after it starts."]);
        $this->assertSame('06:00', $this->anna->fresh()->shift_start);

        $this->put(route('settings.sms-reminders.shifts'), ['shifts' => [$this->anna->id => ['start' => '13:00', 'end' => '22:00', 'ai' => 0]]])->assertSessionHasNoErrors();
        $anna = $this->anna->fresh();
        $this->assertSame(['13:00', '22:00', false], [$anna->shift_start, $anna->shift_end, $anna->sms_ai_enabled]);
        $this->get(route('settings.sms-reminders.index'))->assertOk()->assertSee('CRA shifts');

        // Switched on: replies from now on only.
        $this->travel(1)->minutes();
        $this->put(route('settings.sms-reminders.shifts'), ['shifts' => [$this->anna->id => ['start' => '13:00', 'end' => '22:00', 'ai' => 1]]])->assertSessionHasNoErrors();
        $this->assertTrue($this->anna->fresh()->sms_ai_on_at->equalTo(now()->startOfSecond()));
    }

    public function test_replies_from_before_the_ai_was_switched_on_are_left_for_the_cra(): void
    {
        // The reply came in a minute before she switched the AI on.
        $this->anna->forceFill(['sms_ai_on_at' => now()->addMinute()])->save();
        $this->text('09170000001');
        $this->brain->says('unclear', []);
        $this->reply('09170000001', 'ok po');

        $this->travel(5)->minutes();
        $this->artisan('reminders:send');

        $this->assertNull(SmsReply::sole()->ai_read_at);
        $this->assertSame(0, SmsAiCall::count());
    }

    public function test_the_ai_stays_out_of_a_chat_the_cra_ever_typed_in(): void
    {
        $text = $this->text('09170000001');
        SmsMessage::create(['restock_reminder_id' => $text->id, 'phone_user_id' => $this->anna->id, 'sent_by' => $this->anna->id,
            'phone_number' => '09170000001', 'body' => 'Para makita ang result, consistent lang po.', 'sent_at' => now()->subDays(30)]);
        $this->brain->says('unclear', []);

        $this->reply('09170000001', 'ok po');

        $this->assertSame([], $this->textsSent());
        $this->assertNull(SmsReply::sole()->ai_read_at);
        $this->assertSame(0, SmsAiCall::count());
    }

    public function test_a_cra_sees_only_her_customers_reasons(): void
    {
        $mika = User::create(['email' => 'mika@example.com', 'display_name' => 'Mika', 'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true]);
        SmsDeclineReason::create(['phone_key' => '9170000001', 'user_id' => $this->anna->id, 'product_id' => $this->canPro->id, 'category' => 'price', 'reason' => 'medyo mahal po']);
        SmsDeclineReason::create(['phone_key' => '9170000002', 'user_id' => $mika->id, 'product_id' => $this->canPro->id, 'category' => 'switched', 'reason' => 'iba na po iniinom ko']);

        $this->actingAs($this->anna)->get(route('sms-reminders.reasons.index', ['cra' => $mika->id]))->assertOk()
            ->assertSee('medyo mahal po')->assertSee('Price / no budget')->assertDontSee('iba na po iniinom ko');
    }

    public function test_super_admins_and_cra_supervisors_open_the_simulation_and_cras_do_not(): void
    {
        $admin = User::create(['email' => 'admin@example.com', 'role_id' => Role::superAdmin()->id, 'is_active' => true]);
        $supervisor = User::create(['email' => 'lead@example.com', 'role_id' => Role::firstWhere('slug', Role::CRA_SUPERVISOR)->id, 'is_active' => true]);

        $this->actingAs($this->anna)->get(route('sms-reminders.simulation.index'))->assertForbidden();
        $this->actingAs($this->anna)->post(route('sms-reminders.simulation.message'), ['body' => 'order po'])->assertForbidden();
        $this->actingAs($supervisor)->get(route('sms-reminders.simulation.index'))->assertOk()->assertSee('New simulation');
        $this->actingAs($admin)->get(route('sms-reminders.simulation.index'))->assertOk()->assertSee('New simulation');
    }

    public function test_cra_team_leads_get_full_sms_and_ai_agent_access(): void
    {
        $teamLead = Role::create(['slug' => Role::CRA_TEAM_LEAD, 'name' => 'CRA Team Lead', 'permissions' => ['exclusive_leads.view', 'exclusive_leads.view_all']]);
        $oliver = User::create(['email' => 'oliver@example.com', 'display_name' => 'Oliver', 'role_id' => $teamLead->id, 'is_active' => true]);
        $shift = ['shifts' => [$this->anna->id => ['start' => '13:00', 'end' => '22:00', 'ai' => 1]]];

        $this->actingAs($oliver)->get(route('sms-reminders.simulation.index'))->assertForbidden();
        $this->actingAs($oliver)->put(route('settings.sms-reminders.shifts'), $shift)->assertForbidden();

        (require database_path('migrations/2026_12_08_191656_add_sms_ai_permissions_to_roles.php'))->up();
        $oliver->refresh()->load('role');

        $this->actingAs($oliver)->get(route('sms-reminders.simulation.index'))->assertOk()->assertSee('New simulation');
        $this->actingAs($oliver)->get(route('settings.sms-reminders.index'))->assertOk()->assertSee('AI follow-up agent')->assertSee('CRA shifts');
        $this->actingAs($oliver)->put(route('settings.sms-reminders.shifts'), $shift)->assertSessionHasNoErrors();
        $this->assertTrue($this->anna->fresh()->sms_ai_enabled);
        $this->assertSame(['exclusive_leads.view', 'exclusive_leads.view_all'], array_slice($teamLead->fresh()->permissions, 0, 2));
    }

    public function test_sms_reminders_settings_without_the_ai_permission_hide_and_refuse_the_ai_agent(): void
    {
        $role = Role::create(['slug' => 'sms-only', 'name' => 'SMS only', 'permissions' => ['sms_reminders.view', 'sms_reminders.manage']]);
        $user = User::create(['email' => 'sms@example.com', 'role_id' => $role->id, 'is_active' => true]);

        $this->actingAs($user)->get(route('settings.sms-reminders.index'))->assertOk()->assertSee('Restock texts')
            ->assertDontSee('AI follow-up agent')->assertDontSee('CRA shifts');
        $this->actingAs($user)->put(route('settings.sms-reminders.shifts'), ['shifts' => [$this->anna->id => ['start' => '13:00', 'end' => '22:00', 'ai' => 1]]])->assertForbidden();
        $this->actingAs($user)->put(route('settings.sms-reminders.ai'), ['exclusive' => 1, 'segmentation' => 0, 'monthly_limit_usd' => 4])->assertForbidden();
        $this->assertSame('06:00', $this->anna->fresh()->shift_start);
    }

    private function supervisor(): User
    {
        return User::create(['email' => 'lead@example.com', 'display_name' => 'Oliver', 'role_id' => Role::superAdmin()->id, 'is_active' => true]);
    }

    private function editFlow(User $by, array $data): void
    {
        $this->actingAs($by)->put(route('settings.sms-reminders.ai-flow.update'), $data)->assertSessionHasNoErrors()->assertRedirect();
    }

    public function test_flow_edits_wait_in_the_draft_and_the_ai_uses_them_once_published(): void
    {
        $oliver = $this->supervisor();
        $this->text('09170000001');
        $this->text('09170000002');
        $this->promos();
        $this->lastOrder();

        $this->editFlow($oliver, ['part' => 'format', 'title' => 'ORDER PO', 'delivery_label' => 'Darating', 'delivery_on' => 1, 'closing' => 'Reply YES po. - {cra_name}',
            'lines' => [
                ['key' => 'name', 'label' => 'Pangalan', 'on' => 1],
                ['key' => 'order', 'label' => 'Order', 'on' => 1],
                ['key' => 'landmark', 'label' => 'Landmark'],
                ['key' => 'total', 'label' => 'Total', 'on' => 1],
                ['key' => 'custom', 'label' => 'Payment', 'on' => 1, 'text' => 'Cash on delivery'],
            ],
            'texts' => ['total_promo' => 'P{amount} libre shipping', 'total_no_promo' => 'Tatawag po kami', 'delivery_days' => '{min} to {max} days']]);
        $this->editFlow($oliver, ['part' => 'areas', 'unknown_min' => 3, 'unknown_max' => 5, 'areas' => [
            ['key' => 'ncr_luzon', 'label' => 'NCR / Luzon', 'min' => 2, 'max' => 3],
            ['key' => '', 'label' => 'Rizal', 'min' => 1, 'max' => 2, 'provinces' => 'Rizal'],
        ]]);

        // Not live yet: the next customer still gets the published format.
        $this->brain->says('ready_to_order', [], 'picked', ['promo_number' => 1], 'ready_to_order', [], 'picked', ['promo_number' => 1]);
        $this->reply('09170000001', 'order po');
        $this->reply('09170000001', '1 po');
        $this->assertStringStartsWith('FINAL ORDER REQUEST', $this->textsSent()[1]);

        $this->get(route('settings.sms-reminders.ai-flow.index'))->assertOk()
            ->assertSee('Final order request: format changed')->assertSee('Delivery days: new area Rizal (1–2 days)');
        $this->post(route('settings.sms-reminders.ai-flow.publish'), ['note' => 'Shorter order request'])->assertRedirect()->assertSessionHas('status', 'Version 1 is live. The AI uses it from its next reply.');

        $this->reply('09170000002', 'order po');
        $this->reply('09170000002', '1 po');
        $this->assertSame("ORDER PO\n\nPangalan: Maria Santos\nOrder: 3x CanPro Guyabano (2 box + 1 free)\nTotal: P899 libre shipping\nPayment: Cash on delivery\n\nDarating: 1 to 2 days\n\nReply YES po. - Gina",
            $this->textsSent()[3]);
        $this->assertFalse(SmsAiFlowSettings::hasDraft());
        $this->assertSame([1, 'Shorter order request', $oliver->id], [SmsAiFlowVersion::sole()->number, SmsAiFlowVersion::sole()->note, SmsAiFlowVersion::sole()->user_id]);
    }

    public function test_a_quiet_path_can_lose_a_follow_up_and_end_in_a_follow_up_days_later(): void
    {
        $oliver = $this->supervisor();
        $this->editFlow($oliver, ['part' => 'quiet_delete', 'stage' => SmsAiFlow::OFFERED, 'index' => 1]);
        $this->editFlow($oliver, ['part' => 'quiet_text', 'stage' => SmsAiFlow::OFFERED, 'index' => 0, 'body' => 'Hi {first_name}, alin po?', 'wait' => 1, 'unit' => 'hours']);
        $this->editFlow($oliver, ['part' => 'quiet_end', 'end' => 'follow_up', 'end_days' => 5, 'end_note' => 'Quiet on the promos']);
        $this->post(route('settings.sms-reminders.ai-flow.publish'))->assertRedirect();

        $this->text('09170000001');
        $this->promos();
        $this->lastOrder();
        $this->brain->says('ready_to_order', []);
        $this->reply('09170000001', 'order po');

        $this->travelTo(CarbonImmutable::parse('2026-11-20 11:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->travelTo(CarbonImmutable::parse('2026-11-21 09:30', 'Asia/Manila'));
        $this->artisan('reminders:send');
        $this->assertSame(['Hi Maria, alin po?'], array_slice($this->textsSent(), 1));

        $this->travelTo(CarbonImmutable::parse('2026-11-21 21:00', 'Asia/Manila'));
        $this->artisan('reminders:follow-up');
        $reply = SmsReply::where('phone_key', '9170000001')->sole();
        $this->assertSame([SmsAiFlow::DONE, 'Quiet on the promos'], [$this->flow()->stage, $this->flow()->note]);
        $this->assertSame([SmsReply::LATER, '2026-11-26'], [$reply->kind, $reply->follow_up_on->toDateString()]);
        $this->assertFalse(SmsAiTakeover::has('9170000001'));
    }

    public function test_a_reply_kind_switched_off_in_the_flow_waits_for_the_cra(): void
    {
        $oliver = $this->supervisor();
        $this->editFlow($oliver, ['part' => 'replies', 'replies' => ['ready_to_order' => 1, 'picked' => 1, 'confirmed' => 1, 'change' => 1, 'not_interested' => 1, 'later' => 0]]);
        $this->post(route('settings.sms-reminders.ai-flow.publish'))->assertRedirect();
        $this->text('09170000001');
        $this->brain->says('later', []);

        $this->reply('09170000001', 'sa susunod na lang po');

        $this->assertSame([SmsReply::OTHER, null], [SmsReply::sole()->kind, SmsReply::sole()->handled_at]);
        $this->assertSame([], $this->textsSent());
    }

    public function test_a_promo_condition_sends_customers_of_an_area_to_same_as_last_order(): void
    {
        $oliver = $this->supervisor();
        $this->editFlow($oliver, ['part' => 'promo_rules', 'match' => 'all', 'rules' => [['field' => 'area', 'op' => 'is_not', 'value' => 'ncr_luzon']]]);
        $this->post(route('settings.sms-reminders.ai-flow.publish'))->assertRedirect();
        $this->text('09170000001');
        $this->promos();
        $this->lastOrder();
        $this->brain->says('ready_to_order', []);

        $this->reply('09170000001', 'order po');

        $this->assertStringContainsString('Same po ba sa last order ninyo', $this->textsSent()[0]);
        $this->assertSame(SmsAiFlow::ASKED_SAME, $this->flow()->stage);
    }

    public function test_restoring_a_version_puts_it_in_the_draft_and_simulation_follows_the_draft(): void
    {
        $oliver = $this->supervisor();
        $this->editFlow($oliver, ['part' => 'texts', 'texts' => ['same_as_last' => 'Version one: same po ba? {last_order}']]);
        $this->post(route('settings.sms-reminders.ai-flow.publish'))->assertRedirect();
        $this->editFlow($oliver, ['part' => 'texts', 'texts' => ['same_as_last' => 'Version two: same po ba?']]);
        $this->post(route('settings.sms-reminders.ai-flow.publish'))->assertRedirect();

        $this->post(route('settings.sms-reminders.ai-flow.restore', SmsAiFlowVersion::firstWhere('number', 1)))->assertRedirect()
            ->assertSessionHas('status', 'Version 1 is in the draft. Publish it to go live.');
        $this->assertSame('Version two: same po ba?', SmsAiFlowSettings::live()['texts']['same_as_last']);

        $this->brain->says('ready_to_order', []);
        $this->post(route('sms-reminders.simulation.start'), ['cra_id' => $this->anna->id, 'product_id' => $this->canPro->id, 'customer_name' => 'Liza Ramos', 'body' => 'Hi'])->assertRedirect();
        $this->post(route('sms-reminders.simulation.message'), ['body' => 'order po'])->assertRedirect();
        $this->get(route('sms-reminders.simulation.index'))->assertOk()->assertSee('Version one: same po ba?')->assertSee('follows the');
    }

    public function test_the_flow_editor_shows_the_canvas_and_rejects_bad_delivery_days(): void
    {
        $oliver = $this->supervisor();
        $this->actingAs($oliver)->get(route('settings.sms-reminders.ai-flow.index', ['step' => 'q.confirming.0']))->assertOk()
            ->assertSee('AI conversation flow')->assertSee('Hi {first_name}! confirm na po ba ito?', false)->assertSee('data-flow-node="qend.confirming"', false);

        // A follow-up added to the draft shows on the canvas before it's published.
        $this->editFlow($oliver, ['part' => 'quiet_add', 'stage' => SmsAiFlow::CONFIRMING]);
        $this->get(route('settings.sms-reminders.ai-flow.index'))->assertSee('data-flow-node="q.confirming.2"', false)
            ->assertSee('After the Final order request: 2 → 3 follow-ups');
        SmsAiFlowSettings::discardDraft();

        $this->put(route('settings.sms-reminders.ai-flow.update'), ['part' => 'areas', 'unknown_min' => 3, 'unknown_max' => 5,
            'areas' => [['key' => 'ncr_luzon', 'label' => 'NCR / Luzon', 'min' => 5, 'max' => 2]]])
            ->assertSessionHasErrors(['areas.0.max' => 'An area’s maximum days can’t be below its minimum.']);
        $this->put(route('settings.sms-reminders.ai-flow.update'), ['part' => 'areas', 'unknown_min' => 3, 'unknown_max' => 5,
            'areas' => [['key' => 'visayas', 'label' => 'Visayas', 'min' => 3, 'max' => 5]]])
            ->assertSessionHasErrors(['areas' => 'NCR / Luzon (every other province) can’t be removed.']);
        $this->assertFalse(SmsAiFlowSettings::hasDraft());
    }

    public function test_only_ai_managers_open_or_change_the_flow_editor(): void
    {
        $role = Role::create(['slug' => 'sms-only', 'name' => 'SMS only', 'permissions' => ['sms_reminders.view', 'sms_reminders.manage']]);
        $user = User::create(['email' => 'sms@example.com', 'role_id' => $role->id, 'is_active' => true]);

        $this->actingAs($user)->get(route('settings.sms-reminders.ai-flow.index'))->assertForbidden();
        $this->actingAs($user)->put(route('settings.sms-reminders.ai-flow.update'), ['part' => 'changes', 'changes' => 3])->assertForbidden();
        $this->assertFalse(SmsAiFlowSettings::hasDraft());
    }

    public function test_a_simulated_chat_runs_the_order_flow_and_sends_nothing(): void
    {
        $admin = User::create(['email' => 'admin@example.com', 'role_id' => Role::superAdmin()->id, 'is_active' => true]);
        $this->promos();
        $this->brain->says('ready_to_order', [], 'picked', ['promo_number' => 2]);
        $this->actingAs($admin);

        $this->post(route('sms-reminders.simulation.start'), ['cra_id' => $this->anna->id, 'product_id' => $this->canPro->id, 'customer_name' => 'Liza Ramos',
            'body' => 'Hi {first_name}, si {cra_name} po ito. Kumusta ang {product} mo?'])->assertRedirect();
        $this->post(route('sms-reminders.simulation.message'), ['body' => 'order po ulit'])->assertRedirect();
        $this->post(route('sms-reminders.simulation.message'), ['body' => '2 po'])->assertRedirect();

        $this->get(route('sms-reminders.simulation.index'))->assertOk()
            ->assertSee('Hi Liza, si Gina po ito. Kumusta ang CanPro Guyabano mo?')
            ->assertSee('AI sorted: Wants to order')
            ->assertSee('2) 3 box + 2 free - P1,399')
            ->assertSee('Order: 5x CanPro Guyabano (3 box + 2 free)')->assertSee('Total Bill: Php 1,399 (FREE SHIPPING)');
        $this->assertSame([], $this->textsSent());
        $this->assertSame(0, SmsAiFlow::count());
        $this->assertSame(2, SmsAiCall::where('simulated', true)->count());
    }
}

/**
 * Claude stand-in: answers each call with the next reading queued by says() (else needs_cra), records what it was
 * given, or fails.
 */
class FakeSmsBrain implements SmsAiBrain
{
    /** @var list<array<string, mixed>> */
    public array $queue = [];

    public bool $fails = false;

    /** @var list<string> */
    public array $contexts = [];

    /** @var list<array<string, mixed>> */
    public array $schemas = [];

    /**
     * Readings for the next calls, in order: says('picked', ['promo_number' => 1], 'confirmed', []).
     */
    public function says(string|array ...$pairs): void
    {
        foreach (array_chunk($pairs, 2) as [$category, $fields]) {
            $this->queue[] = ['category' => $category, 'summary' => $fields['summary'] ?? '', 'promo_number' => null, 'same_as_last' => false, 'items' => [],
                'new_address' => null, 'follow_up_on' => null, 'reason_category' => null, 'will_text_us' => false, ...$fields];
        }
    }

    public function decide(string $system, string $context, array $schema): array
    {
        $this->contexts[] = $context;
        $this->schemas[] = $schema;

        if ($this->fails) {
            throw new RuntimeException('Claude is unreachable.');
        }

        $decision = array_shift($this->queue) ?? ['category' => 'needs_cra', 'summary' => ''];

        return ['decision' => $decision, 'model' => 'claude-haiku-5-5', 'input_tokens' => 1000, 'output_tokens' => 100];
    }
}
