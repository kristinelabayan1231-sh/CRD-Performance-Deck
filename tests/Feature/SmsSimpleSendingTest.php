<?php

namespace Tests\Feature;

use App\Models\DoNotText;
use App\Models\Product;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SmsAiFlow;
use App\Models\SmsAiTakeover;
use App\Models\SmsReply;
use App\Models\SmsReservation;
use App\Models\SmsSurvey;
use App\Models\User;
use App\Services\PancakeBundles;
use App\Services\RestockReminders;
use App\Services\SmsAiBrain;
use App\Support\SmsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * SMS made simple (Dec 2026): follow-ups off, each phone sends first texts (40 most likely to reorder, 10 backlog) and
 * reserve texts; "ok" replies close quietly; feedback waits for the Sunday survey (5 questions in two texts).
 */
class SmsSimpleSendingTest extends TestCase
{
    use RefreshDatabase;

    private User $anna;

    private Product $canPro;

    /** @var list<array<string, mixed>> what Claude reads the next replies as */
    private array $readings = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00', 'Asia/Manila'));
        config(['services.anthropic.key' => 'test-key']);
        Setting::put(SmsSettings::ENABLED, '1');
        Http::fake(['trigger.macrodroid.com/*' => Http::response('ok')]);
        $readings = &$this->readings;
        $this->app->instance(SmsAiBrain::class, new class($readings) implements SmsAiBrain
        {
            public function __construct(private array &$readings) {}

            public function decide(string $system, string $context, array $schema): array
            {
                $decision = array_shift($this->readings) ?? ['category' => 'needs_cra'];

                return ['decision' => ['summary' => '', 'promo_number' => null, 'same_as_last' => false, 'items' => [], 'new_address' => null,
                    'follow_up_on' => null, 'reason_category' => null, 'will_text_us' => false, ...$decision], 'model' => 'claude-haiku-5-5', 'input_tokens' => 1000, 'output_tokens' => 100];
            }
        });
        $this->mock(PancakeBundles::class, fn (MockInterface $mock) => $mock->shouldReceive('forProduct')->andReturn([]));

