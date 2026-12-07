<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A supervisor on the Exclusive Lead Tracker's texting pages stays on it when a link or form drops ?cra=: the CRA last
 * picked is remembered, else the first exclusive CRA is shown. The Segmentation Tracker header never takes over.
 */
class RememberTrackerCraTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private User $lhea;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-07 10:00', 'Asia/Manila'));
        $cra = Role::firstWhere('slug', Role::CRA)->id;
        User::create(['email' => 'anna@example.com', 'display_name' => 'Joanna Rose', 'role_id' => $cra, 'is_active' => true, 'exclusive_from' => '2026-10-01', 'cra_order' => 1]);
        $this->lhea = User::create(['email' => 'lhea@example.com', 'display_name' => 'Lhea', 'role_id' => $cra, 'is_active' => true, 'exclusive_from' => '2026-10-01', 'cra_order' => 2]);
        $this->supervisor = User::create(['email' => 'lead@example.com', 'display_name' => 'Lead', 'role_id' => Role::firstWhere('slug', Role::CRA_SUPERVISOR)->id, 'is_active' => true]);
    }

    public function test_a_page_opened_without_a_cra_keeps_the_one_last_picked_on_the_exclusive_tracker(): void
    {
        $this->actingAs($this->supervisor)->get(route('sms-reminders.conversations.index', ['cra' => $this->lhea->id]))->assertOk();

        $this->get(route('sms-reminders.ready.index'))->assertOk()
            // Her tracker: the header's tab links carry her.
            ->assertSee('Exclusive Lead Tracker')->assertSee('cra='.$this->lhea->id, false);
        $this->get(route('sms-reminders.orders-confirmed.index'))->assertOk()->assertSee('Exclusive Lead Tracker');
    }

    public function test_with_no_cra_picked_yet_the_first_exclusive_cra_is_shown(): void
    {
        $this->actingAs($this->supervisor)->get(route('sms-reminders.conversations.index'))->assertOk()->assertSee('Exclusive Lead Tracker');
    }
}
