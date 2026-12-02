<?php

namespace Tests\Feature;

use App\Models\ExclusiveFsaAccount;
use App\Models\ExclusiveListLead;
use App\Models\ExclusiveOldTag;
use App\Models\ExclusivePeriod;
use App\Models\ExclusiveReservedLead;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\CvrTracker;
use App\Services\ExclusiveLeads;
use App\Services\ExclusiveLeadTagging;
use App\Services\LeadGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Supervisors move CRAs between the Segmentation Tracker and the Exclusive Lead Tracker from a date; earlier days keep
 * the tracker the CRA worked on. Each exclusive CRA has their own POS tag, and from fsd_accounts_only_from their FSD
 * leads come only from their FSD accounts.
 */
class ExclusiveMovesTest extends TestCase
{
    use RefreshDatabase;

    private User $joanna;

    private User $regina;

    private User $lhea;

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
            'exclusive_leads.fsd_accounts_only_from' => null,
        ]);
        Product::create(['name' => 'Pterygium', 'srp' => 499]);
        $this->joanna = $this->cra('Joanna Rose', 'CRD ANNA PACLIBARE 2', '2026-11-01', 749);
        $this->regina = $this->cra('Regina', 'CRD REJ VERGARA');
        $this->lhea = $this->cra('Lhea', 'CRD LHEI');
        $this->supervisor = User::create(['email' => 'lead@example.com', 'display_name' => 'Lead', 'role_id' => Role::firstWhere('slug', Role::CRA_SUPERVISOR)->id, 'is_active' => true]);
    }

    private function cra(string $name, string $pancake, ?string $exclusiveFrom = null, ?int $tag = null): User
    {
        return User::create([
            'email' => strtolower(strtok($name, ' ')).'@example.com', 'display_name' => $name, 'pancake_name' => $pancake,
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true, 'exclusive_from' => $exclusiveFrom,
            'exclusive_tag_id' => $tag, 'exclusive_tag_name' => $tag ? "Tag {$tag}" : null,
        ]);
    }

    private function lead(string $day, ?User $cra = null, array $extra = []): Lead
    {
        $this->seq++;

        return Lead::create([
            'order_id' => (string) (9000 + $this->seq), 'customer_name' => 'C'.$this->seq, 'phone_number' => '09170000'.str_pad((string) $this->seq, 3, '0', STR_PAD_LEFT),
            'product_name' => 'Pterygium', 'qty' => 1, 'delivered_date' => '2026-06-01', 'consumption_days' => 30,
            'est_out_of_stock_date' => $day, 'lead_type' => Lead::TYPE_CRD, 'assigned_to' => $cra?->id, ...$extra,
        ]);
    }

    /**
     * @return list<int> ids of these leads the Segmentation Tracker shows
     */
    private function inSegmentation(Lead ...$leads): array
    {
        return Lead::inSegmentationTracker()->whereIn('id', array_map(fn (Lead $lead) => $lead->id, $leads))->orderBy('id')->pluck('id')->all();
    }

    public function test_a_move_planned_for_a_later_day_changes_only_the_days_from_then(): void
    {
        $before = $this->lead('2026-11-09', $this->regina, ['listed_on' => '2026-11-09']);
        $after = $this->lead('2026-11-11', $this->regina, ['listed_on' => '2026-11-11']);

        $this->actingAs($this->supervisor)->post(route('settings.exclusive-leads.store', $this->regina), ['effective_on' => '2026-11-10'])
            ->assertSessionHas('status', 'Regina moves to the Exclusive Lead Tracker from Nov 10, 2026.');

        $regina = $this->regina->fresh();
        $this->assertSame('2026-11-10', $regina->exclusive_from->toDateString());
        $this->assertFalse($regina->isExclusiveOn(CarbonImmutable::parse('2026-11-09')));
        $this->assertTrue($regina->isExclusiveOn(CarbonImmutable::parse('2026-11-10')));
        // Until then she works on the Segmentation Tracker as before.
        $this->assertContains($this->regina->id, LeadGenerator::segmentationCras()->pluck('id'));
        $this->assertSame([$before->id], $this->inSegmentation($before, $after));
        $this->assertSame([], ExclusiveListLead::where('user_id', $this->regina->id)->pluck('lead_id')->all());

        // A past day would change what is done: refused.
        $this->post(route('settings.exclusive-leads.store', $this->lhea), ['effective_on' => '2026-11-05'])->assertSessionHasErrors('effective_on');
        $this->assertNull($this->lhea->fresh()->exclusive_from);
    }

    public function test_from_the_start_date_the_cras_figures_come_from_the_exclusive_lead_tracker(): void
    {
        $this->actingAs($this->supervisor)->post(route('settings.exclusive-leads.store', $this->regina), ['effective_on' => '2026-11-06']);
        $regina = $this->regina->fresh();

        // CVR Tracker splits her sales into Exclusive and Normal from her first day, as Joanna's.
        $this->assertNull(app(CvrTracker::class)->day($regina, CarbonImmutable::parse('2026-11-05'))['summary']['split']);
        $this->assertNotNull(app(CvrTracker::class)->day($regina, CarbonImmutable::parse('2026-11-06'))['summary']['split']);
        $this->assertNotContains($this->regina->id, LeadGenerator::segmentationCras()->pluck('id'));
    }

    public function test_moving_back_keeps_the_exclusive_days_and_moving_in_again_files_them(): void
    {
        $early = $this->lead('2026-11-03', $this->joanna, ['listed_on' => '2026-11-03']);
        $between = $this->lead('2026-11-09', $this->joanna, ['listed_on' => '2026-11-09']);
        $late = $this->lead('2026-11-13', $this->joanna, ['listed_on' => '2026-11-13']);
        ExclusiveReservedLead::create(['user_id' => $this->joanna->id, 'month' => '2026-11-01', 'lead_id' => $this->lead('2026-11-20')->id, 'source' => ExclusiveLeads::FSA]);

        $this->actingAs($this->supervisor)->delete(route('settings.exclusive-leads.destroy', $this->joanna), ['effective_on' => '2026-11-08'])
            ->assertSessionHas('status', 'Joanna Rose moves back to the Segmentation Tracker from Nov 8, 2026. Their leads and earlier days stay as they were.');

        $joanna = $this->joanna->fresh();
        $this->assertSame(['2026-11-01', '2026-11-07'], [$joanna->exclusive_from->toDateString(), $joanna->exclusive_until->toDateString()]);
        $this->assertTrue($joanna->isExclusiveOn(CarbonImmutable::parse('2026-11-07')));
        $this->assertFalse($joanna->isExclusiveOn(CarbonImmutable::parse('2026-11-08')));
        // Still hers until then: what is held for her days stays.
        $this->assertSame(1, ExclusiveReservedLead::where('user_id', $this->joanna->id)->count());

        $this->travelTo(CarbonImmutable::parse('2026-11-09 09:00', 'Asia/Manila'));
        app(ExclusiveLeads::class)->sync(CarbonImmutable::parse('2026-11-09'));
        $this->assertSame(0, ExclusiveReservedLead::where('user_id', $this->joanna->id)->count());

        $this->post(route('settings.exclusive-leads.store', $this->joanna), ['effective_on' => '2026-11-12'])->assertSessionHas('status');

        $joanna = $this->joanna->fresh();
        $this->assertSame(['2026-11-12', null], [$joanna->exclusive_from->toDateString(), $joanna->exclusive_until]);
        $this->assertSame([['2026-11-01', '2026-11-07']], ExclusivePeriod::where('user_id', $joanna->id)->get()
            ->map(fn (ExclusivePeriod $period) => [$period->starts_on->toDateString(), $period->ends_on->toDateString()])->all());
        $this->assertTrue($joanna->isExclusiveOn(CarbonImmutable::parse('2026-11-03')));
        $this->assertFalse($joanna->isExclusiveOn(CarbonImmutable::parse('2026-11-09')));
        $this->assertTrue($joanna->isExclusiveOn(CarbonImmutable::parse('2026-11-13')));
        $this->assertSame([$between->id], $this->inSegmentation($early, $between, $late));
        $this->assertTrue(User::exclusiveOn(CarbonImmutable::parse('2026-11-03'))->whereKey($joanna->id)->exists());
        $this->assertFalse(User::exclusiveOn(CarbonImmutable::parse('2026-11-09'))->whereKey($joanna->id)->exists());
    }

    public function test_moving_back_a_cra_whose_move_had_not_started_cancels_it(): void
    {
        $this->actingAs($this->supervisor)->post(route('settings.exclusive-leads.store', $this->regina), ['effective_on' => '2026-11-10']);
        $this->delete(route('settings.exclusive-leads.destroy', $this->regina), ['effective_on' => '2026-11-08'])->assertSessionHas('status');

        $this->assertNull($this->regina->fresh()->exclusive_from);
        $this->assertNull($this->regina->fresh()->exclusive_until);
        $this->assertSame([], $this->regina->fresh()->exclusiveStints());
    }

    public function test_move_all_moves_every_cra_not_on_the_exclusive_lead_tracker(): void
    {
        $disabled = $this->cra('Rose-An', 'CRD ROSE');
        $disabled->update(['is_active' => false]);

        $this->actingAs($this->supervisor)->post(route('settings.exclusive-leads.store-all'), ['effective_on' => '2026-12-01'])
            ->assertSessionHas('status', 'Regina and Lhea move to the Exclusive Lead Tracker from Dec 1, 2026.');

        $this->assertSame('2026-12-01', $this->regina->fresh()->exclusive_from->toDateString());
        $this->assertSame('2026-12-01', $this->lhea->fresh()->exclusive_from->toDateString());
        $this->assertSame('2026-11-01', $this->joanna->fresh()->exclusive_from->toDateString());
        $this->assertTrue($this->regina->fresh()->isOnExclusiveTracker());
        // A disabled CRA isn't moved, and isn't listed in Settings.
        $this->assertNull($disabled->fresh()->exclusive_from);
        $this->get(route('exclusive-leads.index'))->assertOk()->assertDontSee('Rose-An');

        $this->actingAs($this->joanna)->post(route('settings.exclusive-leads.store-all'), ['effective_on' => '2026-12-01'])->assertForbidden();
    }

    public function test_each_cra_has_their_own_pos_tag_and_two_cras_cannot_share_one(): void
    {
        PancakeOrder::create(['pancake_order_id' => 'OLD1', 'ordered_on' => '2026-11-01', 'phone_key' => '9170000999', 'status' => 3, 'total_price' => 100, 'tags' => [801]]);

        $this->actingAs($this->supervisor)->put(route('settings.exclusive-leads.tag', $this->regina), ['exclusive_tag_id' => 801, 'exclusive_tag_name' => 'CRD - REJ (EXCLUSIVE LEADS)'])
            ->assertSessionHas('status', "Regina's POS tag is CRD - REJ (EXCLUSIVE LEADS).");
        $this->assertSame(['id' => 801, 'name' => 'CRD - REJ (EXCLUSIVE LEADS)'], $this->regina->fresh()->exclusiveTag());
        // Orders tagged before it was set never pull a lead.
        $this->assertTrue(ExclusiveOldTag::where('pancake_order_id', 'OLD1')->exists());

        $this->put(route('settings.exclusive-leads.tag', $this->lhea), ['exclusive_tag_id' => 749, 'exclusive_tag_name' => 'Copy'])->assertSessionHasErrors('exclusive_tag_id');
        $this->put(route('settings.exclusive-leads.tag', $this->lhea), ['exclusive_tag_id' => config('segmentation.conversion_tags.segmentation'), 'exclusive_tag_name' => 'Seg'])->assertSessionHasErrors('exclusive_tag_id');
        $this->assertNull($this->lhea->fresh()->exclusive_tag_id);

        // The tag sync looks after each exclusive CRA with a tag, each with their own.
        $this->post(route('settings.exclusive-leads.store', $this->regina), ['effective_on' => '2026-11-06']);
        $tagged = app(ExclusiveLeadTagging::class)->taggedCras(CarbonImmutable::parse('2026-11-06'));
        $this->assertSame([$this->joanna->id, $this->regina->id], $tagged->pluck('id')->sort()->values()->all());
        $this->assertSame(801, ExclusiveLeadTagging::tagIdFor($this->regina->fresh()));
    }

    public function test_an_fsd_account_can_be_set_before_the_cras_move(): void
    {
        PancakeOrder::create(['pancake_order_id' => 'F1', 'ordered_on' => '2026-10-01', 'seller_name' => 'FRANCIS GONZALES', 'phone_key' => '9170000998', 'status' => 3, 'total_price' => 100]);

        $this->actingAs($this->supervisor)->post(route('settings.exclusive-leads.fsa-accounts.store', $this->regina), ['seller_name' => 'FRANCIS GONZALES'])
            ->assertSessionHas('status');

        $this->assertDatabaseHas('exclusive_fsa_accounts', ['user_id' => $this->regina->id, 'seller_name' => 'FRANCIS GONZALES']);
    }

    public function test_from_the_cutoff_fsd_leads_come_only_from_the_cras_fsd_accounts(): void
    {
        config(['exclusive_leads.daily_quota' => 3]);
        $randomBefore = $this->lead('2026-11-06', null, ['lead_type' => Lead::TYPE_FSD]);

        app(ExclusiveLeads::class)->syncCra($this->joanna->fresh(), CarbonImmutable::parse('2026-11-06'));
        $this->assertSame([$randomBefore->id => ExclusiveLeads::RANDOM], app(ExclusiveLeads::class)->sourcesFor($this->joanna, CarbonImmutable::parse('2026-11-06'))->all());

        config(['exclusive_leads.fsd_accounts_only_from' => '2026-11-07']);
        $this->travelTo(CarbonImmutable::parse('2026-11-07 09:00', 'Asia/Manila'));
        $randomAfter = $this->lead('2026-11-07', null, ['lead_type' => Lead::TYPE_FSD]);

        app(ExclusiveLeads::class)->syncCra($this->joanna->fresh(), CarbonImmutable::parse('2026-11-07'));

        $this->assertArrayNotHasKey($randomAfter->id, app(ExclusiveLeads::class)->sourcesFor($this->joanna, CarbonImmutable::parse('2026-11-07'))->all());
        $this->assertNull($randomAfter->fresh()->assigned_to);
        $this->assertFalse(ExclusiveReservedLead::where('source', ExclusiveLeads::RANDOM)->exists());
        // The lead she already had stays hers.
        $this->assertSame($this->joanna->id, $randomBefore->fresh()->assigned_to);
    }

    public function test_the_buddy_system_set_up_removes_accounts_with_no_leads_and_marks_each_main_buddy(): void
    {
        $july = $this->cra('July Ann', 'CRD JULY ANN');
        foreach ([[$this->joanna, ['KIM GAN', 'E JAY FACUN', 'SH PIO', 'FRANCIS GONZALES']], [$july, ['RONATO RUSSELL', 'QUEENCESS RECTO', 'ARNECILLA MARSHA ANGELA JOY', 'JOANA MONTECILLO']],
            [$this->regina, ['BRIE DLPRD', 'ANGEL MIRADOR']], [$this->lhea, ['CLARICE DALONDONAN', 'BRYAN INSIGNE', 'MANLAPAZ BRYAN']]] as [$cra, $sellers]) {
            foreach ($sellers as $seller) {
                ExclusiveFsaAccount::create(['user_id' => $cra->id, 'seller_name' => $seller]);
            }
        }

        $migration = require database_path('migrations/2026_12_02_102540_set_up_exclusive_buddy_system.php');
        $migration->up();
        $migration->up();

        $this->assertEqualsCanonicalizing(['KIM GAN', 'FRANCIS GONZALES', 'RONATO RUSSELL', 'JOANA MONTECILLO', 'ANGEL MIRADOR', 'ALDEN DIMAYUGA2', 'CLARICE DALONDONAN', 'MANLAPAZ BRYAN'],
            ExclusiveFsaAccount::pluck('seller_name')->all());
        $this->assertSame([
            $this->joanna->id => 'KIM GAN', $this->regina->id => 'ALDEN DIMAYUGA2', $this->lhea->id => 'CLARICE DALONDONAN', $july->id => 'RONATO RUSSELL',
        ], ExclusiveFsaAccount::where('is_main', true)->orderBy('user_id')->pluck('seller_name', 'user_id')->all());
    }

    public function test_the_dec_1_set_up_gives_each_cra_their_tag_and_fsd_accounts_and_moves_them_in(): void
    {
        $july = $this->cra('July Ann', 'CRD JULY ANN');
        ExclusiveFsaAccount::create(['user_id' => $this->joanna->id, 'seller_name' => 'SHEI']);
        ExclusiveFsaAccount::create(['user_id' => $this->joanna->id, 'seller_name' => 'KIM GAN']);
        $this->travelTo(CarbonImmutable::parse('2026-12-01 10:00', 'Asia/Manila'));

        (require database_path('migrations/2026_11_30_161344_set_up_all_cras_on_exclusive_leads.php'))->up();

        foreach ([[$this->regina, 768], [$july, 769], [$this->lhea, 770]] as [$cra, $tag]) {
            $cra = $cra->fresh();
            $this->assertSame($tag, (int) $cra->exclusive_tag_id);
            $this->assertSame('2026-12-01', $cra->exclusive_from->toDateString());
            $this->assertFalse($cra->isExclusiveOn(CarbonImmutable::parse('2026-11-30')));
        }
        $this->assertSame(749, (int) $this->joanna->fresh()->exclusive_tag_id);
        $this->assertSame('2026-11-01', $this->joanna->fresh()->exclusive_from->toDateString());
        $this->assertFalse(ExclusiveFsaAccount::where('seller_name', 'SHEI')->exists());
        $this->assertSame(10, ExclusiveFsaAccount::where('user_id', $this->joanna->id)->count());
        $this->assertSame(11, ExclusiveFsaAccount::where('user_id', $july->id)->count());
        $this->assertSame(10, ExclusiveFsaAccount::where('user_id', $this->regina->id)->count());
        $this->assertSame(15, ExclusiveFsaAccount::where('user_id', $this->lhea->id)->count());

        // Running it again changes nothing.
        (require database_path('migrations/2026_11_30_161344_set_up_all_cras_on_exclusive_leads.php'))->up();
        $this->assertSame(46, ExclusiveFsaAccount::count());
    }

    public function test_the_month_view_lists_the_months_leads_listed_then_upcoming(): void
    {
        $listed = $this->lead('2026-11-06', $this->joanna, ['customer_name' => 'Listed Customer', 'listed_on' => '2026-11-06']);
        ExclusiveListLead::create(['user_id' => $this->joanna->id, 'list_date' => '2026-11-06', 'lead_id' => $listed->id, 'source' => ExclusiveLeads::HANDLED]);
        $held = $this->lead('2026-11-20', null, ['customer_name' => 'Held Customer']);
        ExclusiveReservedLead::create(['user_id' => $this->joanna->id, 'month' => '2026-11-01', 'lead_id' => $held->id, 'source' => ExclusiveLeads::FSA]);

        $this->actingAs($this->supervisor)->get(route('exclusive-leads.index', ['cra' => $this->joanna->id, 'goals' => 'month']))
            ->assertOk()
            ->assertSee('showing 2 of 2')
            ->assertSeeInOrder(['Listed Customer', 'Pending', 'Held Customer', 'Upcoming'])
            ->assertDontSee('Whole month');

        // The day view doesn't read the month's list.
        $this->get(route('exclusive-leads.index', ['cra' => $this->joanna->id]))->assertOk()->assertViewHas('monthList', null);
    }
}
