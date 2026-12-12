<?php

namespace Tests\Feature;

use App\Models\CustomerAccount;
use App\Models\ExclusivePageLead;
use App\Models\ExclusiveReservedLead;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\ExclusiveLeads;
use App\Services\LeadGenerator;
use App\Services\PancakeClient;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PageLeadsTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = '261292867075132';

    private User $joanna;

    private User $regina;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-06 09:00', 'Asia/Manila'));
        config([
            'exclusive_leads.build_from' => '2026-11-06',
            'exclusive_leads.keep_listed_before' => null,
            'exclusive_leads.fsd_accounts_only_from' => null,
            'exclusive_leads.page_leads.pages' => [self::PAGE => 'Clear Eye Sight'],
        ]);
        Product::create(['name' => 'Clear Sight', 'srp' => 999, 'consumption_days' => 14]);
        $this->joanna = $this->cra('Joanna Rose', 'CRD ANNA PACLIBARE 2');
        $this->regina = $this->cra('Regina', 'CRD REJ VERGARA');
    }

    private function cra(string $name, string $pancake): User
    {
        return User::create([
            'email' => strtolower(strtok($name, ' ')).'@example.com', 'display_name' => $name, 'pancake_name' => $pancake,
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true, 'exclusive_from' => '2026-11-01',
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function pageOrder(string $phoneKey, string $day = '2025-04-10', array $extra = []): PancakeOrder
    {
        return PancakeOrder::create([
            'pancake_order_id' => (string) (500000 + ++$this->seq), 'ordered_on' => $day, 'phone_key' => $phoneKey, 'phone_number' => '0'.$phoneKey,
            'customer_name' => 'Buyer '.$this->seq, 'seller_name' => 'KIM GAN', 'status' => PancakeOrder::DELIVERED, 'total_price' => 999,
            'page_id' => self::PAGE, 'page_name' => 'Clear Eye Sight', 'items' => [['name' => 'Clear Sight', 'qty' => 1]], ...$extra,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function lead(string $listedOn, ?User $cra = null, array $extra = []): Lead
    {
        $this->seq++;

        return Lead::create([
            'order_id' => (string) (9000 + $this->seq), 'customer_name' => 'C'.$this->seq, 'phone_number' => '09170000'.str_pad((string) $this->seq, 3, '0', STR_PAD_LEFT),
            'product_name' => 'Clear Sight', 'qty' => 1, 'delivered_date' => '2026-06-01', 'consumption_days' => 14,
            'est_out_of_stock_date' => $listedOn, 'lead_type' => Lead::TYPE_FSD, 'assigned_to' => $cra?->id, ...$extra,
        ]);
    }

    private function pageLead(User $cra, string $delivered): Lead
    {
        $lead = $this->lead('2025-05-01', null, ['delivered_date' => $delivered]);
        ExclusivePageLead::create(['lead_id' => $lead->id, 'user_id' => $cra->id, 'page_id' => self::PAGE]);

        return $lead;
    }

    /**
     * @return array<int, string> lead id => source
     */
    private function joannasList(string $day): array
    {
        return app(ExclusiveLeads::class)->sourcesFor($this->joanna, CarbonImmutable::parse($day))->all();
    }

    public function test_the_dry_run_reports_the_split_and_saves_nothing(): void
    {
        $this->pageOrder('9170000001');
        $this->pageOrder('9170000002');

        $this->artisan('leads:import-page', ['page' => self::PAGE])
            ->expectsOutputToContain('Clear Eye Sight: 2 customers with a delivered order.')
            ->expectsOutputToContain('Dry run: nothing saved.')
            ->assertSuccessful();

        $this->assertSame(0, Lead::count());
        $this->assertSame(0, ExclusivePageLead::count());
    }

    public function test_the_import_splits_the_pages_customers_evenly_whoever_sold_to_them(): void
    {
        foreach (['9170000001', '9170000002', '9170000003', '9170000004'] as $phone) {
            $this->pageOrder($phone);
        }
        // Sold by Joanna's own account on the page: still split.
        $this->pageOrder('9170000005', '2025-05-20', ['seller_name' => 'CRD ANNA PACLIBARE 2']);

        $this->artisan('leads:import-page', ['page' => self::PAGE, '--apply' => true])->assertSuccessful();

        $this->assertSame(5, Lead::whereNull('assigned_to')->count());
        $shares = ExclusivePageLead::where('page_id', self::PAGE)->get()->countBy('user_id');
        $this->assertEqualsCanonicalizing([3, 2], $shares->values()->all());
        $this->assertSame([$this->joanna->id, $this->regina->id], $shares->keys()->sort()->values()->all());

        // Listed on its out-of-stock day (delivered + 14 days − 1), the order day standing in for delivery.
        $lead = Lead::firstWhere('order_id', (string) 500005);
        $this->assertSame('2025-06-02', $lead->listed_on->toDateString());
        $this->assertSame('Clear Sight', $lead->product_name);
    }

    public function test_the_import_leaves_out_customers_in_the_tracker_who_bought_since_or_without_a_listed_product(): void
    {
        $inTracker = $this->pageOrder('9170000001');
        $this->lead('2026-02-01', null, ['phone_number' => '09170000001']);
        $boughtSince = $this->pageOrder('9170000002');
        PancakeOrder::create(['pancake_order_id' => 'LATER', 'ordered_on' => '2025-09-01', 'phone_key' => '9170000002', 'status' => 3, 'total_price' => 500, 'page_name' => 'Clear Sight Hub']);
        $noProduct = $this->pageOrder('9170000003', extra: ['items' => [['name' => 'Haplunas Balm', 'qty' => 1]]]);
        $otherPage = $this->pageOrder('9170000004', extra: ['page_id' => '999', 'page_name' => 'Clear Sight Hub']);
        $wanted = $this->pageOrder('9170000005');

        $this->artisan('leads:import-page', ['page' => self::PAGE, '--apply' => true])->assertSuccessful();

        foreach ([$inTracker, $boughtSince, $noProduct, $otherPage] as $order) {
            $this->assertFalse(Lead::where('order_id', $order->pancake_order_id)->exists());
        }
        $this->assertTrue(Lead::where('order_id', $wanted->pancake_order_id)->exists());
    }

    public function test_a_high_value_customer_keeps_their_cra_instead_of_being_split(): void
    {
        $vip = $this->pageOrder('9170000001');
        CustomerAccount::create(['phone_key' => '9170000001', 'assigned_cra_id' => $this->joanna->id]);

        $this->artisan('leads:import-page', ['page' => self::PAGE, '--apply' => true])->assertSuccessful();

        $lead = Lead::firstWhere('order_id', $vip->pancake_order_id);
        $this->assertNull($lead->assigned_to);
        $this->assertFalse(ExclusivePageLead::where('lead_id', $lead->id)->exists());
    }

    public function test_running_the_import_again_adds_nothing_twice(): void
    {
        $this->pageOrder('9170000001');

        $this->artisan('leads:import-page', ['page' => self::PAGE, '--apply' => true])->assertSuccessful();
        $this->artisan('leads:import-page', ['page' => self::PAGE, '--apply' => true])->assertSuccessful();

        $this->assertSame(1, Lead::count());
        $this->assertSame(1, ExclusivePageLead::count());
    }

    public function test_fill_page_ids_takes_in_the_pages_orders_saved_without_a_page_id(): void
    {
        $unsaved = $this->pageOrder('9170000001', extra: ['page_id' => null, 'page_name' => null]);
        $otherPage = $this->pageOrder('9170000002', extra: ['page_id' => '999', 'page_name' => 'Clear Sight Hub']);
        $this->mock(PancakeClient::class)->shouldReceive('orderNumbersOnPage')
            ->andReturnUsing(fn (string $pageId, CarbonImmutable $month) => $month->format('Y-m') === '2025-04'
                ? [$unsaved->pancake_order_id, $otherPage->pancake_order_id]
                : []);

        $this->artisan('leads:import-page', ['page' => self::PAGE, '--fill-page-ids' => true, '--apply' => true])
            ->expectsOutputToContain('Filled the page ID on 1 orders.')
            ->assertSuccessful();

        $this->assertSame(self::PAGE, $unsaved->fresh()->page_id);
        $this->assertSame('999', $otherPage->fresh()->page_id);
        $this->assertTrue(Lead::where('order_id', $unsaved->pancake_order_id)->exists());
    }

    public function test_an_unknown_page_is_refused(): void
    {
        $this->artisan('leads:import-page', ['page' => '123'])->assertFailed();
    }

    public function test_her_list_takes_the_daily_share_of_her_page_leads_newest_first_then_the_usual_leads(): void
    {
        config(['exclusive_leads.daily_quota' => 4, 'exclusive_leads.page_leads.daily_share' => 2]);
        $older = $this->pageLead($this->joanna, '2025-03-01');
        $newest = $this->pageLead($this->joanna, '2025-05-20');
        $newer = $this->pageLead($this->joanna, '2025-05-10');
        $reginas = $this->pageLead($this->regina, '2025-05-25');
        $random = collect(range(1, 3))->map(fn () => $this->lead('2026-11-06'));

        app(ExclusiveLeads::class)->syncCra($this->joanna->fresh(), CarbonImmutable::parse('2026-11-06'));

        $list = $this->joannasList('2026-11-06');
        $this->assertSame([$newest->id => 'page', $newer->id => 'page'], array_filter($list, fn (string $source) => $source === 'page'));
        $this->assertCount(2, array_filter($list, fn (string $source) => $source === 'random'));
        // The rest of her share waits for later days, and Regina's share is never hers.
        $this->assertNull($older->fresh()->assigned_to);
        $this->assertNull($reginas->fresh()->assigned_to);
        $this->assertFalse(ExclusiveReservedLead::whereIn('lead_id', [$older->id, $reginas->id])->exists());
        $this->assertSame(1, $random->filter(fn (Lead $lead) => $lead->fresh()->assigned_to === null)->count());
    }

    public function test_an_untouched_page_lead_stays_with_her_even_when_another_cra_owns_the_customer(): void
    {
        config(['exclusive_leads.build_from' => '2026-11-05']);
        $lead = $this->pageLead($this->joanna, '2025-05-01');
        $exclusive = app(ExclusiveLeads::class);
        $exclusive->syncCra($this->joanna->fresh(), CarbonImmutable::parse('2026-11-05'));
        $this->assertSame('page', $this->joannasList('2026-11-05')[$lead->id]);

        // Regina has since handled the customer twice: the most orders make them hers.
        foreach ([1, 2] as $ignored) {
            PancakeOrder::create(['pancake_order_id' => 'H'.++$this->seq, 'ordered_on' => '2025-01-01', 'seller_name' => 'CRD REJ VERGARA',
                'phone_key' => LeadGenerator::normalizePhone($lead->phone_number), 'status' => 3, 'total_price' => 300]);
        }
        $exclusive->syncCra($this->joanna->fresh(), CarbonImmutable::parse('2026-11-06'));

        $this->assertSame($this->joanna->id, $lead->fresh()->assigned_to);
        $this->assertSame('leftover', $this->joannasList('2026-11-06')[$lead->id]);
    }
}
