<?php

namespace Tests\Feature;

use App\Models\DoNotText;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Support\SmsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Opted out: customers who replied STOP or asked their CRA not to be texted, each CRA her own, and Allow texts again.
 */
class OptedOutTest extends TestCase
{
    use RefreshDatabase;

    private User $regina;

    private User $lhea;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-04 10:00', 'Asia/Manila'));
        Setting::put(SmsSettings::ENABLED, '1');
        $this->regina = $this->user('Regina', Role::CRA);
        $this->lhea = $this->user('Lhea', Role::CRA);
    }

    private function user(string $name, string $role): User
    {
        return User::create(['email' => strtolower($name).'@example.com', 'display_name' => $name, 'role_id' => Role::firstWhere('slug', $role)->id, 'is_active' => true]);
    }

    /** A customer of $cra texted yesterday who opted out ($reason as DoNotText saves it). */
    private function optedOut(string $phoneKey, string $name, User $cra, string $reason): void
    {
        RestockReminder::create(['phone_key' => $phoneKey, 'phone_number' => '0'.$phoneKey, 'customer_name' => $name, 'products' => 'Pterygium',
            'customer_type' => 'repeat', 'run_out_on' => '2026-12-08', 'remind_on' => '2026-12-03', 'kind' => RestockReminder::REMINDER, 'follow_up_number' => 0,
            'user_id' => $cra->id, 'status' => RestockReminder::SENT, 'sent_at' => now()->subDay(), 'message' => "Hi {$name}!"]);
        DoNotText::create(['phone_key' => $phoneKey, 'reason' => $reason]);
    }

    public function test_a_cra_sees_only_her_own_customers_who_opted_out_filtered_by_how(): void
    {
        $this->optedOut('9170000001', 'Benjamin Tolentino', $this->regina, 'Replied STOP');
        $this->optedOut('9170000002', 'Carmela Reyes', $this->regina, 'Asked their CRA');
        $this->optedOut('9170000003', 'Dante Cruz', $this->lhea, 'Replied HINTO');

        $this->actingAs($this->regina)->get(route('sms-reminders.opted-out.index'))->assertOk()
            ->assertSee('Benjamin Tolentino')->assertSee('Carmela Reyes')->assertDontSee('Dante Cruz')
            ->assertSee('Allow texts again');

        $this->actingAs($this->regina)->get(route('sms-reminders.opted-out.index', ['how' => 'stop']))->assertOk()
            ->assertSee('Benjamin Tolentino')->assertDontSee('Carmela Reyes');

        $this->actingAs($this->regina)->get(route('sms-reminders.opted-out.index', ['q' => 'carmela']))->assertOk()
            ->assertSee('Carmela Reyes')->assertDontSee('Benjamin Tolentino');

        // Another CRA's customer can't be opened by number.
        $this->actingAs($this->regina)->get(route('sms-reminders.opted-out.index', ['phone' => '9170000003']))->assertOk()->assertDontSee('Dante Cruz');
    }

    public function test_a_supervisor_sees_every_cra_or_picks_one(): void
    {
        $this->optedOut('9170000001', 'Benjamin Tolentino', $this->regina, 'Replied STOP');
        $this->optedOut('9170000003', 'Dante Cruz', $this->lhea, 'Replied HINTO');
        $supervisor = $this->user('Mae', Role::CRA_SUPERVISOR);

        $this->actingAs($supervisor)->get(route('sms-reminders.opted-out.index'))->assertOk()
            ->assertSee('Benjamin Tolentino')->assertSee('Dante Cruz')->assertSee('Replied HINTO');
        $this->actingAs($supervisor)->get(route('sms-reminders.opted-out.index', ['cra' => $this->lhea->id]))->assertOk()
            ->assertSee('Dante Cruz')->assertDontSee('Benjamin Tolentino');
    }

    public function test_the_tab_sits_under_more_after_the_daily_tabs_on_the_exclusive_lead_tracker(): void
    {
        $this->regina->update(['exclusive_from' => '2026-11-01', 'exclusive_tag_id' => 768, 'exclusive_tag_name' => 'CRD - Regina (EXCLUSIVE LEADS)']);
        $this->optedOut('9170000001', 'Benjamin Tolentino', $this->regina, 'Replied STOP');

        $this->actingAs($this->regina)->get(route('sms-reminders.opted-out.index'))->assertOk()
            ->assertSeeInOrder(['Exclusive Lead Tracker', 'Conversations', 'Ready to order', 'Orders Confirmed', 'data-more-tabs', 'Opted out', 'Replied STOP'], false);
    }

    public function test_allowing_texts_again_takes_the_customer_off_the_list(): void
    {
        $this->optedOut('9170000001', 'Benjamin Tolentino', $this->regina, 'Replied STOP');

        $this->actingAs($this->regina)->from(route('sms-reminders.opted-out.index'))
            ->post(route('sms-reminders.conversations.allow', '9170000001'))->assertRedirect(route('sms-reminders.opted-out.index'));

        $this->assertFalse(DoNotText::has('9170000001'));
        $this->actingAs($this->regina)->get(route('sms-reminders.opted-out.index'))->assertOk()->assertSee('Nobody has opted out.');
    }
}
