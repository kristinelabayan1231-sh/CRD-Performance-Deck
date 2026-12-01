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
use App\Services\HighValueCustomers;
use App\Services\PancakeClient;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The owner-by-orders rule (PR #227) is undone: a High AOV / VIP customer stays with the CRA saved from their first
 * qualifying order. Case: order #1394873, saved as July's, Lhea handled the latest order; it is July's.
 */
class ExclusiveOwnerRuleUndoTest extends TestCase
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
            'exclusive_leads.fsd_accounts_only_from' => null]);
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

    public function test_the_saved_high_aov_cra_wins_over_the_owner_by_orders(): void
    {
        $this->assertSame([self::PHONE => $this->july->id], app(HighValueCustomers::class)->crasFor([self::PHONE]));
    }

    public function test_the_undo_gives_back_the_saved_cra_leads_holds_and_tags(): void
    {
        // What the rule did: the saved CRA moved to Lhea (logged), a lead and a hold went to her, her tag replaced July's.
        CustomerAccount::where('phone_key', self::PHONE)->update(['assigned_cra_id' => $this->lhea->id]);
        DB::table('high_value_cra_changes')->insert(['phone_key' => self::PHONE, 'from_cra_id' => $this->july->id, 'to_cra_id' => $this->lhea->id,
            'created_at' => now(), 'updated_at' => now()]);
        $untouched = $this->lead(['assigned_to' => $this->lhea->id]);
        ExclusiveListLead::create(['user_id' => $this->lhea->id, 'list_date' => '2026-12-01', 'lead_id' => $untouched->id, 'source' => 'high_value']);
        $worked = $this->lead(['order_id' => '1394873', 'assigned_to' => $this->lhea->id, 'status' => 'active', 'contact_date' => '2026-12-01']);
        $held = $this->lead(['order_id' => 'H1', 'listed_on' => '2026-12-05']);
        ExclusiveReservedLead::create(['user_id' => $this->lhea->id, 'month' => '2026-12-01', 'lead_id' => $held->id, 'source' => 'high_value']);
        $swapped = $this->order('1394880', 'CRD JULY ANN', '2026-11-25', [4, 770]);
        $herSale = $this->order('1394881', 'CRD LHEI', '2026-11-26', [770]);
        PancakeOrder::where('pancake_order_id', '1394873')->update(['tags' => [770]]);

        $pancake = $this->mock(PancakeClient::class);
        $pancake->shouldReceive('removeOrderTag')->once()->with('1394880', 770)->andReturn(['before' => [4, 770], 'after' => [4]]);
        $pancake->shouldReceive('addOrderTag')->once()->with('1394880', 769)->andReturn(['before' => [4], 'after' => [4, 769]]);

        $this->artisan('leads:undo-owner-rule', ['--since' => '2026-11-30 00:00'])
            ->expectsOutputToContain('Untouched leads moved back: 1 (1 Lhea → July Ann)')
            ->expectsOutputToContain('Orders whose tag goes back: 1 (1 Lhea → July Ann)')
            ->assertSuccessful();
        $this->assertSame($this->lhea->id, $untouched->fresh()->assigned_to);

        $this->artisan('leads:undo-owner-rule', ['--since' => '2026-11-30 00:00', '--apply' => true])->assertSuccessful();

        $this->assertSame($this->july->id, CustomerAccount::first()->assigned_cra_id);
        $this->assertSame(0, DB::table('high_value_cra_changes')->count());
        $this->assertSame($this->july->id, $untouched->fresh()->assigned_to);
        $this->assertTrue(ExclusiveListLead::where('user_id', $this->july->id)->where('lead_id', $untouched->id)->exists());
        $this->assertSame($this->july->id, ExclusiveReservedLead::firstWhere('lead_id', $held->id)->user_id);
        $this->assertSame($this->lhea->id, $worked->fresh()->assigned_to);
        $this->assertSame([4, 769], $swapped->fresh()->tags);
        $this->assertSame([770], $herSale->fresh()->tags);
        $this->assertSame([770], PancakeOrder::firstWhere('pancake_order_id', '1394873')->tags);
    }

    public function test_a_lead_moved_back_takes_its_tag_back_even_on_an_order_unchanged_since(): void
    {
        CustomerAccount::where('phone_key', self::PHONE)->update(['assigned_cra_id' => $this->lhea->id]);
        DB::table('high_value_cra_changes')->insert(['phone_key' => self::PHONE, 'from_cra_id' => $this->july->id, 'to_cra_id' => $this->lhea->id,
            'created_at' => now(), 'updated_at' => now()]);
        $lead = $this->lead(['assigned_to' => $this->lhea->id]);
        PancakeOrder::where('pancake_order_id', '1327501')->update(['tags' => [770]]);
        $untouchedOrder = $this->order('1394882', 'CRD JULY ANN', '2026-11-27', [770]);

        $pancake = $this->mock(PancakeClient::class);
        $pancake->shouldReceive('removeOrderTag')->once()->with('1327501', 770)->andReturn(['before' => [770], 'after' => []]);
        $pancake->shouldReceive('addOrderTag')->once()->with('1327501', 769)->andReturn(['before' => [], 'after' => [769]]);

        // Only orders changed after Dec 2 count by time, so the moved-back lead's order is the one swapped.
        $this->artisan('leads:undo-owner-rule', ['--since' => '2026-12-02 00:00', '--apply' => true])->assertSuccessful();

        $this->assertSame($this->july->id, $lead->fresh()->assigned_to);
        $this->assertSame([769], PancakeOrder::firstWhere('pancake_order_id', '1327501')->tags);
        $this->assertSame([770], $untouchedOrder->fresh()->tags);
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
