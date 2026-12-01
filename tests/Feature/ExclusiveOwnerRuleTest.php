<?php

namespace Tests\Feature;

use App\Models\CustomerAccount;
use App\Models\ExclusiveListLead;
use App\Models\ExclusiveReservedLead;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\ExclusiveLeadTagging;
use App\Services\HighValueCustomers;
use App\Services\PancakeClient;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Since 2026-12-01 (customers.high_value_follows_owner): a High AOV / VIP customer belongs to their own CRA by orders
 * (most orders, the last CRA when level) over the CRA saved from their first qualifying order. Case: order #1394873,
 * saved as July's, Lhea handled the latest order.
 */
class ExclusiveOwnerRuleTest extends TestCase
{
    use RefreshDatabase;

    private User $july;

    private User $lhea;

    private int $seq = 0;

    private const PHONE = '9667239623';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00', 'Asia/Manila'));
        config(['services.shecom.key' => 'test-key', 'exclusive_leads.quota_overrides' => [], 'exclusive_leads.build_from' => '2026-11-01',
            'exclusive_leads.fsd_accounts_only_from' => null, 'customers.high_value_follows_owner' => true]);
        Product::create(['name' => 'Pterygium', 'srp' => 499]);
        $this->july = $this->cra('July Ann', 'CRD JULY ANN', 769);
        $this->lhea = $this->cra('Lhea', 'CRD LHEI', 770);

