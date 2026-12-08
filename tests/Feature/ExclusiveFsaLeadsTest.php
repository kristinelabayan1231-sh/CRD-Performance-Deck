<?php

namespace Tests\Feature;

use App\Models\ExclusiveFsaAccount;
use App\Models\ExclusiveListLead;
use App\Models\ExclusiveReservedLead;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\PancakePage;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\BacklogFill;
use App\Services\ExclusiveFsaCustomers;
use App\Services\ExclusiveLeads;
use App\Services\LeadGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Joanna's FSA customers: a customer no CRA has sold to, whose latest order one of her FSA accounts sold, is hers alone.
 */
class ExclusiveFsaLeadsTest extends TestCase
{
    use RefreshDatabase;

    private const FSA = 'KIM GAN';

    private const OTHER_FSA = 'BRIE DLPRD';

    /** A CRA page (Settings → Pancake Pages): the buddy system only covers these. */
    private const CRA_PAGE = '1001';

    private User $joanna;

    private User $regina;

    private User $supervisor;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-06 09:00', 'Asia/Manila'));
        config([
            'services.shecom.key' => 'test-key',
            'exclusive_leads.quota_overrides' => [],
            'exclusive_leads.build_from' => '2026-11-06',
        ]);
        Product::create(['name' => 'Pterygium', 'srp' => 499]);
        $this->joanna = $this->cra('Joanna Rose', 'CRD ANNA PACLIBARE 2', '2026-11-01');
        $this->regina = $this->cra('Regina', 'CRD REJ VERGARA');
        $this->supervisor = User::create(['email' => 'lead@example.com', 'display_name' => 'Lead', 'role_id' => Role::firstWhere('slug', Role::CRA_SUPERVISOR)->id, 'is_active' => true]);
        ExclusiveFsaAccount::create(['user_id' => $this->joanna->id, 'seller_name' => self::FSA]);
        PancakePage::create(['name' => 'Clear Sight Hub', 'page_id' => self::CRA_PAGE, 'access_token' => 'token']);
        config(['exclusive_leads.page_leads.pages' => ['2002' => 'Clear Eye Sight']]);
    }

    private function cra(string $name, string $pancake, ?string $exclusiveFrom = null): User
    {
        return User::create([
            'email' => strtolower(strtok($name, ' ')).'@example.com', 'display_name' => $name, 'pancake_name' => $pancake,
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true, 'exclusive_from' => $exclusiveFrom, 'exclusive_tag_id' => $exclusiveFrom ? 749 : null, 'exclusive_tag_name' => $exclusiveFrom ? 'CRD - ANNA (EXCLUSIVE LEADS)' : null,
        ]);
    }

    private function lead(string $day, string $type = Lead::TYPE_FSD): Lead
    {
        $this->seq++;

        return Lead::create([
            'order_id' => (string) (9000 + $this->seq), 'customer_name' => 'C'.$this->seq, 'phone_number' => '09170000'.str_pad((string) $this->seq, 3, '0', STR_PAD_LEFT),
            'product_name' => 'Pterygium', 'qty' => 1, 'delivered_date' => '2026-06-01', 'consumption_days' => 30,
            'est_out_of_stock_date' => $day, 'lead_type' => $type,
        ]);
    }

    private function soldBy(string $seller, Lead $lead, string $on, int $status = 3, ?string $pageId = self::CRA_PAGE, ?string $pageName = null): void
    {
        PancakeOrder::create(['pancake_order_id' => 'P'.++$this->seq, 'ordered_on' => $on, 'ordered_at' => $on.' 02:00:00',
            'seller_name' => $seller, 'phone_key' => LeadGenerator::normalizePhone($lead->phone_number), 'status' => $status, 'total_price' => 300,
            'page_id' => $pageId, 'page_name' => $pageName]);
    }

    private function sync(string $day): void
    {
        app(ExclusiveLeads::class)->syncCra($this->joanna->fresh(), CarbonImmutable::parse($day));
    }

    /**
     * @return array<int, string> lead id => source
     */
    private function listOn(string $day): array
    {
        return app(ExclusiveLeads::class)->sourcesFor($this->joanna, CarbonImmutable::parse($day))->all();
    }

    public function test_her_fsas_customer_goes_on_her_list_after_handled_and_before_random(): void
    {
        config(['exclusive_leads.daily_quota' => 2]);
        $random = $this->lead('2026-11-06');
        $fsa = $this->lead('2026-11-06');
        $this->soldBy(self::FSA, $fsa, '2026-06-01');
        $handled = $this->lead('2026-11-06');
        $this->soldBy($this->joanna->pancake_name, $handled, '2026-06-01');

        $this->sync('2026-11-06');

        // Two slots: handled first, then the FSA customer; the random lead waits.
        $this->assertEquals([$handled->id => 'handled', $fsa->id => 'fsa'], $this->listOn('2026-11-06'));
        $this->assertNull($random->fresh()->assigned_to);
    }

    public function test_only_the_latest_order_counts_and_any_cra_order_rules_the_customer_out(): void
    {
        config(['exclusive_leads.daily_quota' => 5]);
        // Her FSA first, another FSA last: not hers by FSA.
        $movedOn = $this->lead('2026-11-06');
        $this->soldBy(self::FSA, $movedOn, '2026-05-01');
        $this->soldBy(self::OTHER_FSA, $movedOn, '2026-06-01');
        // Another FSA first, hers last (a canceled order after it doesn't count): hers.
        $cameBack = $this->lead('2026-11-06');
        $this->soldBy(self::OTHER_FSA, $cameBack, '2026-05-01');
        $this->soldBy(self::FSA, $cameBack, '2026-06-01');
        $this->soldBy(self::OTHER_FSA, $cameBack, '2026-07-01', status: 6);
        // A former team account sold to them once: a CRA handled them, so never hers by FSA.
        $handledBefore = $this->lead('2026-11-06');
        $this->soldBy('CRD JOANNE MACLANG', $handledBefore, '2026-04-01');
        $this->soldBy(self::FSA, $handledBefore, '2026-06-01');

        $this->sync('2026-11-06');

        $list = $this->listOn('2026-11-06');
        $this->assertSame('random', $list[$movedOn->id]);
        $this->assertSame('fsa', $list[$cameBack->id]);
        $this->assertNotSame('fsa', $list[$handledBefore->id] ?? null);
    }

    public function test_the_segmentation_assignment_and_fill_keep_her_fsa_customers_for_her(): void
    {
        config(['segmentation.max_leads_per_cra' => 5]);
        $unowned = $this->lead('2026-11-06');
        $this->soldBy(self::OTHER_FSA, $unowned, '2026-06-01');
        $hersToday = $this->lead('2026-11-06');
        $this->soldBy(self::FSA, $hersToday, '2026-06-01');
        $hersInPool = $this->lead('2026-11-02');
        $this->soldBy(self::FSA, $hersInPool, '2026-06-01');

        $day = CarbonImmutable::parse('2026-11-06');
        app(LeadGenerator::class)->assign($day);
        app(BacklogFill::class)->fill($day, collect([$this->regina]));

        $this->assertSame($this->regina->id, $unowned->fresh()->assigned_to);
        $this->assertNull($hersToday->fresh()->assigned_to);
        $this->assertNull($hersInPool->fresh()->assigned_to);
    }

    public function test_the_month_holds_her_fsa_customers_before_random_leads(): void
    {
        config(['exclusive_leads.daily_quota' => 1, 'exclusive_leads.month_target' => 3, 'exclusive_leads.auto_hold' => 1000]);
        // Older random leads come first in the pool, yet the FSA customer is held ahead of them.
        $randoms = collect([1, 2, 3])->map(fn () => $this->lead('2026-11-02'));
        $fsa = $this->lead('2026-11-03');
        $this->soldBy(self::FSA, $fsa, '2026-06-01');

        $this->sync('2026-11-06');

        $handled = [...array_keys($this->listOn('2026-11-06')), ...ExclusiveReservedLead::pluck('lead_id')->all()];
        $this->assertContains($fsa->id, $handled);
        $this->assertSame('fsa', ExclusiveReservedLead::where('lead_id', $fsa->id)->value('source') ?? $this->listOn('2026-11-06')[$fsa->id]);
        $this->assertCount(3, $handled);
        $this->assertCount(2, array_intersect($handled, $randoms->pluck('id')->all()));
    }

    public function test_a_buddy_sale_makes_the_customer_hers_only_on_a_cra_or_unpublished_page(): void
    {
        $onCraPage = $this->lead('2026-11-06');
        $this->soldBy(self::FSA, $onCraPage, '2026-06-01');
        $byPageName = $this->lead('2026-11-06');
        $this->soldBy(self::FSA, $byPageName, '2026-06-01', pageId: null, pageName: ' clear sight  HUB');
        $unpublishedPage = $this->lead('2026-11-06');
        $this->soldBy(self::FSA, $unpublishedPage, '2026-06-01', pageId: '2002');
        $otherPage = $this->lead('2026-11-06');
        $this->soldBy(self::FSA, $otherPage, '2026-06-01', pageId: '9999', pageName: 'Madam Mystic');
        $noPage = $this->lead('2026-11-06');
        $this->soldBy(self::FSA, $noPage, '2026-06-01', pageId: null);
        // Her buddy sold on a CRA page first, then on another page last: the latest order rules her out.
        $movedPage = $this->lead('2026-11-06');
        $this->soldBy(self::FSA, $movedPage, '2026-05-01');
        $this->soldBy(self::FSA, $movedPage, '2026-06-01', pageId: '9999');

        $owners = app(ExclusiveFsaCustomers::class)->for(collect([$onCraPage, $byPageName, $unpublishedPage, $otherPage, $noPage, $movedPage])
            ->map(fn (Lead $lead) => LeadGenerator::normalizePhone($lead->phone_number))->all());

        $this->assertSame([
            LeadGenerator::normalizePhone($onCraPage->phone_number) => $this->joanna->id,
            LeadGenerator::normalizePhone($byPageName->phone_number) => $this->joanna->id,
            LeadGenerator::normalizePhone($unpublishedPage->phone_number) => $this->joanna->id,
        ], $owners);
    }

    public function test_the_recheck_takes_untouched_off_page_buddy_leads_off_her_from_buddy_only(): void
    {
        config(['exclusive_leads.fsd_accounts_only_from' => '2026-11-01', 'exclusive_leads.keep_listed_before' => null]);
        $day = CarbonImmutable::parse('2026-11-06');
        $listed = function (Lead $lead) use ($day): Lead {
            $lead->forceFill(['assigned_to' => $this->joanna->id, 'listed_on' => $day->toDateString()])->save();
            ExclusiveListLead::create(['user_id' => $this->joanna->id, 'list_date' => $day->toDateString(), 'lead_id' => $lead->id, 'source' => ExclusiveLeads::FSA]);

            return $lead;
        };
        $offPage = $listed($this->lead('2026-11-06'));
        $this->soldBy(self::FSA, $offPage, '2026-06-01', pageId: '9999');
        $contacted = $listed($this->lead('2026-11-06'));
        $this->soldBy(self::FSA, $contacted, '2026-06-01', pageId: '9999');
        $contacted->forceFill(['contact_time' => now()])->save();
        $onPage = $listed($this->lead('2026-11-06'));
        $this->soldBy(self::FSA, $onPage, '2026-06-01');
        // Another CRA's customer: an older rule's group, which the buddy cleanup leaves alone.
        $reginas = $listed($this->lead('2026-11-06'));
        $this->soldBy($this->regina->pancake_name, $reginas, '2026-06-01');
        $heldOffPage = $this->lead('2026-11-10');
        $this->soldBy(self::FSA, $heldOffPage, '2026-06-01', pageId: '9999');
        ExclusiveReservedLead::create(['user_id' => $this->joanna->id, 'month' => '2026-11-01', 'lead_id' => $heldOffPage->id, 'source' => ExclusiveLeads::FSA]);

        $exclusive = app(ExclusiveLeads::class);
        $found = $exclusive->recheck($this->joanna, $day);

        $this->assertSame([$offPage->id], $found[ExclusiveLeads::FSD_NOT_BUDDY]->pluck('lead.id')->all());
        $this->assertSame([$heldOffPage->id], $found[ExclusiveLeads::FSD_HELD_NOT_BUDDY]->pluck('lead.id')->all());

        $this->assertSame([$reginas->id], $found[ExclusiveLeads::OWNED_UNTOUCHED]->pluck('lead.id')->all());

        $this->assertSame(2, $exclusive->applyRecheck($this->joanna, $day, $found, [ExclusiveLeads::FSD_NOT_BUDDY, ExclusiveLeads::FSD_HELD_NOT_BUDDY]));
        $this->assertSame($this->joanna->id, $reginas->fresh()->assigned_to);
        $this->assertNull($offPage->fresh()->assigned_to);
        $this->assertFalse(ExclusiveListLead::where('lead_id', $offPage->id)->exists());
        $this->assertFalse(ExclusiveReservedLead::where('lead_id', $heldOffPage->id)->exists());
        // A contacted lead never moves, and a buddy customer on a CRA page stays hers.
        $this->assertSame($this->joanna->id, $contacted->fresh()->assigned_to);
        $this->assertSame($this->joanna->id, $onPage->fresh()->assigned_to);
    }

    public function test_a_supervisor_adds_and_removes_an_fsa_account_and_the_customer_follows(): void
    {
        $lead = $this->lead('2026-11-06');
        $this->soldBy(self::OTHER_FSA, $lead, '2026-06-01');
        $this->actingAs($this->supervisor);

        $this->post(route('settings.exclusive-leads.fsa-accounts.store', $this->joanna), ['seller_name' => self::OTHER_FSA])->assertRedirect()->assertSessionHas('status');
        $account = ExclusiveFsaAccount::where('user_id', $this->joanna->id)->where('seller_name', self::OTHER_FSA)->firstOrFail();
        $this->assertSame($this->supervisor->id, $account->set_by);
        $this->sync('2026-11-06');
        $this->assertSame('fsa', $this->listOn('2026-11-06')[$lead->id]);

        $this->delete(route('settings.exclusive-leads.fsa-accounts.destroy', $account))->assertRedirect();
        $this->assertDatabaseMissing('exclusive_fsa_accounts', ['id' => $account->id]);
        $this->assertSame([], app(LeadGenerator::class)->ownersFor([LeadGenerator::normalizePhone($lead->phone_number)])['fsa']);
    }

    public function test_only_a_pancake_fsa_account_can_be_added_and_each_account_goes_to_one_cra(): void
    {
        $lead = $this->lead('2026-11-06');
        $this->soldBy($this->regina->pancake_name, $lead, '2026-06-01');
        $this->soldBy(self::FSA, $this->lead('2026-11-06'), '2026-06-02');
        $this->actingAs($this->supervisor);

        foreach (['NOBODY', $this->regina->pancake_name] as $notFsa) {
            $this->post(route('settings.exclusive-leads.fsa-accounts.store', $this->joanna), ['seller_name' => $notFsa])
                ->assertSessionHasErrors(['seller_name' => 'Pick an FSA account from the list: it has to be a Pancake seller that is not a CRD account.']);
        }
        // Joanna has it already: another CRA, even one set up ahead of their move, can't have it too.
        $this->post(route('settings.exclusive-leads.fsa-accounts.store', $this->regina), ['seller_name' => self::FSA])
            ->assertSessionHasErrors(['seller_name' => self::FSA." is already Joanna Rose's. Remove it there first."]);

        $this->assertSame([self::FSA], ExclusiveFsaAccount::pluck('seller_name')->all());
    }

    public function test_only_those_allowed_can_change_the_fsa_accounts(): void
    {
        $account = ExclusiveFsaAccount::firstOrFail();

        $this->post(route('settings.exclusive-leads.fsa-accounts.store', $this->joanna), ['seller_name' => self::FSA])->assertRedirect(route('login'));
        // Another CRA can't touch Joanna's buddies.
        $this->actingAs($this->regina)->delete(route('settings.exclusive-leads.fsa-accounts.destroy', $account))->assertForbidden();
        $this->put(route('settings.exclusive-leads.fsa-accounts.main', $account))->assertForbidden();
        $this->post(route('settings.exclusive-leads.fsa-accounts.store', $this->joanna), ['seller_name' => self::FSA])->assertForbidden();

        $this->assertDatabaseHas('exclusive_fsa_accounts', ['id' => $account->id]);
    }

    public function test_the_settings_dialog_lists_her_fsa_accounts(): void
    {
        $this->actingAs($this->supervisor)->get(route('exclusive-leads.index'))
            ->assertOk()
            ->assertSeeInOrder(['Buddy accounts (1)', self::FSA, 'Add']);
    }

    public function test_a_supervisor_makes_an_account_her_main_buddy_and_she_has_only_one(): void
    {
        $first = ExclusiveFsaAccount::firstOrFail();
        $second = ExclusiveFsaAccount::create(['user_id' => $this->joanna->id, 'seller_name' => self::OTHER_FSA]);
        $reginas = ExclusiveFsaAccount::create(['user_id' => $this->regina->id, 'seller_name' => 'ALDEN DIMAYUGA2', 'is_main' => true]);

        $this->actingAs($this->regina)->put(route('settings.exclusive-leads.fsa-accounts.main', $first))->assertForbidden();
        $this->actingAs($this->supervisor)->put(route('settings.exclusive-leads.fsa-accounts.main', $first))->assertRedirect()->assertSessionHas('status');
        $this->put(route('settings.exclusive-leads.fsa-accounts.main', $second))->assertRedirect();

        $this->assertFalse($first->fresh()->is_main);
        $this->assertTrue($second->fresh()->is_main);
        $this->assertTrue($reginas->fresh()->is_main);
        $this->get(route('exclusive-leads.index'))->assertSeeInOrder([self::OTHER_FSA, 'Main', self::FSA]);
    }

    public function test_a_cra_adds_makes_main_and_removes_her_own_buddy_accounts(): void
    {
        $this->soldBy(self::OTHER_FSA, $this->lead('2026-11-06'), '2026-06-01');
        $this->actingAs($this->joanna);

        $this->post(route('settings.exclusive-leads.fsa-accounts.store', $this->joanna), ['seller_name' => self::OTHER_FSA])->assertRedirect()->assertSessionHas('status');
        $added = ExclusiveFsaAccount::where('seller_name', self::OTHER_FSA)->firstOrFail();
        $this->assertSame([$this->joanna->id, $this->joanna->id], [$added->user_id, $added->set_by]);

        $this->put(route('settings.exclusive-leads.fsa-accounts.main', $added))->assertRedirect();
        $this->assertTrue($added->fresh()->is_main);

        $this->delete(route('settings.exclusive-leads.fsa-accounts.destroy', $added))->assertRedirect();
        $this->assertDatabaseMissing('exclusive_fsa_accounts', ['id' => $added->id]);
    }

    public function test_a_cra_sees_only_her_own_buddy_accounts_without_the_pos_tag(): void
    {
        ExclusiveFsaAccount::create(['user_id' => $this->regina->id, 'seller_name' => 'ALDEN DIMAYUGA2']);

        $this->actingAs($this->joanna)->get(route('exclusive-leads.index'))
            ->assertOk()
            ->assertSee('Your buddy accounts')
            ->assertSeeInOrder(['Buddy accounts (1)', self::FSA, 'Add'])
            ->assertDontSee('ALDEN DIMAYUGA2')
            ->assertDontSee('Save tag');
    }
}
