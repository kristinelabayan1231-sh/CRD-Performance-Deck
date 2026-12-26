<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SmsReply;
use App\Models\SmsReservation;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Services\RestockReminders;
use App\Support\SmsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Reserve: a customer who will order on a later day waits in Ready to order, their automatic follow-ups stop, and on the
 * day picked a reserve text asks them to reply YES; an order, Not interested or Cancel reservation closes it.
 */
class SmsReservationsTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = '9170000102';

    private User $regina;

    private User $lhea;

    private RestockReminder $text;

    protected function setUp(): void
    {
        parent::setUp();

        // These cover the follow-ups (sms_reminders.follow_ups, off by default): SmsSimpleSendingTest covers sending without them.
        config(['sms_reminders.follow_ups' => true]);

        $this->travelTo(CarbonImmutable::parse('2026-12-14 10:00', 'Asia/Manila'));
        Http::fake(fn () => Http::response(['data' => [], 'total_pages' => 1]));
        Setting::put(SmsSettings::ENABLED, '1');
        $this->regina = $this->cra('Regina');
        $this->lhea = $this->cra('Lhea');
        $this->text = RestockReminder::create(['phone_key' => self::KEY, 'phone_number' => '09170000102', 'customer_name' => 'Maricel Dizon', 'products' => 'Ginseng Coffee',
            'customer_type' => 'repeat', 'run_out_on' => '2026-12-15', 'remind_on' => '2026-12-12', 'kind' => RestockReminder::REMINDER, 'follow_up_number' => 0,
            'user_id' => $this->regina->id, 'status' => RestockReminder::SENT, 'sent_at' => now()->subDays(2), 'message' => 'Hi Maricel!']);
        SmsReply::create(['user_id' => $this->regina->id, 'restock_reminder_id' => $this->text->id, 'phone_key' => self::KEY, 'phone_number' => '09170000102',
            'body' => 'Sa 18 pa po ako makakabayad, pa-reserve na lang po', 'kind' => SmsReply::OTHER, 'received_at' => now()->subHour()]);
    }

    private function cra(string $name): User
    {
        return User::create(['email' => strtolower($name).'@example.com', 'display_name' => $name, 'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true]);
    }

    private function reserve(string $day, ?string $note = null, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->regina)->post(route('sms-reminders.reservations.store', self::KEY), ['day' => $day, 'note' => $note]);
    }

    public function test_reserving_holds_the_customer_in_ready_to_order_and_moves_their_follow_ups_to_a_reserve_text_on_the_day(): void
    {
        $automatic = RestockReminder::create([...$this->text->only(['phone_key', 'phone_number', 'customer_name', 'products', 'customer_type', 'run_out_on', 'user_id']),
            'remind_on' => '2026-12-15', 'kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1, 'status' => RestockReminder::PENDING]);
        $lead = Lead::create(['order_id' => 'L1', 'customer_name' => 'Maricel Dizon', 'phone_number' => '09170000102', 'product_name' => 'Ginseng Coffee', 'qty' => 1,
            'delivered_date' => '2026-11-01', 'consumption_days' => 30, 'est_out_of_stock_date' => '2026-12-01', 'lead_type' => Lead::TYPE_CRD,
            'assigned_to' => $this->regina->id, 'listed_on' => '2026-12-12']);

        $this->reserve('2026-12-18', 'After sahod, 2 boxes')->assertSessionHasNoErrors()->assertSessionHas('status');

        $this->assertSame(RestockReminder::SKIPPED, $automatic->fresh()->status);
        $this->assertSame('Reserved for Dec 18', $automatic->fresh()->error);
        $reserveText = RestockReminder::whereNotNull('sms_reservation_id')->sole();
        $this->assertSame('2026-12-18', $reserveText->remind_on->toDateString());
        $this->assertSame(RestockReminder::PENDING, $reserveText->status);
        $this->assertSame('Hi Maricel! Nag-pa-reserve ka ng order sa Ginseng Coffee noong Dec 14. Reply YES para ma-process ng personal order assistant ang order mo at matawagan ka. Salamat! - Regina Reply STOP to opt out.',
            app(RestockReminders::class)->messageFor($reserveText));
        $this->assertSame('reserve', $lead->fresh()->repeat_purchase);
        $this->assertNotNull(SmsReply::sole()->handled_at);

        $this->get(route('sms-reminders.ready.index'))->assertOk()
            ->assertSeeInOrder(['Reserved · upcoming', 'Maricel Dizon', 'Dec 18', 'After sahod, 2 boxes'])
            ->assertSee('Reserved for Fri, Dec 18');
    }

    public function test_the_reserve_text_uses_the_cras_reserve_template(): void
    {
        SmsTemplate::create(['user_id' => $this->regina->id, 'name' => 'Reserve', 'purpose' => SmsTemplate::RESERVE, 'is_active' => true,
            'body' => '{first_name}, ngayon na po ang reserve mo noong {reserved_on}. Reply YES. STOP to opt out']);
        $this->reserve('2026-12-18');

        $this->assertSame('Maricel, ngayon na po ang reserve mo noong Dec 14. Reply YES. STOP to opt out',
            app(RestockReminders::class)->messageFor(RestockReminder::whereNotNull('sms_reservation_id')->sole()));
    }

    public function test_the_day_must_be_from_tomorrow_up_to_30_days_ahead_and_only_the_customers_cra_may_reserve(): void
    {
        $this->reserve('2026-12-14')->assertSessionHasErrors('day');
        $this->reserve('2027-01-14')->assertSessionHasErrors('day');
        $this->reserve('2026-12-18', as: $this->lhea)->assertForbidden();
        $this->assertSame(0, SmsReservation::count());
    }

    public function test_on_and_after_the_day_they_move_to_process_today_and_the_cra_is_reminded(): void
    {
        $this->reserve('2026-12-16');
        $this->travelTo(CarbonImmutable::parse('2026-12-18 09:00', 'Asia/Manila'));

        $this->get(route('sms-reminders.ready.index'))->assertOk()
            ->assertSeeInOrder(['Process today · reserved', 'Maricel Dizon', '2 days late']);
        $this->getJson(route('sms-reminders.reorder-alerts'))->assertOk()
            ->assertJsonPath('reserved.count', 1)->assertJsonPath('reserved.lines.0', 'Maricel Dizon · Ginseng Coffee');
    }

    public function test_changing_the_day_moves_the_reserve_text(): void
    {
        $this->reserve('2026-12-18');
        $this->reserve('2026-12-21')->assertSessionHasNoErrors();

        $this->assertSame(1, SmsReservation::count());
        $this->assertSame('2026-12-21', RestockReminder::whereNotNull('sms_reservation_id')->where('status', RestockReminder::PENDING)->sole()->remind_on->toDateString());
    }

    public function test_an_order_since_reserving_takes_them_off_ready_to_order_and_the_nightly_check_closes_it(): void
    {
        $this->reserve('2026-12-18');
        PancakeOrder::create(['pancake_order_id' => 'P-9', 'ordered_on' => '2026-12-15', 'ordered_at' => '2026-12-15 02:00:00', 'phone_key' => self::KEY, 'status' => 1, 'total_price' => 590]);

        $this->get(route('sms-reminders.ready.index'))->assertOk()->assertDontSee('Reserved · upcoming');
        $this->artisan('reminders:follow-up')->assertSuccessful();
        $this->assertSame(SmsReservation::ORDERED, SmsReservation::sole()->closed_reason);
    }

    public function test_cancel_or_not_interested_closes_the_reservation_and_its_reserve_text(): void
    {
        $this->reserve('2026-12-18');
        $this->delete(route('sms-reminders.reservations.destroy', SmsReservation::sole()))->assertRedirect();

        $this->assertSame(SmsReservation::CANCELLED, SmsReservation::sole()->closed_reason);
        $this->assertSame(RestockReminder::SKIPPED, RestockReminder::whereNotNull('sms_reservation_id')->sole()->status);

        $this->reserve('2026-12-19');
        $this->post(route('sms-reminders.ready.not-interested', self::KEY), ['reason' => 'price'])->assertRedirect();
        $this->assertSame(SmsReservation::NOT_INTERESTED, SmsReservation::latest('id')->first()->closed_reason);
        $this->assertSame(0, RestockReminder::whereNotNull('sms_reservation_id')->whereIn('status', [RestockReminder::PENDING, RestockReminder::QUEUED])->count());
    }

    public function test_no_automatic_follow_up_before_the_reserve_day_and_the_next_one_counts_from_the_reserve_text(): void
    {
        $this->text->update(['sent_at' => now()]);
        $this->reserve('2026-12-18');
        $this->artisan('reminders:follow-up')->assertSuccessful();
        $this->assertSame(0, RestockReminder::where('kind', RestockReminder::FOLLOW_UP)->whereNull('sms_reservation_id')->count());

        $this->travelTo(CarbonImmutable::parse('2026-12-18 20:00', 'Asia/Manila'));
        RestockReminder::whereNotNull('sms_reservation_id')->update(['status' => RestockReminder::SENT, 'sent_at' => now()]);
        $this->artisan('reminders:follow-up')->assertSuccessful();

        $next = RestockReminder::where('kind', RestockReminder::FOLLOW_UP)->whereNull('sms_reservation_id')->sole();
        $this->assertSame(1, $next->follow_up_number);
        $this->assertTrue($next->remind_on->gt(CarbonImmutable::parse('2026-12-18')));
    }
}
