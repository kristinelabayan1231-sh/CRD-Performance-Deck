<?php

namespace Tests\Feature;

use App\Models\CallRecording;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SmsMessage;
use App\Models\SmsReply;
use App\Models\User;
use App\Services\HandOverClock;
use App\Services\SmsAiPerformance;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HandOverClockTest extends TestCase
{
    use RefreshDatabase;

    private User $anna;

    private User $joanne;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-15 10:00', 'Asia/Manila'));
        $this->anna = $this->user('anna', Role::CRA);
        $this->anna->forceFill(['shift_start' => '06:00', 'shift_end' => '15:00'])->save();
        $this->joanne = $this->user('joanne', Role::CRA_SUPERVISOR);
    }

    private function user(string $name, string $role): User
    {
        return User::create(['email' => "{$name}@example.com", 'display_name' => ucfirst($name), 'role_id' => Role::firstWhere('slug', $role)->id, 'is_active' => true]);
    }

    /**
     * A text of Anna's to $customer and the reply it got at $at (Manila).
     */
    private function reply(string $customer, string $kind, string $at, string $body = 'Yes po'): SmsReply
    {
        $this->seq++;
        $text = RestockReminder::create([
            'phone_key' => '91700000'.$this->seq, 'phone_number' => '091700000'.$this->seq, 'customer_name' => $customer, 'products' => 'Clear Sight 3.0',
            'run_out_on' => '2026-12-22', 'remind_on' => '2026-12-14', 'user_id' => $this->anna->id, 'kind' => RestockReminder::REMINDER,
            'follow_up_number' => 0, 'customer_type' => 'repeat', 'status' => RestockReminder::SENT, 'sent_at' => now()->subDay(),
        ]);

        return SmsReply::create(['user_id' => $this->anna->id, 'restock_reminder_id' => $text->id, 'phone_key' => $text->phone_key,
            'phone_number' => $text->phone_number, 'body' => $body, 'kind' => $kind, 'received_at' => CarbonImmutable::parse($at, 'Asia/Manila')->utc()]);
    }

    public function test_the_clock_counts_only_minutes_of_her_shift(): void
    {
        // 2:30 PM to the end of her shift (30 min), then 6:00 to 6:40 AM the next day (40 min).
        $minutes = HandOverClock::shiftMinutes($this->anna, CarbonImmutable::parse('2026-12-14 14:30', 'Asia/Manila'), CarbonImmutable::parse('2026-12-15 06:40', 'Asia/Manila'));

        $this->assertSame(70, $minutes);
        $this->assertSame(['ok', 'soon', 'late'], [HandOverClock::state(29), HandOverClock::state(30), HandOverClock::state(60)]);
        $this->assertSame(['42 min', '1 h', '1 h 25 min'], [HandOverClock::label(42), HandOverClock::label(60), HandOverClock::label(85)]);
    }

    public function test_a_call_of_10_s_a_typed_text_or_an_order_stops_the_clock_and_a_short_call_does_not(): void
    {
        $maria = $this->reply('Maria', SmsReply::YES, '2026-12-15 08:00');
        $pedro = $this->reply('Pedro', SmsReply::YES, '2026-12-15 08:10');
        $ana = $this->reply('Ana', SmsReply::OTHER, '2026-12-15 08:20', 'COD po ba?');
        $liza = $this->reply('Liza', SmsReply::YES, '2026-12-15 09:50');
        $rosa = $this->reply('Rosa', SmsReply::YES, '2026-12-15 08:30');

        CallRecording::create(['user_id' => $this->anna->id, 'phone_number' => '0'.$maria->phone_key, 'phone_key' => $maria->phone_key, 'direction' => 'out', 'drive_file_id' => 'f'.$this->seq++, 'mime_type' => 'audio/mp4', 'size_bytes' => 1, 'original_filename' => 'call'.$this->seq.'.m4a',
            'called_at' => now()->subMinutes(30), 'duration_seconds' => 45]);
        CallRecording::create(['user_id' => $this->anna->id, 'phone_number' => '0'.$pedro->phone_key, 'phone_key' => $pedro->phone_key, 'direction' => 'out', 'drive_file_id' => 'f'.$this->seq++, 'mime_type' => 'audio/mp4', 'size_bytes' => 1, 'original_filename' => 'call'.$this->seq.'.m4a',
            'called_at' => now()->subMinutes(30), 'duration_seconds' => 5]);
        SmsMessage::create(['restock_reminder_id' => $ana->restock_reminder_id, 'phone_user_id' => $this->anna->id, 'sent_by' => $this->anna->id,
            'phone_number' => $ana->phone_number, 'body' => 'Opo COD po', 'sent_at' => now()->subMinutes(20)]);
        PancakeOrder::create(['pancake_order_id' => '1400001', 'ordered_on' => '2026-12-15', 'ordered_at' => now()->subMinutes(10), 'phone_key' => $rosa->phone_key,
            'phone_number' => $rosa->phone_number, 'customer_name' => 'Rosa', 'status' => 1, 'total_price' => 899, 'tags' => [], 'non_crd' => false]);

        $waiting = app(HandOverClock::class)->waiting($this->anna->id);

        $this->assertSame(['Pedro' => 110, 'Liza' => 10], $waiting->pluck('minutes', 'name')->all());
    }

    public function test_her_bell_rings_again_at_30_min_and_the_supervisors_picked_get_overdue_customers(): void
    {
        $this->reply('Maria', SmsReply::YES, '2026-12-15 08:30');
        $this->reply('Pedro', SmsReply::OTHER, '2026-12-15 09:35', 'Magkano po?');
        $this->reply('Liza', SmsReply::YES, '2026-12-15 09:50');
        Setting::put(HandOverClock::ESCALATE_TO, json_encode([$this->joanne->id]));

        $this->actingAs($this->anna)->getJson(route('sms-reminders.reorder-alerts'))->assertOk()
            ->assertJsonPath('alerts.items.waiting.count', 1)
            ->assertJsonPath('alerts.items.waiting.title', 'Maria is still waiting')
            ->assertJsonPath('alerts.items.waiting.lines', ['Maria · 1 h 30 min'])
            ->assertJsonPath('alerts.items.reminded.count', 0)
            ->assertJsonMissingPath('alerts.items.overdue');

        // Joanne has no shift of her own set: overdue customers still ring for her.
        $this->travelTo(CarbonImmutable::parse('2026-12-15 15:30', 'Asia/Manila'));
        $this->actingAs($this->joanne)->getJson(route('sms-reminders.reorder-alerts'))->assertOk()
            ->assertJsonPath('alerts.inShift', true)
            ->assertJsonPath('alerts.items.overdue.count', 3)
            ->assertJsonPath('alerts.items.overdue.lines.0', 'Maria · Anna · 6 h 30 min');

        $this->actingAs($this->user('other', Role::CRA_SUPERVISOR))->getJson(route('sms-reminders.reorder-alerts'))->assertOk()
            ->assertJsonMissingPath('alerts.items.overdue');
    }

    public function test_a_supervisor_reminds_the_cra_from_the_waiting_bar(): void
    {
        $maria = $this->reply('Maria', SmsReply::YES, '2026-12-15 08:30');

        $this->actingAs($this->joanne)->get(route('sms-reminders.ready.index', ['cra' => '']))->assertOk()
            ->assertSeeInOrder(['Team: customers waiting', '1 overdue', 'Maria', '1 h 30 min · Overdue', 'Remind CRA']);

        $this->post(route('sms-reminders.conversations.remind', $maria->phone_key))->assertRedirect()
            ->assertSessionHas('status', 'Reminded Anna about Maria.');
        $this->assertSame($this->joanne->id, $maria->fresh()->reminded_by);

        $this->actingAs($this->anna)->getJson(route('sms-reminders.reorder-alerts'))->assertOk()
            ->assertJsonPath('alerts.items.reminded.count', 1)
            ->assertJsonPath('alerts.items.reminded.title', 'Joanne is waiting on Maria');
        $this->actingAs($this->anna)->post(route('sms-reminders.conversations.remind', $maria->phone_key))->assertForbidden();
        $this->actingAs($this->anna)->get(route('sms-reminders.ready.index'))->assertOk()
            ->assertSee('Waiting on you')->assertSee('your supervisor sees it')->assertDontSee('Remind CRA');
    }

    public function test_ai_performance_shows_how_fast_waiting_customers_were_answered(): void
    {
        $maria = $this->reply('Maria', SmsReply::YES, '2026-12-14 08:00');
        $this->reply('Pedro', SmsReply::OTHER, '2026-12-14 08:00', 'COD po ba?');
        $this->reply('Liza', SmsReply::OTHER, '2026-12-14 09:00', 'Salamat po')->update(['ai_category' => 'has_stock']);
        $maria->update(['handled_at' => CarbonImmutable::parse('2026-12-14 08:40', 'Asia/Manila')->utc(), 'handled_by' => $this->anna->id]);
        PancakeOrder::create(['pancake_order_id' => '1400002', 'ordered_on' => '2026-12-14', 'ordered_at' => CarbonImmutable::parse('2026-12-14 09:00', 'Asia/Manila')->utc(),
            'phone_key' => $maria->phone_key, 'phone_number' => $maria->phone_number, 'customer_name' => 'Maria', 'status' => 1, 'total_price' => 899, 'tags' => [], 'non_crd' => false]);

        $hand = app(SmsAiPerformance::class)->report(collect([$this->anna]), CarbonImmutable::parse('2026-12-14'), CarbonImmutable::parse('2026-12-14'))['handOvers'];

        $this->assertSame(['total' => 2, 'withinHour' => 1, 'avgMinutes' => 40, 'never' => 1, 'yes' => 1, 'yesOrdered' => 1], $hand);
    }

    public function test_settings_pick_who_gets_overdue_customers(): void
    {
        $admin = $this->user('admin', Role::SUPER_ADMIN);

        $this->actingAs($admin)->get(route('settings.sms-reminders.index'))->assertOk()->assertSee('Customers waiting over 60 min go to');
        $this->put(route('settings.sms-reminders.update'), [
            'send_time' => '07:00', 'daily_cap' => 300, 'windows' => [['from' => '07:00', 'until' => '12:00']],
            'escalation_shown' => 1, 'escalate_to' => [$this->joanne->id],
        ])->assertRedirect();

        $this->assertSame([$this->joanne->id], HandOverClock::escalateTo());
    }
}