        $this->canPro = Product::create(['name' => 'CanPro Guyabano', 'keywords' => 'CanPro', 'consumption_days' => 30, 'srp' => 499]);
        $this->anna = User::create(['email' => 'anna@example.com', 'display_name' => 'Anna', 'sms_name' => 'Gina', 'role_id' => Role::firstWhere('slug', Role::CRA)->id,
            'is_active' => true, 'exclusive_from' => '2026-11-01', 'sms_ai_enabled' => true, 'shift_start' => '06:00', 'shift_end' => '15:00']);
        $this->anna->forceFill(['call_webhook_url' => 'https://trigger.macrodroid.com/device-1/call', 'sms_confirmed_at' => now(), 'sms_marked_ready_by' => $this->anna->id, 'sms_ai_on_at' => now()->subDay()])->save();
    }

    private function text(string $phone, string $status = RestockReminder::SENT, string $remindOn = '2026-11-20'): RestockReminder
    {
        return RestockReminder::create([
            'phone_key' => substr($phone, -10), 'phone_number' => $phone, 'customer_name' => 'Maria Santos', 'product_id' => $this->canPro->id,
            'products' => 'CanPro Guyabano', 'customer_type' => 'repeat', 'run_out_on' => '2026-11-27', 'remind_on' => $remindOn, 'kind' => RestockReminder::REMINDER,
            'follow_up_number' => 0, 'user_id' => $this->anna->id, 'status' => $status, 'message' => 'Hi Maria! Malapit na maubos ang CanPro Guyabano mo.',
            'sent_at' => $status === RestockReminder::SENT ? now()->subHour() : null,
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

    /**
     * @param  list<int>  $ids
     */
    private function queuedOf(array $ids): int
    {
        return RestockReminder::whereIn('id', $ids)->where('status', RestockReminder::QUEUED)->count();
    }

    public function test_a_phone_queues_40_current_list_texts_and_10_from_the_backlog(): void
    {
        $current = collect(range(1, 45))->map(fn (int $n) => $this->text('0917'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), RestockReminder::PENDING)->id)->all();
        $backlog = collect(range(1, 15))->map(fn (int $n) => $this->text('0918'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), RestockReminder::PENDING, '2026-11-10')->id)->all();

        $queued = app(RestockReminders::class)->queueFor($this->anna, 50);

        $this->assertSame([50, 40, 10], [$queued, $this->queuedOf($current), $this->queuedOf($backlog)]);
    }

    public function test_the_backlog_fills_the_rest_when_fewer_than_40_are_on_the_current_list(): void
    {
        $current = collect(range(1, 5))->map(fn (int $n) => $this->text('0917'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), RestockReminder::PENDING)->id)->all();
        $backlog = collect(range(1, 60))->map(fn (int $n) => $this->text('0918'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), RestockReminder::PENDING, '2026-11-10')->id)->all();

        app(RestockReminders::class)->queueFor($this->anna, 50);

        $this->assertSame([5, 45], [$this->queuedOf($current), $this->queuedOf($backlog)]);
    }

    private function sentOn(string $phone, string $day, int $recycleNumber = 0): RestockReminder
    {
        $text = $this->text($phone, RestockReminder::SENT, $day);
        $text->forceFill(['sent_at' => CarbonImmutable::parse($day.' 10:00', 'Asia/Manila'), 'recycle_number' => $recycleNumber])->save();

        return $text;
    }

    public function test_a_customer_with_no_reply_or_reorder_7_days_after_the_text_goes_back_to_the_backlog(): void
    {
        $quiet = $this->sentOn('09170000001', '2026-11-13');
        $replied = $this->sentOn('09170000002', '2026-11-13');
        SmsReply::create(['user_id' => $this->anna->id, 'phone_key' => '9170000002', 'phone_number' => '09170000002', 'body' => 'ok po',
            'kind' => SmsReply::OTHER, 'received_at' => CarbonImmutable::parse('2026-11-14 09:00', 'Asia/Manila')]);
        $this->sentOn('09170000003', '2026-11-13')->update(['reordered_at' => CarbonImmutable::parse('2026-11-15 09:00', 'Asia/Manila')]);
        $this->sentOn('09170000004', '2026-11-13');
        DoNotText::create(['phone_key' => '9170000004', 'reason' => 'STOP']);
        $this->sentOn('09170000005', '2026-11-12');

        $result = app(RestockReminders::class)->recycleUnordered(CarbonImmutable::parse('2026-11-20'));

        $back = RestockReminder::whereNotNull('recycled_from_id')->get();
        $this->assertSame(['recycled' => 1, 'checked' => 4], $result);
        $this->assertSame([$quiet->id], $back->pluck('recycled_from_id')->all());
        $this->assertSame([RestockReminder::PENDING, '2026-11-20', 1, $this->anna->id],
            [$back[0]->status, $back[0]->remind_on->toDateString(), $back[0]->recycle_number, $back[0]->user_id]);
        $this->assertSame('Backlog', $back[0]->why()[0]);
    }

    public function test_a_customer_whose_last_text_was_a_follow_up_goes_back_7_days_after_the_follow_up(): void
    {
        $this->sentOn('09170000001', '2026-11-10')->update(['lead_ids' => [11, 12]]);
        $followUp = $this->sentOn('09170000001', '2026-11-13');
        $followUp->update(['kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1]);

        app(RestockReminders::class)->recycleUnordered(CarbonImmutable::parse('2026-11-17'));
        app(RestockReminders::class)->recycleUnordered(CarbonImmutable::parse('2026-11-20'));

        $back = RestockReminder::whereNotNull('recycled_from_id')->get();
        $this->assertSame([[$followUp->id, RestockReminder::REMINDER, '2026-11-20', [11, 12]]],
            $back->map(fn (RestockReminder $text) => [$text->recycled_from_id, $text->kind, $text->remind_on->toDateString(), $text->lead_ids])->all());
    }

    public function test_a_customer_goes_back_again_30_days_after_a_backlog_text_and_at_most_twice(): void
    {
        $once = $this->sentOn('09170000001', '2026-10-21', recycleNumber: 1);
        $this->sentOn('09170000002', '2026-10-21', recycleNumber: 2);
        $this->sentOn('09170000003', '2026-11-13', recycleNumber: 1);

        app(RestockReminders::class)->recycleUnordered(CarbonImmutable::parse('2026-11-20'));

        $back = RestockReminder::whereDate('remind_on', '2026-11-20')->get();
        $this->assertSame([[$once->id, 2]], $back->map(fn (RestockReminder $text) => [$text->recycled_from_id, $text->recycle_number])->all());
    }

    public function test_recycle_only_for_a_past_day_puts_that_days_quiet_customers_back_and_schedules_nothing_else(): void
    {
        $quiet = $this->sentOn('09170000001', '2026-11-12');
        $today = $this->sentOn('09170000002', '2026-11-20');

        $this->artisan('reminders:follow-up', ['--date' => '2026-11-19', '--recycle-only' => true])->assertSuccessful();

        $this->assertSame([$quiet->id], RestockReminder::whereNotNull('recycled_from_id')->pluck('recycled_from_id')->all());
        $this->assertNull($today->fresh()->no_response_at);
    }

    public function test_customers_back_in_the_backlog_come_after_the_never_texted_ones_and_never_take_the_current_lists_room(): void
    {
        $current = collect(range(1, 45))->map(fn (int $n) => $this->text('0917'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), RestockReminder::PENDING)->id)->all();
        $never = collect(range(1, 6))->map(fn (int $n) => $this->text('0918'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), RestockReminder::PENDING, '2026-11-10')->id)->all();
        $back = collect(range(1, 10))->map(function (int $n) {
            $text = $this->text('0919'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), RestockReminder::PENDING);
            $text->update(['recycled_from_id' => $this->sentOn('0916'.str_pad((string) $n, 7, '0', STR_PAD_LEFT), '2026-11-13')->id, 'recycle_number' => 1]);

            return $text->id;
        })->all();

        app(RestockReminders::class)->queueFor($this->anna, 50);

        $this->assertSame([40, 6, 4], [$this->queuedOf($current), $this->queuedOf($never), $this->queuedOf($back)]);
    }

    public function test_follow_ups_never_queue_but_a_reserve_text_does_and_on_sunday_only_reserve_texts_go_out(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00', 'Asia/Manila'));
        $listText = $this->text('09170000001', RestockReminder::PENDING, '2026-11-22');
        $followUp = $this->text('09170000002', RestockReminder::QUEUED, '2026-11-22');
        $followUp->update(['kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1]);
        $reserve = $this->text('09170000003', RestockReminder::PENDING, '2026-11-22');
        $reservation = SmsReservation::create(['phone_key' => '9170000003', 'user_id' => $this->anna->id, 'reserved_by' => $this->anna->id, 'process_on' => '2026-11-22']);
        $reserve->update(['kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1, 'sms_reservation_id' => $reservation->id]);

        app(RestockReminders::class)->queueFor($this->anna, 50);

        $this->assertSame([RestockReminder::PENDING, RestockReminder::PENDING, RestockReminder::QUEUED],
            [$listText->fresh()->status, $followUp->fresh()->status, $reserve->fresh()->status]);
    }

    public function test_with_follow_ups_off_a_texted_customer_goes_to_no_response_that_night_and_none_can_be_scheduled(): void
    {
        $text = $this->text('09170000001');

        app(RestockReminders::class)->scheduleFollowUps(CarbonImmutable::parse('2026-11-20'));

        $this->assertNotNull($text->fresh()->no_response_at);
        $this->assertSame(0, RestockReminder::where('kind', RestockReminder::FOLLOW_UP)->count());
        $this->actingAs($this->anna)->post(route('sms-reminders.follow-ups.store', '9170000001'), ['day' => '2026-11-23'])
            ->assertSessionHasErrors(['day' => 'Follow-ups are off: only first texts, promos and reserve texts go out.']);
        $this->assertSame(0, RestockReminder::where('kind', RestockReminder::FOLLOW_UP)->count());
    }

    public function test_the_cancel_command_cancels_waiting_follow_ups_and_keeps_reserve_texts(): void
    {
        $followUp = $this->text('09170000001', RestockReminder::PENDING, '2026-11-25');
        $followUp->update(['kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1]);
        $reserve = $this->text('09170000002', RestockReminder::PENDING, '2026-11-25');
        $reservation = SmsReservation::create(['phone_key' => '9170000002', 'user_id' => $this->anna->id, 'reserved_by' => $this->anna->id, 'process_on' => '2026-11-25']);
        $reserve->update(['kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1, 'sms_reservation_id' => $reservation->id]);

        $this->artisan('reminders:cancel-follow-ups')->assertSuccessful();
        $this->assertSame(RestockReminder::PENDING, $followUp->fresh()->status);

        $this->artisan('reminders:cancel-follow-ups', ['--apply' => true])->assertSuccessful();
        $this->assertSame([RestockReminder::SKIPPED, RestockReminder::PENDING], [$followUp->fresh()->status, $reserve->fresh()->status]);
    }

    public function test_an_ok_after_a_no_is_closed_with_no_text_and_no_label(): void
    {
        $this->text('09170000001');
        $this->readings = [['category' => 'acknowledged']];

        $this->reply('09170000001', 'ok');

        $reply = SmsReply::sole();
        $this->assertSame([], $this->textsSent());
        $this->assertNotNull($reply->handled_at);
        $this->assertFalse(SmsAiTakeover::where('phone_key', '9170000001')->exists());
        $this->actingAs($this->anna)->get(route('sms-reminders.conversations.index', ['phone' => '9170000001']))->assertOk()->assertDontSee('AI sorted: Acknowledged');
    }

    public function test_feedback_waits_for_sunday_then_the_survey_asks_5_questions_in_two_texts_and_oo_to_a_call_goes_to_the_cra(): void
    {
        $this->text('09170000001');
        $this->readings = [['category' => 'feedback', 'summary' => 'Says it has no effect']];

        $this->reply('09170000001', 'walang bisa product nyo');

        $this->assertSame([], $this->textsSent());
        $survey = SmsSurvey::sole();
        $this->assertSame(SmsSurvey::WAITING, $survey->status);

        // Saturday: nothing goes out.
        $this->travelTo(CarbonImmutable::parse('2026-11-21 10:00', 'Asia/Manila'));
        $this->artisan('reminders:surveys');
        $this->assertSame([], $this->textsSent());

        $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00', 'Asia/Manila'));
        $this->artisan('reminders:surveys');
        $this->assertStringStartsWith('Hi Maria, pasensya na po sa naging experience mo sa CanPro Guyabano.', $this->textsSent()[0]);
        $this->assertStringEndsWith('- Gina', $this->textsSent()[0]);
        $this->assertSame(SmsSurvey::FIRST_SENT, $survey->fresh()->status);

        // Only the rating: asked once for the missing answer, then "mga 2 weeks" answers it.
        $this->travel(5)->minutes();
        $this->reply('09170000001', '2 po');
        $this->assertSame('Salamat po! Pakisagot lang po ang tanong 2. - Gina', $this->textsSent()[1]);
        $this->travel(5)->minutes();
        $this->reply('09170000001', 'mga 2 weeks na');
        $this->assertStringStartsWith('Salamat po, Maria! 3 huling tanong na lang po:', $this->textsSent()[2]);

        // A later day still finishes it.
        $this->travelTo(CarbonImmutable::parse('2026-11-23 11:00', 'Asia/Manila'));
        $this->reply('09170000001', 'oo, wala, sige');

        $survey->refresh();
        $this->assertSame([SmsSurvey::DONE, 2, 'B', true, false, true], [$survey->status, $survey->rating, $survey->weeks, $survey->followed_use, $survey->noticed_change, $survey->wants_call]);
        $this->assertSame('Salamat po sa oras mo, Maria! Malaking tulong ito sa amin. Tatawagan ka ni Gina sa lalong madaling panahon.', $this->textsSent()[3]);
        $last = SmsReply::latest('id')->first();
        $this->assertSame(['wants_call', null], [$last->ai_category, $last->handled_at]);
        $this->assertSame(SmsAiFlow::HANDED_OVER, SmsAiFlow::latest('id')->first()->stage);
        $this->assertTrue(SmsAiTakeover::where('phone_key', '9170000001')->exists());
    }

    public function test_each_phone_starts_at_most_5_surveys_a_sunday_oldest_first(): void
    {
        foreach (range(1, 6) as $n) {
            $text = $this->text('0917000000'.$n);
            SmsSurvey::create(['phone_key' => $text->phone_key, 'phone_number' => $text->phone_number, 'user_id' => $this->anna->id,
                'restock_reminder_id' => $text->id, 'product_id' => $this->canPro->id, 'status' => SmsSurvey::WAITING]);
        }
        $this->travelTo(CarbonImmutable::parse('2026-11-22 10:00', 'Asia/Manila'));

        foreach (range(1, 7) as $ignored) {
            $this->artisan('reminders:surveys');
            $this->travel(10)->minutes();
        }

        $this->assertSame(5, SmsSurvey::where('status', SmsSurvey::FIRST_SENT)->count());
        $this->assertSame('9170000006', SmsSurvey::where('status', SmsSurvey::WAITING)->sole()->phone_key);
    }

    public function test_stop_cancels_the_survey_and_an_unanswered_one_closes_after_7_days_keeping_its_answers(): void
    {
        $first = $this->text('09170000001');
        $second = $this->text('09170000002');
        $stopped = SmsSurvey::create(['phone_key' => '9170000001', 'phone_number' => '09170000001', 'user_id' => $this->anna->id,
            'restock_reminder_id' => $first->id, 'status' => SmsSurvey::FIRST_SENT, 'first_sent_at' => now()]);
        $quiet = SmsSurvey::create(['phone_key' => '9170000002', 'phone_number' => '09170000002', 'user_id' => $this->anna->id,
            'restock_reminder_id' => $second->id, 'status' => SmsSurvey::SECOND_SENT, 'rating' => 3, 'weeks' => 'C', 'first_sent_at' => now(), 'second_sent_at' => now()]);

        $this->reply('09170000001', 'STOP');
        $this->assertSame(SmsSurvey::CANCELLED, $stopped->fresh()->status);
        $this->assertTrue(DoNotText::has('9170000001'));

        $this->travel(8)->days();
        $this->artisan('reminders:surveys');
        $this->assertSame([SmsSurvey::NO_ANSWER, 3, 'C'], [$quiet->fresh()->status, $quiet->fresh()->rating, $quiet->fresh()->weeks]);
    }
}
