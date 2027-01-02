<?php

namespace Tests\Feature;

use App\Models\PancakePage;
use App\Models\PancakeShortcut;
use App\Models\Role;
use App\Models\User;
use App\Support\PancakeAiRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pancake Chats → Settings: pages' AI mode, which Team shortcuts the AI may send, and the AI rules. Supervisors save;
 * everyone in Pancake Chats can look.
 */
class PancakeChatSettingsTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private User $cra;

    protected function setUp(): void
    {
        parent::setUp();

        $this->supervisor = User::create(['email' => 'joanne@example.com', 'display_name' => 'Joanne', 'role_id' => Role::firstWhere('slug', Role::CRA_SUPERVISOR)->id, 'is_active' => true]);
        $this->cra = User::create(['email' => 'regina@example.com', 'display_name' => 'Regina', 'is_active' => true,
            'role_id' => Role::create(['slug' => 'chats-cra', 'name' => 'Chats CRA', 'permissions' => ['pancake_chats.view']])->id]);
        PancakePage::create(['name' => 'Clearsight Eye Drop', 'page_id' => 'page-1', 'access_token' => 'token-1', 'is_active' => true]);
        PancakePage::create(['name' => 'Health Republic Ph', 'page_id' => 'page-2', 'access_token' => null, 'is_active' => true]);
        PancakePage::create(['name' => 'Old Page', 'page_id' => 'page-3', 'access_token' => 'token-3', 'is_active' => false]);
    }

    public function test_supervisors_set_each_pages_ai_mode(): void
    {
        $this->actingAs($this->supervisor)->get(route('pancake-chats.settings.pages'))->assertOk()
            ->assertSee('Clearsight Eye Drop')->assertSee('Connected')->assertSee('No token')->assertDontSee('Old Page');

        $this->put(route('pancake-chats.settings.pages.save'), ['modes' => ['page-1' => 'drafts', 'page-3' => 'live']])->assertRedirect();
        $this->assertSame(['drafts', 'off', 'off'], PancakePage::whereIn('page_id', ['page-1', 'page-2', 'page-3'])->orderBy('page_id')->pluck('ai_mode')->all());

        $this->put(route('pancake-chats.settings.pages.save'), ['modes' => ['page-1' => 'always']])->assertSessionHasErrors('modes.page-1');
    }

    public function test_supervisors_tick_the_team_shortcuts_the_ai_may_send(): void
    {
        $promo = PancakeShortcut::factory()->create(['keyword' => 'decpromo', 'text' => 'Ito po ang promos natin ngayon']);
        $confirm = PancakeShortcut::factory()->create(['keyword' => 'confirm', 'ai_allowed' => true, 'ai_when' => 'old']);
        $own = PancakeShortcut::factory()->ownedBy($this->cra)->create(['keyword' => 'mine']);

        $this->actingAs($this->supervisor)->get(route('pancake-chats.settings.shortcuts'))->assertOk()->assertSee('/decpromo')->assertDontSee('/mine');
        $this->put(route('pancake-chats.settings.shortcuts.save'), [
            'ai' => [$promo->id => '1', $own->id => '1'],
            'when' => [$promo->id => 'Customer asks the price', $confirm->id => ''],
        ])->assertRedirect();

        $this->assertTrue($promo->fresh()->ai_allowed);
        $this->assertSame('Customer asks the price', $promo->fresh()->ai_when);
        $this->assertFalse($confirm->fresh()->ai_allowed);
        $this->assertNull($confirm->fresh()->ai_when);
        $this->assertFalse($own->fresh()->ai_allowed);
    }

    public function test_rules_start_from_the_defaults_and_save(): void
    {
        $this->assertSame(PancakeAiRules::defaults(), PancakeAiRules::get());
        PancakeShortcut::factory()->create(['keyword' => 'repeatoffer']);

        $this->actingAs($this->supervisor)->get(route('pancake-chats.settings.rules'))->assertOk()->assertSee('magkano')->assertSee('No Team shortcut /finalorderrequest yet');

        $this->put(route('pancake-chats.settings.rules.save'), [
            'interest_words' => ['magkano', ' hm ', 'magkano', ''],
            'vague_words' => ['Get started'],
            'flow' => ['interest' => '/RepeatOffer', 'confirm' => 'confirm'],
            'check_waybill' => '1',
            'buyer_type_min' => 6000,
            'hours' => '6-22',
            'daily_limit' => 80,
        ])->assertRedirect();

        $rules = PancakeAiRules::get();
        $this->assertSame(['magkano', 'hm'], $rules['interest_words']);
        $this->assertSame(['repeatoffer', 'confirm', ''], [$rules['flow']['interest'], $rules['flow']['confirm'], $rules['flow']['yes_offer']]);
        $this->assertSame([false, true, false, 6000, '6-22', 80], [$rules['ask_second_number'], $rules['check_waybill'], $rules['buyer_type_ask'], $rules['buyer_type_min'], $rules['hours'], $rules['daily_limit']]);
    }

    public function test_cras_can_look_but_not_save(): void
    {
        $this->actingAs($this->cra)->get(route('pancake-chats.settings.pages'))->assertOk()->assertSee('View only');
        $this->get(route('pancake-chats.settings.rules'))->assertOk();
        $this->put(route('pancake-chats.settings.pages.save'), ['modes' => ['page-1' => 'live']])->assertForbidden();
        $this->put(route('pancake-chats.settings.shortcuts.save'), [])->assertForbidden();
        $this->put(route('pancake-chats.settings.rules.save'), [])->assertForbidden();
        $this->assertSame('off', PancakePage::firstWhere('page_id', 'page-1')->ai_mode);
    }
}
