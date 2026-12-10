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

    public function test_all_cras_or_a_cra_who_isnt_exclusive_stays_on_the_exclusive_tracker(): void
    {
        $mia = User::create(['email' => 'mia@example.com', 'display_name' => 'Mia', 'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true, 'cra_order' => 3]);
        $this->actingAs($this->supervisor);

        // All CRAs, picked in the header (Reasons, Orders Confirmed and AI Performance show every CRA at once).
        foreach (['sms-reminders.reasons.index', 'sms-reminders.orders-confirmed.index', 'sms-reminders.ai-performance.index', 'sms-reminders.conversations.index'] as $page) {
            $this->get(route($page, ['cra' => '']))->assertOk()
                ->assertSee('Exclusive Lead Tracker</h1>', false)->assertSee('All CRAs')->assertDontSee('Segmentation Tracker <span', false);
        }

        // A CRA on the Segmentation Tracker, picked from AI Performance's table.
        foreach (['sms-reminders.conversations.index', 'sms-reminders.reasons.index', 'sms-reminders.index'] as $page) {
            $this->get(route($page, ['cra' => $mia->id]))->assertOk()
                ->assertSee('Exclusive Lead Tracker</h1>', false)->assertDontSee('Segmentation Tracker <span', false);
        }
    }

    public function test_a_cra_on_the_segmentation_tracker_keeps_their_texts_there(): void
    {
        $mia = User::create(['email' => 'mia@example.com', 'display_name' => 'Mia', 'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true, 'cra_order' => 3]);

        $this->actingAs($mia)->get(route('sms-reminders.conversations.index'))->assertOk()
            ->assertSee('Segmentation Tracker <span', false)->assertDontSee('Exclusive Lead Tracker</h1>', false);
    }
}
