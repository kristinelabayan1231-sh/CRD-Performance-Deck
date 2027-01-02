<?php

namespace Tests\Feature;

use App\Models\PancakeShortcut;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pancake Chats → Shortcuts: everyone edits their own "/" shortcuts, supervisors edit the Team ones, a person's own
 * wins over the Team one with the same keyword, and Power Text's export can be pasted in.
 */
class PancakeShortcutTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private User $cra;

    protected function setUp(): void
    {
        parent::setUp();

        $this->supervisor = User::create(['email' => 'joanne@example.com', 'display_name' => 'Joanne', 'role_id' => Role::firstWhere('slug', Role::CRA_SUPERVISOR)->id, 'is_active' => true]);
        $chatter = Role::create(['slug' => 'chats-cra', 'name' => 'Chats CRA', 'permissions' => ['pancake_chats.view']]);
        $this->cra = User::create(['email' => 'regina@example.com', 'display_name' => 'Regina', 'role_id' => $chatter->id, 'is_active' => true]);
    }

    public function test_a_cra_adds_changes_and_deletes_her_own_shortcuts(): void
    {
        $this->actingAs($this->cra)->post(route('pancake-chats.shortcuts.store'), ['scope' => 'mine', 'keyword' => ' /CC ', 'text' => 'Pa reply po ng YES'])
            ->assertRedirect(route('pancake-chats.shortcuts.index'));

        $shortcut = PancakeShortcut::sole();
        $this->assertSame(['cc', 'Pa reply po ng YES', $this->cra->id], [$shortcut->keyword, $shortcut->text, $shortcut->user_id]);

        $this->get(route('pancake-chats.shortcuts.index'))->assertOk()->assertSee('/cc')->assertSee('Pa reply po ng YES')->assertSee('Bring over from Power Text');
        $this->post(route('pancake-chats.shortcuts.store'), ['scope' => 'mine', 'keyword' => 'cc', 'text' => 'Again'])->assertSessionHasErrors('keyword');
        $this->post(route('pancake-chats.shortcuts.store'), ['scope' => 'mine', 'keyword' => 'two words', 'text' => 'x'])->assertSessionHasErrors('keyword');

        $this->put(route('pancake-chats.shortcuts.update', $shortcut), ['keyword' => 'yes', 'text' => 'Pa reply po ng YES para ma process'])->assertRedirect();
        $this->assertSame(['yes', 'Pa reply po ng YES para ma process'], [$shortcut->fresh()->keyword, $shortcut->fresh()->text]);

        $this->delete(route('pancake-chats.shortcuts.destroy', $shortcut))->assertRedirect();
        $this->assertSame(0, PancakeShortcut::count());
    }

    public function test_only_supervisors_edit_team_shortcuts_and_nobody_edits_someone_elses(): void
    {
        $this->actingAs($this->supervisor)->post(route('pancake-chats.shortcuts.store'), ['scope' => 'team', 'keyword' => 'cancel', 'text' => 'Sige po, cancel na po namin.'])
            ->assertRedirect(route('pancake-chats.shortcuts.index', ['tab' => 'team']));
        $team = PancakeShortcut::team()->sole();
        $joannes = PancakeShortcut::factory()->ownedBy($this->supervisor)->create();

        $this->actingAs($this->cra)->get(route('pancake-chats.shortcuts.index', ['tab' => 'team']))->assertOk()->assertSee('/cancel')->assertDontSee('Add a Team shortcut');
        $this->post(route('pancake-chats.shortcuts.store'), ['scope' => 'team', 'keyword' => 'x', 'text' => 'x'])->assertForbidden();
        $this->post(route('pancake-chats.shortcuts.import'), ['scope' => 'team', 'pasted' => '{"x":"y"}', 'existing' => 'keep'])->assertForbidden();
        $this->put(route('pancake-chats.shortcuts.update', $team), ['keyword' => 'cancel', 'text' => 'changed'])->assertForbidden();
        $this->delete(route('pancake-chats.shortcuts.destroy', $joannes))->assertForbidden();

        // The same keyword may exist in Team and in her own.
        $this->post(route('pancake-chats.shortcuts.store'), ['scope' => 'mine', 'keyword' => 'cancel', 'text' => 'Noted po, cancel ko na po.'])->assertSessionHasNoErrors();
        $this->assertSame(3, PancakeShortcut::count());
    }

    public function test_the_picker_offers_her_own_over_the_team_one_with_the_same_keyword(): void
    {
        PancakeShortcut::factory()->create(['keyword' => 'cancel', 'text' => 'Team cancel']);
        PancakeShortcut::factory()->create(['keyword' => 'promo', 'text' => 'Team promo']);
        PancakeShortcut::factory()->ownedBy($this->cra)->create(['keyword' => 'cancel', 'text' => 'Regina cancel']);
        PancakeShortcut::factory()->ownedBy($this->supervisor)->create(['keyword' => 'aaa', 'text' => 'Joanne only']);

        $this->actingAs($this->cra)->getJson(route('pancake-chats.shortcuts.list'))->assertOk()->assertExactJson(['shortcuts' => [
            ['keyword' => 'cancel', 'text' => 'Regina cancel', 'mine' => true],
            ['keyword' => 'promo', 'text' => 'Team promo', 'mine' => false],
        ]]);

        $this->get(route('pancake-chats.shortcuts.index'))->assertSee('Used instead of Team /cancel');
    }

    public function test_power_text_export_is_brought_over(): void
    {
        PancakeShortcut::factory()->ownedBy($this->cra)->create(['keyword' => 'cc', 'text' => 'Old YES']);
        $export = json_encode([
            'aaa' => '<p>Exclusive Repeat Customer Offer</p><p>Buy 2 get 1</p>',
            'cc' => 'Pa reply po ng YES',
            'ddd' => 'Na deliver na po ba? OO/HINDI <3',
            'two words' => 'skipped',
            'empty' => '',
        ]);

        $this->actingAs($this->cra)->post(route('pancake-chats.shortcuts.import'), ['scope' => 'mine', 'pasted' => $export, 'existing' => 'keep'])
            ->assertRedirect()->assertSessionHas('status', fn (string $status) => str_contains($status, '2 added, 0 replaced, 1 already here') && str_contains($status, 'two words, empty'));

        $mine = PancakeShortcut::ownedBy($this->cra)->pluck('text', 'keyword')->all();
        $this->assertSame("Exclusive Repeat Customer Offer\nBuy 2 get 1", $mine['aaa']);
        $this->assertSame('Old YES', $mine['cc']);
        $this->assertSame('Na deliver na po ba? OO/HINDI <3', $mine['ddd']);

        $this->post(route('pancake-chats.shortcuts.import'), ['scope' => 'mine', 'pasted' => $export, 'existing' => 'replace'])
            ->assertSessionHas('status', fn (string $status) => str_contains($status, '0 added, 1 replaced, 2 already here'));
        $this->assertSame('Pa reply po ng YES', PancakeShortcut::ownedBy($this->cra)->firstWhere('keyword', 'cc')->text);

        $this->post(route('pancake-chats.shortcuts.import'), ['scope' => 'mine', 'pasted' => 'aaa = hello', 'existing' => 'keep'])->assertSessionHasErrors('pasted');
        $this->assertSame(3, PancakeShortcut::count());
    }

    public function test_people_without_pancake_chats_cannot_open_shortcuts(): void
    {
        $outsider = User::create(['email' => 'out@example.com', 'display_name' => 'Out', 'role_id' => Role::create(['slug' => 'none', 'name' => 'None', 'permissions' => []])->id, 'is_active' => true]);

        $this->actingAs($outsider)->get(route('pancake-chats.shortcuts.index'))->assertForbidden();
        $this->getJson(route('pancake-chats.shortcuts.list'))->assertForbidden();
    }
}
