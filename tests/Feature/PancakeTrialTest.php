<?php

namespace Tests\Feature;

use App\Models\PancakeAiDraft;
use App\Models\PancakeAiTrial;
use App\Models\PancakePage;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pancake Chats → Trial: a supervisor starts a page's AI trial and ticks the daily checks (a Facebook warning or
 * complaints at the limit turn the AI off); CRAs mark what the AI would send Right or Wrong toward 90%.
 */
class PancakeTrialTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private User $cra;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-04 09:00', 'Asia/Manila'));
        $this->supervisor = User::create(['email' => 'joanne@example.com', 'display_name' => 'Joanne', 'role_id' => Role::firstWhere('slug', Role::CRA_SUPERVISOR)->id, 'is_active' => true]);
        $this->cra = User::create(['email' => 'regina@example.com', 'display_name' => 'Regina', 'is_active' => true,
            'role_id' => Role::create(['slug' => 'chats-cra', 'name' => 'Chats CRA', 'permissions' => ['pancake_chats.view']])->id]);
        PancakePage::create(['name' => 'Clearsight Eye Drop', 'page_id' => 'page-1', 'access_token' => 'token-1', 'is_active' => true, 'ai_mode' => 'drafts']);
    }

    public function test_a_supervisor_starts_one_trial_per_page(): void
    {
        $this->actingAs($this->supervisor)->post(route('pancake-chats.trial.start'), ['page_id' => 'page-1', 'starts_on' => '2027-01-02', 'days' => 7, 'complaint_limit' => 2])
            ->assertSessionHasErrors('starts_on');
        $this->post(route('pancake-chats.trial.start'), ['page_id' => 'page-1', 'starts_on' => '2027-01-04', 'days' => 7, 'complaint_limit' => 2])->assertRedirect();

        $trial = PancakeAiTrial::sole();
        $this->assertSame([$this->supervisor->id, '2027-01-10'], [$trial->started_by, $trial->endsOn()->toDateString()]);
        $this->get(route('pancake-chats.trial.index'))->assertOk()->assertSee('Trial · Clearsight Eye Drop')->assertSee('Day 1 of 7')->assertSee('Turn the AI off');

        $this->post(route('pancake-chats.trial.start'), ['page_id' => 'page-1', 'starts_on' => '2027-01-05', 'days' => 7, 'complaint_limit' => 2])->assertSessionHasErrors('page_id');
        $this->assertSame(1, PancakeAiTrial::count());
    }

    public function test_a_facebook_warning_in_the_daily_checks_turns_the_ai_off(): void
    {
        $trial = PancakeAiTrial::factory()->create(['page_id' => 'page-1', 'starts_on' => '2027-01-01']);
        $allOk = ['page_support' => 'ok', 'page_quality' => 'ok', 'messenger_hybrid' => 'ok', 'tinytask' => 'ok', 'send_errors' => 'ok'];

        $this->actingAs($this->supervisor)->post(route('pancake-chats.trial.checks', $trial), ['results' => $allOk, 'notes' => ['tinytask' => '120 sent at 8:30 AM'], 'complaints' => 1])
            ->assertSessionHas('status', 'Today\'s checks saved.');
        $this->assertNull($trial->fresh()->stopped_at);
        $this->get(route('pancake-chats.trial.index'))->assertSee('Day 4 of 7')->assertSee('Checked 9:00 AM by Joanne')->assertSee('120 sent at 8:30 AM', false);

        $this->post(route('pancake-chats.trial.checks', $trial), ['results' => ['page_quality' => 'problem'] + $allOk, 'notes' => ['page_quality' => 'Restricted'], 'complaints' => 1])
            ->assertSessionHas('status', 'Facebook warning: the AI is off for this page.');

        $this->assertNotNull($trial->fresh()->stopped_at);
        $this->assertSame('off', PancakePage::firstWhere('page_id', 'page-1')->ai_mode);
        $this->assertSame(1, $trial->checks()->count());
        $this->get(route('pancake-chats.trial.index'))->assertSee('Facebook warning in the checks of Jan 4')->assertDontSee('Save today\'s checks');
    }

    public function test_complaints_at_the_limit_or_the_button_turn_the_ai_off(): void
    {
        $trial = PancakeAiTrial::factory()->create(['page_id' => 'page-1', 'starts_on' => '2027-01-04', 'complaint_limit' => 2]);
        $allOk = array_fill_keys(['page_support', 'page_quality', 'messenger_hybrid', 'tinytask', 'send_errors'], 'ok');

        $this->actingAs($this->supervisor)->post(route('pancake-chats.trial.checks', $trial), ['results' => $allOk, 'complaints' => 2]);
        $this->assertSame('Complaints about the AI reached 2', $trial->fresh()->stop_reason);

        $other = PancakeAiTrial::factory()->create(['page_id' => 'page-1', 'starts_on' => '2027-01-05']);
        PancakePage::where('page_id', 'page-1')->update(['ai_mode' => 'live']);
        $this->post(route('pancake-chats.trial.off', $other))->assertRedirect();
        $this->assertSame(['Turned off by Joanne', 'off'], [$other->fresh()->stop_reason, PancakePage::firstWhere('page_id', 'page-1')->ai_mode]);
    }

    public function test_cras_review_drafts_right_or_wrong_toward_the_goal(): void
    {
        $trial = PancakeAiTrial::factory()->create(['page_id' => 'page-1', 'starts_on' => '2027-01-03']);
        $right = PancakeAiDraft::factory()->create(['page_id' => 'page-1', 'customer_name' => 'Maricel Dizon']);
        $wrong = PancakeAiDraft::factory()->create(['page_id' => 'page-1', 'customer_name' => 'Arnel Lim', 'customer_message' => 'Bukas na lang po']);
        PancakeAiDraft::factory()->create(['page_id' => 'page-1', 'customer_name' => 'Rodel Santiago', 'action' => PancakeAiDraft::HAND_OVER, 'shortcut' => null, 'draft' => null]);
        PancakeAiDraft::factory()->create(['page_id' => 'page-2', 'customer_name' => 'Other Page']);

        $this->actingAs($this->cra)->get(route('pancake-chats.trial.index', ['tab' => 'review']))->assertOk()
            ->assertSee('Maricel Dizon')->assertSee('No text. Hands the chat to the CRA.')->assertDontSee('Other Page')->assertSee('Nothing reviewed yet');

        $this->post(route('pancake-chats.drafts.right', $right))->assertRedirect();
        $this->post(route('pancake-chats.drafts.wrong', $wrong), ['reason' => 'Should not reply at all'])->assertSessionHasErrors('should_have');
        $this->post(route('pancake-chats.drafts.wrong', $wrong), ['reason' => 'Should not reply at all', 'should_have' => 'Send nothing, wait for her', 'note' => '"Bukas na lang" = not now.'])->assertRedirect();
        $this->post(route('pancake-chats.drafts.right', $wrong))->assertStatus(422);

        $this->get(route('pancake-chats.trial.index', ['tab' => 'review']))->assertSee('1 of 2 right (50%)')->assertSee('below goal')->assertSee('1 left to review');
        $this->get(route('pancake-chats.trial.index', ['tab' => 'review', 'f' => 'wrong']))->assertSee('Send nothing, wait for her')->assertSee('Undo');

        $this->actingAs($this->supervisor)->post(route('pancake-chats.drafts.undo', $wrong))->assertRedirect();
        $this->assertNull($wrong->fresh()->mark);
        $this->actingAs($this->cra)->post(route('pancake-chats.drafts.undo', $right))->assertRedirect();
        $right->update(['mark' => 'right', 'marked_by' => $this->supervisor->id]);
        $this->post(route('pancake-chats.drafts.undo', $right))->assertForbidden();
    }

    public function test_only_supervisors_start_check_and_turn_off(): void
    {
        $trial = PancakeAiTrial::factory()->create(['page_id' => 'page-1', 'starts_on' => '2027-01-04']);

        $this->actingAs($this->cra)->get(route('pancake-chats.trial.index'))->assertOk()->assertDontSee('Turn the AI off')->assertDontSee('Save today\'s checks');
        $this->post(route('pancake-chats.trial.start'), ['page_id' => 'page-1', 'starts_on' => '2027-01-05', 'days' => 7, 'complaint_limit' => 2])->assertForbidden();
        $this->post(route('pancake-chats.trial.checks', $trial), [])->assertForbidden();
        $this->post(route('pancake-chats.trial.off', $trial))->assertForbidden();
        $this->assertNull($trial->fresh()->stopped_at);
    }
}
