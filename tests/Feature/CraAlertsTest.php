<?php

namespace Tests\Feature;

use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\SmsReply;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CraAlertsTest extends TestCase
{
    use RefreshDatabase;

    private User $anna;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-15 14:00', 'Asia/Manila'));
        $this->anna = $this->user('anna', Role::CRA);
        $this->anna->forceFill(['call_webhook_url' => 'https://trigger.macrodroid.com/device-1/call', 'sms_confirmed_at' => now(), 'shift_start' => '08:00', 'shift_end' => '17:00'])->save();
    }

    private function user(string $name, string $role): User
    {
        return User::create(['email' => "{$name}@example.com", 'display_name' => ucfirst($name), 'role_id' => Role::firstWhere('slug', $role)->id, 'is_active' => true]);
    }

    /**
     * A text of Anna's to $customer and the reply it got.
     */
    private function reply(string $customer, string $kind, string $body): SmsReply
    {
        $this->seq++;
        $text = RestockReminder::create([
            'phone_key' => '91700000'.$this->seq, 'phone_number' => '091700000'.$this->seq, 'customer_name' => $customer, 'products' => 'Clear Sight 3.0',
            'run_out_on' => '2026-12-22', 'remind_on' => '2026-12-15', 'user_id' => $this->anna->id, 'kind' => RestockReminder::REMINDER,
            'follow_up_number' => 0, 'customer_type' => 'first', 'status' => RestockReminder::SENT, 'handed_at' => now()->subHour(), 'sent_at' => now()->subHour(),
        ]);

        return SmsReply::create(['user_id' => $this->anna->id, 'restock_reminder_id' => $text->id, 'phone_key' => $text->phone_key,
            'phone_number' => $text->phone_number, 'body' => $body, 'kind' => $kind, 'received_at' => now()->subMinutes(10 - $this->seq)]);
    }

    public function test_the_check_lists_customers_wanting_to_order_and_needing_an_answer_and_a_failing_phone(): void
    {
        $this->reply('Maria Santos', SmsReply::YES, 'Yes po');
        $this->reply('Pedro Reyes', SmsReply::OTHER, 'May COD po ba?');
        RestockReminder::create([
            'phone_key' => '9179999999', 'phone_number' => '09179999999', 'customer_name' => 'Ana Cruz', 'products' => 'Clear Sight 3.0',
            'run_out_on' => '2026-12-22', 'remind_on' => '2026-12-15', 'user_id' => $this->anna->id, 'kind' => RestockReminder::REMINDER,
            'follow_up_number' => 0, 'customer_type' => 'first', 'status' => RestockReminder::FAILED,
            'handed_at' => CarbonImmutable::parse('2026-12-15 13:40', 'Asia/Manila')->utc(),
        ]);

        $this->actingAs($this->anna)->getJson(route('sms-reminders.reorder-alerts'))->assertOk()
            ->assertJsonPath('alerts.inShift', true)
            ->assertJsonPath('alerts.items.ready.count', 1)
            ->assertJsonPath('alerts.items.ready.lines', ['Maria Santos'])
            ->assertJsonPath('alerts.items.answer.count', 1)
            ->assertJsonPath('alerts.items.answer.lines', ['Pedro Reyes'])
            ->assertJsonPath('alerts.items.phone.count', 1)
            ->assertJsonPath('alerts.items.phone.lines', ['Texts failing since 1:40 PM · check the phone'])
            ->assertJsonPath('alerts.items.claim.count', 0)
            ->assertJsonMissingPath('alerts.items.team')
            ->assertJsonPath('settings.sound', true)
            ->assertJsonPath('settings.kinds.claim', false);
    }

    public function test_outside_the_shift_the_check_says_so_and_plays_no_sound(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-15 17:00', 'Asia/Manila'));

        $this->actingAs($this->anna)->getJson(route('sms-reminders.reorder-alerts'))->assertOk()->assertJsonPath('alerts.inShift', false);
    }

    public function test_each_user_saves_their_own_settings_and_only_supervisors_can_turn_on_team_alerts(): void
    {
        $settings = ['sound' => false, 'kinds' => ['ready' => true, 'answer' => false, 'claim' => true], 'volume' => 40, 'repeat' => 2, 'windows' => false, 'team' => true];

        $this->actingAs($this->anna)->patchJson(route('sms-reminders.alert-settings.update'), $settings)->assertOk()
            ->assertJsonPath('settings', ['sound' => false, 'kinds' => ['ready' => true, 'answer' => false, 'phone' => false, 'reserved' => false, 'claim' => true],
                'volume' => 40, 'repeat' => 2, 'windows' => false, 'team' => false]);

        $supervisor = $this->user('joanne', Role::CRA_SUPERVISOR);
        $this->actingAs($supervisor)->patchJson(route('sms-reminders.alert-settings.update'), $settings)->assertOk()->assertJsonPath('settings.team', true);
        $this->reply('Maria Santos', SmsReply::YES, 'Yes po');
        $this->actingAs($supervisor)->getJson(route('sms-reminders.reorder-alerts'))->assertOk()
            ->assertJsonPath('alerts.items.team.count', 1)->assertJsonPath('alerts.items.ready.count', 0);
    }

    public function test_settings_out_of_range_are_refused(): void
    {
        $this->actingAs($this->anna)->patchJson(route('sms-reminders.alert-settings.update'), ['sound' => true, 'kinds' => [], 'volume' => 140, 'repeat' => 7, 'windows' => true])
            ->assertUnprocessable()->assertJsonValidationErrors(['volume', 'repeat']);

        $this->assertNull($this->anna->fresh()->alert_settings);
    }
}