        // One order each; Lhea's is the latest. Saved as July's High AOV customer from her first qualifying order.
        $this->order('1327501', 'CRD JULY ANN', '2026-07-08');
        $this->order('1394873', 'CRD LHEI', '2026-11-20');
        CustomerAccount::create(['phone_key' => self::PHONE, 'assigned_cra_id' => $this->july->id, 'assigned_at' => now()]);
    }

    private function cra(string $name, string $pancake, int $tag): User
    {
        return User::create([
            'email' => strtolower(strtok($name, ' ')).'@example.com', 'display_name' => $name, 'pancake_name' => $pancake,
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true, 'exclusive_from' => '2026-12-01',
            'exclusive_tag_id' => $tag, 'exclusive_tag_name' => "Tag {$tag}",
        ]);
    }

    private function order(string $number, string $seller, string $day, array $tags = []): PancakeOrder
    {
        return PancakeOrder::create(['pancake_order_id' => $number, 'ordered_on' => $day, 'ordered_at' => $day.' 02:00:00', 'seller_name' => $seller,
            'phone_key' => self::PHONE, 'status' => 3, 'total_price' => 1100, 'tags' => $tags]);
    }

    private function lead(array $extra = []): Lead
    {
        $this->seq++;

        return Lead::create([
            'order_id' => '1327501', 'customer_name' => 'Jayson', 'phone_number' => '0'.self::PHONE,
            'product_name' => 'Pterygium', 'qty' => 1, 'delivered_date' => '2026-07-12', 'consumption_days' => 30,
            'est_out_of_stock_date' => '2026-12-01', 'listed_on' => '2026-12-01', 'lead_type' => Lead::TYPE_CRD, ...$extra,
        ]);
    }

    public function test_the_owner_by_orders_wins_over_the_saved_high_aov_cra_unless_set_by_hand_or_switched_off(): void
    {
        $highValue = app(HighValueCustomers::class);
        $this->assertSame([self::PHONE => $this->lhea->id], $highValue->crasFor([self::PHONE]));

        config(['customers.high_value_follows_owner' => false]);
        $this->assertSame([self::PHONE => $this->july->id], $highValue->crasFor([self::PHONE]));

        config(['customers.high_value_follows_owner' => true]);
        CustomerAccount::where('phone_key', self::PHONE)->update(['cra_set_by_hand' => true]);
        $this->assertSame([self::PHONE => $this->july->id], $highValue->crasFor([self::PHONE]));
    }

    public function test_aligning_the_saved_cras_is_logged_and_can_be_put_back(): void
    {
        $highValue = app(HighValueCustomers::class);

        $this->assertSame(1, $highValue->alignToOwners(false));
        $this->assertSame($this->july->id, CustomerAccount::first()->assigned_cra_id);

        $this->assertSame(1, $highValue->alignToOwners());
        $this->assertSame($this->lhea->id, CustomerAccount::first()->assigned_cra_id);
        $this->assertSame(1, DB::table('high_value_cra_changes')->where('from_cra_id', $this->july->id)->where('to_cra_id', $this->lhea->id)->count());

        $this->artisan('customers:restore-high-value-cras')->assertFailed();
        config(['customers.high_value_follows_owner' => false]);
        $this->artisan('customers:restore-high-value-cras')->assertSuccessful();
        $this->assertSame($this->july->id, CustomerAccount::first()->assigned_cra_id);
        $this->assertSame(0, DB::table('high_value_cra_changes')->count());
    }

    public function test_the_rebuild_moves_an_untouched_lead_to_its_owner_and_leaves_a_contacted_one(): void
    {
        $lead = $this->lead(['assigned_to' => $this->july->id]);
        ExclusiveListLead::create(['user_id' => $this->july->id, 'list_date' => '2026-12-01', 'lead_id' => $lead->id, 'source' => 'high_value']);
        ExclusiveReservedLead::create(['user_id' => $this->july->id, 'month' => '2026-12-01', 'lead_id' => $this->lead(['order_id' => 'X2', 'phone_number' => '09170000001'])->id, 'source' => 'fsa']);
        $this->mock(PancakeClient::class)->shouldNotReceive('removeOrderTag');

        $this->artisan('leads:rebuild-exclusive-day')->expectsOutputToContain('July Ann: 1 untouched leads off today\'s list (1 to Lhea)')->assertSuccessful();
        $this->assertSame($this->july->id, $lead->fresh()->assigned_to);

        $this->artisan('leads:rebuild-exclusive-day', ['--apply' => true])->assertSuccessful();

        $this->assertSame($this->lhea->id, $lead->fresh()->assigned_to);
        $this->assertTrue(ExclusiveListLead::where('user_id', $this->lhea->id)->where('lead_id', $lead->id)->exists());
        $this->assertFalse(ExclusiveListLead::where('user_id', $this->july->id)->where('lead_id', $lead->id)->exists());
        $this->assertSame($this->lhea->id, CustomerAccount::first()->assigned_cra_id);
    }

    public function test_a_contacted_lead_stays_with_its_cra(): void
    {
        $lead = $this->lead(['assigned_to' => $this->july->id, 'status' => 'active', 'contact_date' => '2026-12-01']);
        ExclusiveListLead::create(['user_id' => $this->july->id, 'list_date' => '2026-12-01', 'lead_id' => $lead->id, 'source' => 'high_value']);

        $this->artisan('leads:rebuild-exclusive-day', ['--apply' => true])->assertSuccessful();

        $this->assertSame($this->july->id, $lead->fresh()->assigned_to);
    }

    public function test_a_cras_tag_on_another_cras_customer_is_swapped_unless_the_lead_there_is_hers(): void
    {
        $this->order('1394874', 'CRD LHEI', '2026-11-21', [769]);
        $mine = $this->order('1327501X', 'CRD JULY ANN', '2026-07-09', [769]);
        $this->lead(['order_id' => '1327501X', 'assigned_to' => $this->july->id, 'status' => 'active', 'contact_date' => '2026-12-01']);

        $pancake = $this->mock(PancakeClient::class);
        $pancake->shouldReceive('removeOrderTag')->once()->with('1394874', 769)->andReturn(['before' => [769], 'after' => []]);
        $pancake->shouldReceive('addOrderTag')->once()->with('1394874', 770)->andReturn(['before' => [], 'after' => [770]]);

        $tagging = app(ExclusiveLeadTagging::class);
        $cras = $tagging->taggedCras(CarbonImmutable::parse('2026-12-01'));
        $this->assertSame(['swapped' => 1, 'failed' => 0, 'found' => 1], $tagging->swapOthersTags($this->july->fresh(), $cras, 10));

        $this->assertSame([770], PancakeOrder::firstWhere('pancake_order_id', '1394874')->tags);
        $this->assertSame([769], $mine->fresh()->tags);
    }

    public function test_a_lead_a_cra_had_before_the_keep_day_stays_with_them(): void
    {
        // On Lhea's list before exclusive_leads.keep_listed_before, though the rules now make the customer July's (saved
        // High AOV CRA, with the owner-by-orders switch off here).
        config(['customers.high_value_follows_owner' => false]);
        $lead = $this->lead(['assigned_to' => $this->lhea->id]);
        ExclusiveListLead::create(['user_id' => $this->lhea->id, 'list_date' => '2026-11-30', 'lead_id' => $lead->id, 'source' => 'handled']);
        ExclusiveListLead::create(['user_id' => $this->lhea->id, 'list_date' => '2026-12-01', 'lead_id' => $lead->id, 'source' => 'leftover']);

        $this->artisan('leads:rebuild-exclusive-day', ['--apply' => true])->assertSuccessful();

        $this->assertSame($this->lhea->id, $lead->fresh()->assigned_to);
    }

    public function test_leads_moved_off_a_cra_in_a_window_are_given_back_when_untouched(): void
    {
        $back = $this->lead(['assigned_to' => $this->lhea->id]);
        $worked = $this->lead(['order_id' => 'W1', 'phone_number' => '09170000009', 'assigned_to' => $this->lhea->id]);
        foreach ([$back, $worked] as $lead) {
            $lead->transferTo($this->july, null, CarbonImmutable::parse('2026-12-01'));
            ExclusiveListLead::create(['user_id' => $this->july->id, 'list_date' => '2026-12-01', 'lead_id' => $lead->id, 'source' => 'high_value']);
        }
        $worked->fresh()->forceFill(['status' => 'active', 'contact_date' => '2026-12-01'])->save();

        $args = ['cra' => 'Lhea', '--after' => now()->subMinute()->toDateTimeString(), '--before' => now()->addMinute()->toDateTimeString()];
        $this->artisan('leads:return-exclusive-moves', $args)->expectsOutputToContain('2 leads moved off in the window, 1 still untouched')->assertSuccessful();
        $this->assertSame($this->july->id, $back->fresh()->assigned_to);

        $this->artisan('leads:return-exclusive-moves', [...$args, '--apply' => true])->assertSuccessful();

        $this->assertSame($this->lhea->id, $back->fresh()->assigned_to);
        $this->assertTrue(ExclusiveListLead::where('user_id', $this->lhea->id)->where('lead_id', $back->id)->where('source', 'leftover')->exists());
        $this->assertFalse(ExclusiveListLead::where('user_id', $this->july->id)->where('lead_id', $back->id)->exists());
        $this->assertSame($this->july->id, $worked->fresh()->assigned_to);
    }
}
