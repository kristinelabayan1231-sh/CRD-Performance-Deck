<?php

namespace Tests\Feature;

use App\Models\ExclusiveFsaAccount;
use App\Models\ExclusiveListLead;
use App\Models\ExclusivePageLead;
use App\Models\ExclusiveReservedLead;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\PancakePage;
use App\Models\Product;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\User;
use App\Services\ExclusiveLeads;
use App\Services\LeadGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Warmer leads for Lhea (Dec 10, 2026): a free buddy's customers (FRANCIS GONZALES) dealt out evenly to every exclusive
 * CRA and set aside for them, and Lhea's own customers freshest first. No lead another CRA has is ever moved.
 */
class ExclusiveWarmLeadsTest extends TestCase
{
    use RefreshDatabase;

    private const FREE_BUDDY = 'FRANCIS GONZALES';

    private const CRA_PAGE = '1001';

    private const OTHER_PAGE = '3003';

    private User $joanna;

    private User $regina;

    private User $lhea;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-06 09:00', 'Asia/Manila'));
        config([
            'exclusive_leads.build_from' => '2026-11-06',
            'exclusive_leads.keep_listed_before' => null,
            'exclusive_leads.quota_overrides' => [],
            'exclusive_leads.page_leads.pages' => ['2002' => 'Clear Eye Sight'],
            'exclusive_leads.shared_buddies.accounts' => [self::FREE_BUDDY],
            'exclusive_leads.freshest_first.cras' => [],
        ]);
        Product::create(['name' => 'Pterygium', 'srp' => 499, 'consumption_days' => 14]);
        Product::create(['name' => 'GINSENG SERUM', 'srp' => 499, 'consumption_days' => 14]);
        PancakePage::create(['name' => 'Pterygium Eye Repair Drops', 'page_id' => self::CRA_PAGE, 'access_token' => 'token']);
        $this->joanna = $this->cra('Joanna Rose', 'CRD ANNA PACLIBARE 2');
        $this->regina = $this->cra('Regina', 'CRD REJ VERGARA');
        $this->lhea = $this->cra('Lhea', 'CRD LHEI');
    }

    private function cra(string $name, string $pancake): User
    {
        return User::create([
            'email' => strtolower(strtok($name, ' ')).'@example.com', 'display_name' => $name, 'pancake_name' => $pancake,
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true, 'exclusive_from' => '2026-11-01',
        ]);
    }

    /**
     * A customer's lead (one number per customer unless $phone is given).
     *
     * @param  array<string, mixed>  $extra
     */
    private function lead(string $delivered, array $extra = [], ?string $phone = null): Lead
    {
        $this->seq++;

        return Lead::create([
            'order_id' => (string) (9000 + $this->seq), 'customer_name' => 'Customer '.$this->seq,
            'phone_number' => $phone ?? '09170000'.str_pad((string) $this->seq, 3, '0', STR_PAD_LEFT),
            'product_name' => 'Pterygium', 'qty' => 1, 'delivered_date' => $delivered, 'consumption_days' => 14,
            'est_out_of_stock_date' => '2026-11-06', 'listed_on' => '2026-11-06', 'lead_type' => Lead::TYPE_FSD, ...$extra,
        ]);
    }

    private function soldBy(string $seller, Lead $lead, string $on, string $pageId = self::CRA_PAGE, int $status = 3): void
    {
        PancakeOrder::create(['pancake_order_id' => 'P'.++$this->seq, 'ordered_on' => $on, 'ordered_at' => $on.' 02:00:00', 'seller_name' => $seller,
            'phone_key' => LeadGenerator::normalizePhone($lead->phone_number), 'status' => $status, 'total_price' => 999, 'page_id' => $pageId]);
    }

    /** A free buddy's customer, delivered on $delivered. */
    private function freeBuddyCustomer(string $delivered): Lead
    {
        $lead = $this->lead($delivered);
        $this->soldBy(self::FREE_BUDDY, $lead, $delivered);

        return $lead;
    }

    /**
     * @return array<int, int> lead id => CRA id, of the free buddy's split
     */
    private function split(): array
    {
        return ExclusivePageLead::where('page_id', 'buddy:'.self::FREE_BUDDY)->pluck('user_id', 'lead_id')->all();
    }

    /**
     * @return array<int, string> lead id => source
     */
    private function listOf(User $cra): array
    {
        return app(ExclusiveLeads::class)->sourcesFor($cra, CarbonImmutable::parse('2026-11-06'))->all();
    }

    public function test_a_free_buddys_customers_are_dealt_out_evenly_newest_delivery_first_after_a_dry_run(): void
    {
        $newest = $this->freeBuddyCustomer('2026-10-20');
        $second = $this->freeBuddyCustomer('2026-10-10');
        $third = $this->freeBuddyCustomer('2026-09-01');
        $oldest = $this->freeBuddyCustomer('2026-05-01');

        $this->artisan('leads:split-shared-buddy')->expectsOutputToContain('Dry run')->assertSuccessful();
        $this->assertSame([], $this->split());

        $this->artisan('leads:split-shared-buddy', ['--apply' => true])->assertSuccessful();

        // In turn, newest first: one each, then the fourth to the CRA with the fewest (the first on a tie).
        $this->assertEquals([
            $newest->id => $this->joanna->id, $second->id => $this->regina->id, $third->id => $this->lhea->id, $oldest->id => $this->joanna->id,
        ], $this->split());
        // Set aside, not handed out: they wait in the pool for each CRA's daily share.
        $this->assertNull($newest->fresh()->assigned_to);
    }

    public function test_customers_a_cra_already_has_stay_where_they_are_and_only_the_free_buddys_own_customers_are_dealt(): void
    {
        // A lead of Regina's, and an open one of the same customer: the customer stays out, both leads where they are.
        $reginas = $this->freeBuddyCustomer('2026-10-01');
        $reginas->update(['assigned_to' => $this->regina->id]);
        $sameCustomer = $this->lead('2026-10-15', [], $reginas->phone_number);
        // Held for Joanna's days ahead.
        $held = $this->freeBuddyCustomer('2026-10-02');
        ExclusiveReservedLead::create(['user_id' => $this->joanna->id, 'month' => '2026-11-01', 'lead_id' => $held->id, 'source' => 'random']);
        // Someone else sold their latest order.
        $movedOn = $this->freeBuddyCustomer('2026-10-03');
        $this->soldBy('KIM GAN', $movedOn, '2026-10-10');
        // Sold on a page no CRA covers.
        $offPage = $this->lead('2026-10-04');
        $this->soldBy(self::FREE_BUDDY, $offPage, '2026-10-04', self::OTHER_PAGE);
        // A CRA account sold to them once.
        $handled = $this->freeBuddyCustomer('2026-10-05');
        $this->soldBy('CRD REJ VERGARA', $handled, '2026-03-01');
        $free = $this->freeBuddyCustomer('2026-10-06');

        $this->artisan('leads:split-shared-buddy', ['--apply' => true])->assertSuccessful();

        $this->assertSame([$free->id], array_keys($this->split()));
        $this->assertSame($this->regina->id, $reginas->fresh()->assigned_to);
        $this->assertNull($sameCustomer->fresh()->assigned_to);
        $this->assertSame($this->joanna->id, ExclusiveReservedLead::where('lead_id', $held->id)->value('user_id'));
    }

    public function test_running_again_adds_nothing_twice_new_leads_follow_their_cra_and_the_nightly_run_waits_for_the_first_split(): void
    {
        $customer = $this->freeBuddyCustomer('2026-10-20');

        $this->artisan('leads:split-shared-buddy', ['--apply' => true, '--nightly' => true])->assertSuccessful();
        $this->assertSame([], $this->split());

        $this->artisan('leads:split-shared-buddy', ['--apply' => true])->assertSuccessful();
        $this->artisan('leads:split-shared-buddy', ['--apply' => true, '--nightly' => true])->assertSuccessful();
        $this->assertSame([$customer->id => $this->joanna->id], $this->split());

        // Their next lead goes to the same CRA, while two newer customers fill the other two shares.
        $next = $this->lead('2026-10-30', ['order_id' => 'N1'], $customer->phone_number);
        $this->freeBuddyCustomer('2026-10-21');
        $this->freeBuddyCustomer('2026-10-22');
        $this->artisan('leads:split-shared-buddy', ['--apply' => true, '--nightly' => true])->assertSuccessful();

        $split = $this->split();
        $this->assertSame($this->joanna->id, $split[$next->id]);
        $this->assertEqualsCanonicalizing([$this->joanna->id, $this->joanna->id, $this->regina->id, $this->lhea->id], array_values($split));
    }

    public function test_a_cras_list_takes_their_free_buddy_share_before_old_page_leads(): void
    {
        config(['exclusive_leads.daily_quota' => 1, 'exclusive_leads.page_leads.daily_share' => 1]);
        $oldPage = $this->lead('2025-05-01');
        ExclusivePageLead::create(['lead_id' => $oldPage->id, 'user_id' => $this->joanna->id, 'page_id' => '2002']);
        $shared = $this->lead('2026-10-01');
        ExclusivePageLead::create(['lead_id' => $shared->id, 'user_id' => $this->joanna->id, 'page_id' => 'buddy:'.self::FREE_BUDDY]);

        app(ExclusiveLeads::class)->syncCra($this->joanna->fresh(), CarbonImmutable::parse('2026-11-06'));

        $this->assertSame([$shared->id => 'shared'], $this->listOf($this->joanna));
        $this->assertNull($oldPage->fresh()->assigned_to);
    }

    public function test_lheas_fresh_own_customers_are_swapped_in_for_her_oldest_held_leads_and_other_cras_keep_theirs(): void
    {
        config(['exclusive_leads.freshest_first.cras' => [$this->lhea->id], 'exclusive_leads.auto_hold' => 2,
            'exclusive_leads.daily_quota' => 1, 'exclusive_leads.page_leads.daily_share' => 0]);
        ExclusiveFsaAccount::create(['user_id' => $this->lhea->id, 'seller_name' => 'CLARICE DALONDONAN']);
        ExclusiveFsaAccount::create(['user_id' => $this->regina->id, 'seller_name' => 'ALDEN DIMAYUGA2']);

        $hold = function (User $cra, string $buddy, string $delivered): Lead {
            $lead = $this->lead($delivered, ['listed_on' => '2026-11-01']);
            $this->soldBy($buddy, $lead, $delivered);
            ExclusiveReservedLead::create(['user_id' => $cra->id, 'month' => '2026-11-01', 'lead_id' => $lead->id, 'source' => 'fsa']);

            return $lead;
        };
        $lheaOldest = $hold($this->lhea, 'CLARICE DALONDONAN', '2025-06-01');
        $lheaOlder = $hold($this->lhea, 'CLARICE DALONDONAN', '2025-07-01');
        $reginaOldest = $hold($this->regina, 'ALDEN DIMAYUGA2', '2025-06-01');
        $reginaOlder = $hold($this->regina, 'ALDEN DIMAYUGA2', '2025-07-01');
        // Fresh customers of each, due on an earlier day: only a hold brings them onto a list.
        $lheaFresh = $this->lead('2026-10-20', ['listed_on' => '2026-11-01']);
        $this->soldBy('CLARICE DALONDONAN', $lheaFresh, '2026-10-20');
        $reginaFresh = $this->lead('2026-10-20', ['listed_on' => '2026-11-01']);
        $this->soldBy('ALDEN DIMAYUGA2', $reginaFresh, '2026-10-20');

        $exclusive = app(ExclusiveLeads::class);
        $exclusive->syncCra($this->lhea->fresh(), CarbonImmutable::parse('2026-11-06'));
        $exclusive->syncCra($this->regina->fresh(), CarbonImmutable::parse('2026-11-06'));

        // Lhea: the fresh customer, due on an earlier day, swapped into her held leads and first on her list; her old
        // held leads stay hers (held again for the days ahead).
        $this->assertSame([$lheaFresh->id => 'fsa'], $this->listOf($this->lhea));
        $this->assertEqualsCanonicalizing([$lheaOldest->id, $lheaOlder->id], ExclusiveReservedLead::where('user_id', $this->lhea->id)->pluck('lead_id')->all());
        // Regina: as before, her oldest held lead first and nothing swapped; her fresh customer is only held for later.
        $this->assertSame([$reginaOldest->id => 'fsa'], $this->listOf($this->regina));
        $this->assertTrue(ExclusiveReservedLead::where('lead_id', $reginaOlder->id)->where('user_id', $this->regina->id)->exists());
        $this->assertNull($reginaFresh->fresh()->assigned_to);
    }

    public function test_lheas_list_shows_the_newest_deliveries_first_and_ginseng_serum_last(): void
    {
        config(['exclusive_leads.freshest_first.cras' => [$this->lhea->id]]);
        $listed = function (string $name, string $product, string $delivered): void {
            $lead = $this->lead($delivered, ['customer_name' => $name, 'product_name' => $product, 'assigned_to' => $this->lhea->id, 'lead_type' => Lead::TYPE_CRD]);
            ExclusiveListLead::create(['user_id' => $this->lhea->id, 'list_date' => '2026-11-06', 'lead_id' => $lead->id, 'source' => 'handled']);
        };
        $listed('Aaron Ginseng', 'GINSENG SERUM', '2026-10-30');
        $listed('Bella Older', 'Pterygium', '2026-08-01');
        $listed('Carlo Fresh', 'Pterygium', '2026-10-25');

        $this->actingAs($this->lhea)->get(route('exclusive-leads.index', ['date' => '2026-11-06']))->assertOk()
            ->assertSeeInOrder(['Carlo Fresh', 'Bella Older', 'Aaron Ginseng']);
    }

    public function test_lheas_phone_texts_ginseng_serum_customers_after_the_others_and_other_cras_keep_their_order(): void
    {
        config(['exclusive_leads.freshest_first.cras' => [$this->lhea->id]]);
        $ginseng = Product::firstWhere('name', 'GINSENG SERUM');
        $pterygium = Product::firstWhere('name', 'Pterygium');
        $text = fn (User $cra, Product $product, string $runOut) => RestockReminder::create([
            'phone_key' => '91700'.str_pad((string) ++$this->seq, 5, '0', STR_PAD_LEFT), 'phone_number' => '0917000000'.$this->seq, 'customer_name' => 'C', 'product_id' => $product->id,
            'products' => $product->name, 'customer_type' => 'repeat', 'run_out_on' => $runOut, 'remind_on' => '2026-11-06', 'kind' => RestockReminder::REMINDER,
            'follow_up_number' => 0, 'user_id' => $cra->id, 'status' => RestockReminder::PENDING, 'message' => 'Hi',
        ])->id;
        $today = CarbonImmutable::parse('2026-11-06');
        $order = fn (User $cra) => RestockReminder::where('user_id', $cra->id)->orderByPriorityFor($today, $cra)->orderBy('id')->pluck('id')->all();

        $lheaGinseng = $text($this->lhea, $ginseng, '2026-11-05');
        $lheaPterygium = $text($this->lhea, $pterygium, '2026-10-01');
        $reginaGinseng = $text($this->regina, $ginseng, '2026-11-05');
        $reginaPterygium = $text($this->regina, $pterygium, '2026-10-01');

        $this->assertSame([$lheaPterygium, $lheaGinseng], $order($this->lhea));
        $this->assertSame([$reginaGinseng, $reginaPterygium], $order($this->regina));
    }
}
