<?php

namespace Tests\Feature;

use App\Models\CvrOrderEntry;
use App\Models\ExclusiveListLead;
use App\Models\Lead;
use App\Models\PancakeEngagement;
use App\Models\PancakeOrder;
use App\Models\PancakePage;
use App\Models\Role;
use App\Models\User;
use App\Services\ConversionBreakdown;
use App\Services\CraPerformance;
use App\Services\ExclusiveLeads;
use App\Services\LeadGenerator;
use App\Services\PancakeSync;
use App\Services\PosLeads;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class ConversionBreakdownTest extends TestCase
{
    use RefreshDatabase;

    private const BROADCAST = 397;

    private const SEGMENTATION = 398;

    private User $owner;

    private int $seq = 0;

    /** Staff rows the fake engagement API returns. */
    private array $engagements = [];

    /** Orders the fake POS API returns. */
    private array $orders = [];

    /** Orders the fake POS API returns for "changed on this day" (updateStatus=updated_at). */
    private array $changed = [];

    /** Orders the fake POS order search returns (search=<order number>), as Pancake has them now. */
    private array $current = [];

    /** Whether the fake engagement API fails. */
    private bool $engagementsDown = false;

    /** Whether the fake POS order search refuses every lookup. */
    private bool $searchDown = false;

    /** Orders the fake Shecom (Logistics) orders API returns, each as one Retention row; null makes it fail. */
    private ?array $sales = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.shecom.key' => 'test-key',
            'services.shecom.product_cost_key' => 'orders-key',
            'services.pancake.key' => 'pos-key',
            'services.pancake.shop_id' => '1',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-10-01 18:00', 'Asia/Manila'));
        $this->owner = User::create(['email' => 'kristinelabayan1231@gmail.com', 'role_id' => Role::superAdmin()->id, 'is_active' => true]);
        PancakePage::create(['name' => 'Trusted Eye Care', 'page_id' => '1001', 'access_token' => 'page-token']);

        Http::fake(function (Request $request) {
            // One order opened by number: Pancake answers with no permission when it has no such order.
            if (preg_match('#/orders/(\d+)\?#', $request->url(), $match)) {
                $order = collect($this->current)->first(fn (array $order) => (string) ($order['display_id'] ?? $order['id']) === $match[1]);

                return $order
                    ? Http::response(['success' => true, 'data' => [...$order, 'id' => $match[1]]])
                    : Http::response(['success' => false, 'message' => 'You do not have permission to view this order']);
            }

            return match (true) {
                str_contains($request->url(), 'updateStatus=updated_at') => Http::response(['success' => true, 'total_pages' => 1, 'data' => $this->changed]),
                str_contains($request->url(), 'search=') => $this->searchDown
                    ? Http::response(['success' => false, 'message' => 'Unauthorized'], 401)
                    : Http::response(['success' => true, 'total_pages' => 1, 'data' => array_values(array_filter(
                        $this->current, fn (array $order) => str_contains($request->url(), 'search='.($order['display_id'] ?? $order['id']).'&')
                    ))]),
                str_contains($request->url(), 'pos.pages.fm') => Http::response(['success' => true, 'total_pages' => 1, 'data' => $this->orders]),
                str_contains($request->url(), 'pages/2002/statistics/customer_engagements') => Http::response(['message' => 'Server internal error'], 500),
                str_contains($request->url(), 'customer_engagements') => $this->engagementsDown
                    ? Http::response(['success' => false], 500)
                    : Http::response(['success' => true, 'users_engagements' => $this->engagements]),
                str_contains($request->url(), 'external/v1/orders') => $this->sales === null
                    ? Http::response(['error' => 'down'], 500)
                    : Http::response(['rows' => array_map(fn (array $order) => [
                        'orderId' => $order['order_id'], 'dept' => 'retention', 'totalSales' => (float) $order['sales'], 'status' => 'Delivered', 'productCost' => null,
                    ], $this->sales)]),
                default => Http::response(['count' => 0, 'stock_outs' => []]),
            };
        });
        app(LeadGenerator::class)->generate(Lead::today());
    }

    private function cra(string $name, ?string $pancake): User
    {
        return User::create([
            'email' => strtolower($name).'@example.com', 'display_name' => $name, 'pancake_name' => $pancake,
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true,
        ]);
    }

    private function lead(User $cra, string $day = '2026-10-01'): Lead
    {
        $this->seq++;

        return Lead::create([
            'order_id' => "o{$this->seq}", 'customer_name' => "Customer {$this->seq}", 'phone_number' => '0917000'.str_pad((string) $this->seq, 4, '0', STR_PAD_LEFT),
            'product_name' => 'Pterygium Drops', 'qty' => 1, 'delivered_date' => '2026-09-01', 'consumption_days' => 30,
            'est_out_of_stock_date' => $day, 'lead_type' => Lead::TYPE_CRD, 'assigned_to' => $cra->id, 'assigned_at' => now(),
        ]);
    }

    private function order(string $seller, array $tags, float $total, int $status = 2): array
    {
        $this->seq++;

        // 2026-10-01 10:00 UTC = 6 PM in Manila.
        return [
            'id' => 360301022569000 + $this->seq, 'display_id' => 9000 + $this->seq, 'inserted_at' => '2026-10-01T10:00:00.000000',
            'status' => $status, 'status_name' => 'confirmed', 'bill_phone_number' => '0999000'.$this->seq, 'bill_full_name' => 'Buyer',
            'total_price' => $total, 'account_name' => 'Trusted Eye Care', 'tags' => $tags,
            'assigning_seller' => ['id' => 'seller-'.md5($seller), 'name' => $seller],
        ];
    }

    public function test_numbers_follow_the_report_rules(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $other = $this->cra('Regina', 'CRD Rej Vergara');

        $this->lead($lhea);
        $this->lead($lhea);
        $this->lead($lhea);
        $this->lead($lhea);
        $this->lead($lhea, '2026-09-30');
        $this->lead($other);

        $this->engagements = [
            ['user_id' => 'u-lhea', 'name' => 'CRD  LHEI', 'total_engagement' => 20],
            ['user_id' => 'u-rej', 'name' => 'CRD Rej Vergara', 'total_engagement' => 9],
        ];
        $this->orders = [
            // Broadcast: two orders; Pancake sends the seller name with its own spacing and casing.
            $this->order('CRD Lhei', [self::BROADCAST, 17], 1000),
            $this->order('CRD  LHEI', [self::BROADCAST], 799),
            // Segmentation: one order, plus one with both tags (counts as segmentation).
            $this->order('CRD Lhei', [self::SEGMENTATION, 431], 1500),
            $this->order('CRD Lhei', [self::BROADCAST, self::SEGMENTATION], 500),
            // Canceled: in gross sales (every status), not in the order counts.
            $this->order('CRD Lhei', [self::SEGMENTATION], 819, status: 6),
            // Not counted at all: deleted, untagged, and another CRA's tagged order.
            $this->order('CRD Lhei', [self::SEGMENTATION], 999, status: 7),
            $this->order('CRD Lhei', [17], 999),
            $this->order('CRD Rej Vergara', [self::BROADCAST], 2000),
        ];

        app(PancakeSync::class)->sync(Lead::today());

        $day = app(ConversionBreakdown::class)->days(collect([$lhea]), Lead::today(), Lead::today())[$lhea->id]['2026-10-01'];

        $this->assertSame(2, $day['bc_orders']);
        $this->assertSame(2, $day['sc_orders']);
        $this->assertSame(20, $day['engagements']);
        // 4 assigned leads + 5 added from her POS sales (the sync records them), as the Segmentation Tracker counts them.
        $this->assertSame(4, Lead::where('assigned_to', $lhea->id)->withoutPosSales()->whereDate('est_out_of_stock_date', '2026-10-01')->count());
        $this->assertSame(9, $day['leads']);
        $this->assertEqualsWithDelta(1799.0, $day['bc_gross'], 0.001);
        $this->assertEqualsWithDelta(2819.0, $day['sc_gross'], 0.001);
        $this->assertEqualsWithDelta(4618.0, $day['gross'], 0.001);
        $this->assertEqualsWithDelta(2 / 20, $day['bc_rate'], 1e-9);
        $this->assertEqualsWithDelta(2 / 9, $day['sc_rate'], 1e-9);
        $this->assertEqualsWithDelta(4 / 29, $day['total_rate'], 1e-9);
    }

    public function test_with_a_working_date_leads_are_the_paired_lead_day_and_results_stay_on_the_real_day(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        // Saved on Oct 1 with start Sept 2: the tracker is on Sept 1 today, a 30-day gap.
        WorkingDate::startTomorrow(CarbonImmutable::parse('2026-09-02'));
        $this->lead($lhea, '2026-09-01');
        $this->lead($lhea, '2026-09-01');
        $this->lead($lhea, '2026-09-01');
        $this->lead($lhea, '2026-10-01');

        $this->assertTrue(Lead::today()->isSameDay('2026-09-01'));
        $day = app(ConversionBreakdown::class)->days(collect([$lhea]), CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-01'))[$lhea->id]['2026-10-01'];
        $this->assertSame(3, $day['leads']);

        // Conversion opens on the real date; the working-date banner is only on the tracker.
        $this->actingAs($this->owner)->get(route('conversion.index'))->assertOk()->assertSee('Oct 1')->assertDontSee('Working date:');

        // The dashboard shows results by the real date (October to date: Oct 1), labelled with the lead days they come from.
        $this->actingAs($this->owner)->get(route('dashboard'))->assertOk()
            ->assertSee('leads from Sep 1')
            ->assertSee('lead day Tue, Sep 1');

        // One month or range moves every section: results on Sep 29–30, leads on the paired lead days Aug 30–31.
        $this->actingAs($this->owner)->get(route('dashboard', ['from' => '2026-09-29', 'to' => '2026-09-30']))->assertOk()
            ->assertSee('leads from Aug 30–31')
            ->assertSee('lead days Aug 30–31');
        // September picked: the whole month.
        $this->actingAs($this->owner)->get(route('dashboard', ['month' => '2026-09']))->assertOk()
            ->assertSee('CRD monthly goal (Gross Sales) · September 2026');
        // No future months or days.
        $this->actingAs($this->owner)->get(route('dashboard', ['month' => '2026-11']))->assertSessionHasErrors('month');
        $this->actingAs($this->owner)->get(route('dashboard', ['from' => '2026-10-02']))->assertSessionHasErrors('from');
    }

    public function test_an_exclusive_cras_leads_are_the_trackers_day_not_the_whole_carried_over_pile(): void
    {
        config([
            'exclusive_leads.quota_overrides' => [],
            'exclusive_leads.build_from' => '2026-09-01',
            'exclusive_leads.flat_month_from' => '2026-09-01',
            'exclusive_leads.leftover_split_from' => '2027-01-01',
            'exclusive_leads.daily_quota' => 4,
            'exclusive_leads.month_target' => 1000,
        ]);
        $regina = $this->cra('Regina', 'CRD Regina');
        $regina->update(['exclusive_from' => '2026-09-01']);
        // Today's list: 2 new leads and 5 leftovers carried over from earlier days.
        foreach ([...array_fill(0, 2, ExclusiveLeads::RANDOM), ...array_fill(0, 5, ExclusiveLeads::LEFTOVER)] as $source) {
            $lead = $this->lead($regina);
            $lead->update(['listed_on' => '2026-10-01']);
            ExclusiveListLead::insert(['user_id' => $regina->id, 'list_date' => '2026-10-01', 'lead_id' => $lead->id, 'source' => $source]);
        }

        $today = CarbonImmutable::parse('2026-10-01');
        $day = app(ConversionBreakdown::class)->days(collect([$regina->fresh()]), $today, $today)[$regina->id]['2026-10-01'];
        $trackerDay = collect(app(ExclusiveLeads::class)->month($regina->fresh(), $today)['days'])->firstWhere('date', '2026-10-01');

        // 2 new + 2 leftovers fill the day's 4, as the tracker's calendar shows; not all 7 on the list.
        $this->assertSame(4, $trackerDay['day_leads']);
        $this->assertSame(4, $day['leads']);
    }

    public function test_a_cras_gross_sales_open_the_orders_that_add_up_to_it(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $regina = $this->cra('Regina', 'CRD Rej Vergara');
        $make = fn (string $id, string $seller, ?string $type, float $total, int $status = 2, string $at = '2026-10-01 02:00:00') => PancakeOrder::create([
            'pancake_order_id' => $id, 'ordered_on' => '2026-10-01', 'ordered_at' => $at, 'seller_name' => $seller, 'customer_name' => "Buyer {$id}",
            'page_name' => 'Trusted Eye Care', 'status' => $status, 'total_price' => $total, 'conversion_type' => $type,
        ]);
        // S1 was created first (9:15 AM Manila), B1 later (2:30 PM): listed in that order.
        $make('B1', 'CRD LHEI', PancakeOrder::BROADCAST, 1000, at: '2026-10-01 06:30:00');
        $make('S1', 'CRD LHEI', PancakeOrder::SEGMENTATION, 2000, at: '2026-10-01 01:15:00');
        $make('S2', 'CRD LHEI', PancakeOrder::SEGMENTATION, 5000, status: 6);       // canceled: in gross sales too (10 AM)
        $make('U1', 'CRD LHEI', null, 7000);                                         // untagged
        $make('R1', 'CRD REJ VERGARA', PancakeOrder::SEGMENTATION, 3000);            // another CRA

        $url = route('conversion.cra-orders', ['cra' => $lhea, 'from' => '2026-10-01', 'to' => '2026-10-01']);
        $this->actingAs($this->owner)->get(route('conversion.index'))->assertOk()
            ->assertSee('data-cra-orders="'.e($url).'"', false)
            ->assertViewHas('rows', fn ($rows) => $rows->firstWhere('cra.id', $lhea->id)['now']['gross'] == 8000);

        $this->actingAs($this->owner)->get($url)->assertOk()
            // Adds up to the ₱8,000 gross sales shown for Lhea, the canceled order included.
            ->assertSeeInOrder(['Lhea', '3 orders', 'Gross BC', '₱1,000.00', 'Gross SC', '₱7,000.00', 'Gross sales', '₱8,000.00'])
            ->assertSeeInOrder(['Order ID', 'Customer name', 'Page name', 'Tagging', 'Status', 'Amount'])
            ->assertSeeInOrder(['Oct 1, 9:15 AM', 'S1', 'Buyer S1', 'Trusted Eye Care', 'CRD - SEGMENTATION', 'Shipped', '₱2,000.00',
                'Oct 1, 10:00 AM', 'S2', 'CRD - SEGMENTATION', 'Canceled', '₱5,000.00',
                'Oct 1, 2:30 PM', 'B1', 'Buyer B1', 'CRD - BROADCAST', 'Shipped', '₱1,000.00'])
            ->assertDontSee('U1')->assertDontSee('R1');

        // A CRA can open only their own orders.
        $this->actingAs($regina)->get($url)->assertForbidden();
        $this->actingAs($lhea)->get($url)->assertOk();
    }

    public function test_the_cvr_trackers_corrections_count_on_the_dashboard_and_the_orders_pages(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $regina = $this->cra('Regina', 'CRD Rej Vergara');
        $make = fn (string $id, string $seller, string $type, float $total) => PancakeOrder::create([
            'pancake_order_id' => $id, 'ordered_on' => '2026-10-01', 'ordered_at' => '2026-10-01 02:00:00', 'seller_name' => $seller,
            'customer_name' => "Buyer {$id}", 'page_name' => 'Trusted Eye Care', 'status' => 2, 'total_price' => $total, 'conversion_type' => $type,
        ]);
        $make('B1', 'CRD LHEI', PancakeOrder::BROADCAST, 1000);
        $make('B2', 'CRD LHEI', PancakeOrder::BROADCAST, 2000);
        $make('A1', 'AJ DELA CRUZ', PancakeOrder::SEGMENTATION, 4000);
        $make('L1', 'CRD LHEI', PancakeOrder::SEGMENTATION, 8000);
        // In the CVR Tracker: B2 changed to Segmentation; A1 (another account) counted for Lhea; L1 counted for Regina.
        CvrOrderEntry::create(['pancake_order_id' => 'B2', 'order_type' => PancakeOrder::SEGMENTATION]);
        CvrOrderEntry::create(['pancake_order_id' => 'A1', 'user_id' => $lhea->id]);
        CvrOrderEntry::create(['pancake_order_id' => 'L1', 'user_id' => $regina->id]);

        $days = app(ConversionBreakdown::class)->days(collect([$lhea, $regina]), CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-01'));
        $lheaDay = $days[$lhea->id]['2026-10-01'];
        $this->assertSame([1, 2, 1000.0, 6000.0], [$lheaDay['bc_orders'], $lheaDay['sc_orders'], (float) $lheaDay['bc_gross'], (float) $lheaDay['sc_gross']]);
        $this->assertSame([0, 1, 8000.0], [$days[$regina->id]['2026-10-01']['bc_orders'], $days[$regina->id]['2026-10-01']['sc_orders'], (float) $days[$regina->id]['2026-10-01']['gross']]);

        // The pages behind the numbers list the same orders, with the corrected type and CRA.
        $this->actingAs($this->owner)->get(route('conversion.cra-orders', ['cra' => $lhea, 'from' => '2026-10-01', 'to' => '2026-10-01']))->assertOk()
            ->assertSeeInOrder(['Gross BC', '₱1,000.00', 'Gross SC', '₱6,000.00'])
            ->assertSee('A1')->assertDontSee('L1');
        $this->actingAs($this->owner)->get(route('conversion.orders', ['from' => '2026-10-01', 'to' => '2026-10-01', 'cra' => $regina->id]))->assertOk()
            ->assertViewHas('count', 1)->assertSee('L1')->assertSee('Regina');
    }

    public function test_orders_under_a_cras_other_pancake_account_count_as_theirs(): void
    {
        config(['customers.cra_account_aliases' => ['LHEA GATDULA' => 'CRD Lhei']]);
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        foreach (['CRD LHEI' => PancakeOrder::SEGMENTATION, 'LHEA GATDULA' => PancakeOrder::BROADCAST, 'SOMEONE ELSE' => PancakeOrder::BROADCAST] as $seller => $type) {
            PancakeOrder::create(['pancake_order_id' => uniqid(), 'ordered_on' => '2026-10-01', 'seller_name' => $seller, 'status' => 2,
                'total_price' => 500, 'conversion_type' => $type, 'non_crd' => false]);
        }

        $orders = app(ConversionBreakdown::class)->orders(ConversionBreakdown::accounts(collect([$lhea])), CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-01'));

        $this->assertSame(['bc_orders' => 1, 'sc_orders' => 1, 'untagged_orders' => 0, 'bc_gross' => 500.0, 'sc_gross' => 500.0, 'untagged_gross' => 0.0], $orders[$lhea->id]['2026-10-01']);
    }

    public function test_sync_saves_the_order_tags(): void
    {
        $this->orders = [$this->order('CRD Lhei', [self::BROADCAST, 17], 1000)];

        app(PancakeSync::class)->sync(Lead::today());

        $order = PancakeOrder::sole();
        $this->assertSame([self::BROADCAST, 17], $order->tags);
        $this->assertSame(PancakeOrder::BROADCAST, $order->conversion_type);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'pos.pages.fm') && str_contains(urldecode($request->url()), 'fields[]=tags'));
    }

    public function test_gross_uses_shecom_sales_which_leave_out_the_child_row(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [
            // Pancake's 1999 includes a 1000 child (TSD) row; Shecom's 999 doesn't.
            $withChild = $this->order('CRD Lhei', [self::SEGMENTATION], 1999),
            // Not in Shecom yet: Pancake's total stands.
            $this->order('CRD Lhei', [self::BROADCAST], 799),
        ];
        $this->sales = [['order_id' => (string) $withChild['display_id'], 'date' => '2026-10-01', 'sales' => '999', 'assigned_seller' => 'CRD Lhei']];

        app(PancakeSync::class)->sync(Lead::today());

        $day = app(ConversionBreakdown::class)->days(collect([$lhea]), Lead::today(), Lead::today())[$lhea->id]['2026-10-01'];
        $this->assertEqualsWithDelta(999.0, $day['sc_gross'], 0.001);
        $this->assertEqualsWithDelta(799.0, $day['bc_gross'], 0.001);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'external/v1/orders')
            && $request['from'] === '2026-10-01' && $request['to'] === '2026-10-01'
            && $request->hasHeader('Authorization', 'Bearer orders-key'));
    }

    public function test_pancake_totals_stay_when_shecom_sales_are_down(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [$this->order('CRD Lhei', [self::SEGMENTATION], 1999)];
        $this->sales = null;

        app(PancakeSync::class)->sync(Lead::today());

        $day = app(ConversionBreakdown::class)->days(collect([$lhea]), Lead::today(), Lead::today())[$lhea->id]['2026-10-01'];
        $this->assertSame(1, $day['sc_orders']);
        $this->assertEqualsWithDelta(1999.0, $day['sc_gross'], 0.001);
    }

    public function test_a_tag_added_days_later_is_picked_up_on_the_next_sync(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [$order = $this->order('CRD Lhei', [17], 999)];
        app(PancakeSync::class)->sync(Lead::today());
        $this->assertSame(0, app(ConversionBreakdown::class)->days(collect([$lhea]), Lead::today(), Lead::today())[$lhea->id]['2026-10-01']['orders']);

        // Two days later the CRA tags the Oct 1 order CRD - SEGMENTATION; Pancake lists it as changed that day.
        $this->travelTo(CarbonImmutable::parse('2026-10-03 12:00', 'Asia/Manila'));
        $this->orders = [];
        $this->changed = [['id' => $order['id'], 'display_id' => $order['display_id'], 'tags' => [17, self::SEGMENTATION], 'status' => 2, 'status_name' => 'confirmed']];
        app(PancakeSync::class)->sync(CarbonImmutable::parse('2026-10-03'));

        $day = app(ConversionBreakdown::class)->days(collect([$lhea]), CarbonImmutable::parse('2026-10-01'), CarbonImmutable::parse('2026-10-01'))[$lhea->id]['2026-10-01'];
        $this->assertSame(1, $day['sc_orders']);
        $this->assertEqualsWithDelta(999.0, $day['sc_gross'], 0.001);
    }

    public function test_an_order_assigned_to_another_seller_days_later_moves_to_them(): void
    {
        $this->orders = [$order = $this->order('CRD Rej Vergara', [self::SEGMENTATION], 999)];
        app(PancakeSync::class)->sync(Lead::today());

        // Nine days later it's assigned to AJ in Pancake (Rej still created it); Pancake lists it as changed that day.
        $this->travelTo(CarbonImmutable::parse('2026-10-10 12:00', 'Asia/Manila'));
        $this->orders = [];
        $this->changed = [['id' => $order['id'], 'display_id' => $order['display_id'], 'tags' => [self::SEGMENTATION], 'status' => 2, 'status_name' => 'shipped',
            'assigning_seller' => ['id' => 'aj', 'name' => 'AJ Dela Cruz'], 'creator' => ['id' => 'rej', 'name' => 'CRD Rej Vergara']]];
        app(PancakeSync::class)->sync(CarbonImmutable::parse('2026-10-10'));

        $this->assertSame('AJ DELA CRUZ', PancakeOrder::sole()->seller_name);

        // Sent without the field: the seller stays as saved.
        $this->changed = [['id' => $order['id'], 'display_id' => $order['display_id'], 'tags' => [self::BROADCAST], 'status' => 3, 'status_name' => 'delivered']];
        $this->travel(11)->minutes();
        app(PancakeSync::class)->sync(CarbonImmutable::parse('2026-10-10'));

        $this->assertSame(['AJ DELA CRUZ', 3], [PancakeOrder::sole()->seller_name, PancakeOrder::sole()->status]);

        // Unassigned in Pancake: no seller, even though Rej created it.
        $this->changed = [['id' => $order['id'], 'display_id' => $order['display_id'], 'tags' => [self::BROADCAST], 'status' => 3, 'status_name' => 'delivered',
            'assigning_seller' => null, 'creator' => ['id' => 'rej', 'name' => 'CRD Rej Vergara']]];
        $this->travel(11)->minutes();
        app(PancakeSync::class)->sync(CarbonImmutable::parse('2026-10-10'));

        $this->assertNull(PancakeOrder::sole()->seller_name);
    }

    public function test_from_december_an_order_counts_for_its_item_handler_not_its_assignee(): void
    {
        $anna = $this->cra('Joanna', 'CRD ANNA PACLIBARE 2');
        $this->travelTo(CarbonImmutable::parse('2026-12-27 18:00', 'Asia/Manila'));
        // Assigned to AJ Dela Cruz in Pancake, but Anna handles the item (#1411862).
        $this->orders = [$order = [...$this->order('AJ Dela Cruz', [self::SEGMENTATION], 1000), 'inserted_at' => '2026-12-27T03:00:00.000000',
            'items' => [$this->item('Pterygium Drops', 1000, 'CRD ANNA PACLIBARE 2')]]];
        app(PancakeSync::class)->sync(CarbonImmutable::parse('2026-12-27'));

        $this->assertSame(['CRD ANNA PACLIBARE 2', 'anna'], [PancakeOrder::sole()->seller_name, PancakeOrder::sole()->seller_pancake_id]);
        $day = app(ConversionBreakdown::class)->days(collect([$anna]), CarbonImmutable::parse('2026-12-27'), CarbonImmutable::parse('2026-12-27'))[$anna->id]['2026-12-27'];
        $this->assertSame(1, $day['sc_orders']);

        // Reassigned to someone else later: the item's handler still decides, sent or as saved.
        $this->travel(1)->hours();
        $this->changed = [[...array_intersect_key($order, array_flip(['id', 'display_id', 'tags', 'status', 'status_name', 'inserted_at'])),
            'assigning_seller' => ['id' => 'rej', 'name' => 'CRD Rej Vergara']]];
        app(PancakeSync::class)->sync(CarbonImmutable::parse('2026-12-27'));

        $this->assertSame('CRD ANNA PACLIBARE 2', PancakeOrder::sole()->seller_name);
    }

    public function test_items_under_different_handlers_count_for_the_cra_not_the_telesales_add_on(): void
    {
        $this->cra('Joanna', 'CRD ANNA PACLIBARE 2');
        $this->cra('July Ann', 'CRD JULY ANN');
        $this->travelTo(CarbonImmutable::parse('2026-12-27 18:00', 'Asia/Manila'));
        // A Telesales add-on worth more than the CRA's item still leaves the order with the CRA.
        $this->orders = [[...$this->order('AJ Dela Cruz', [self::SEGMENTATION], 1300), 'inserted_at' => '2026-12-27T03:00:00.000000',
            'items' => [$this->item('Ginseng', 1000, 'ENTANTO'), $this->item('Sinuxyl', 300, 'CRD JULY ANN')]]];
        app(PancakeSync::class)->sync(CarbonImmutable::parse('2026-12-27'));

        $this->assertSame('CRD JULY ANN', PancakeOrder::sole()->seller_name);

        // Two CRAs: the one whose items are worth the most.
        $this->travel(1)->hours();
        $this->orders = [[...$this->orders[0], 'items' => [$this->item('Sinuxyl', 300, 'CRD JULY ANN'), $this->item('Pterygium Drops', 1000, 'CRD ANNA PACLIBARE 2')]]];
        app(PancakeSync::class)->sync(CarbonImmutable::parse('2026-12-27'));

        $this->assertSame('CRD ANNA PACLIBARE 2', PancakeOrder::sole()->seller_name);
    }

    public function test_before_december_or_without_a_cra_handling_an_item_the_assignee_decides(): void
    {
        $this->orders = [
            [...$this->order('AJ Dela Cruz', [self::SEGMENTATION], 1000), 'items' => [$this->item('Pterygium Drops', 1000, 'CRD ANNA PACLIBARE 2')]],
        ];
        app(PancakeSync::class)->sync(Lead::today());
        $this->assertSame('AJ DELA CRUZ', PancakeOrder::sole()->seller_name);

        PancakeOrder::query()->delete();
        $this->travelTo(CarbonImmutable::parse('2026-12-27 18:00', 'Asia/Manila'));
        $this->orders = [[...$this->order('CRD JULY ANN', [self::SEGMENTATION], 1000), 'inserted_at' => '2026-12-27T03:00:00.000000',
            'items' => [$this->item('Pterygium Drops', 1000, null)]]];
        app(PancakeSync::class)->sync(CarbonImmutable::parse('2026-12-27'));

        $this->assertSame('CRD JULY ANN', PancakeOrder::sole()->seller_name);

        // Another team's order whose item Telesales handled stays with its assignee.
        $this->travel(1)->hours();
        $this->orders = [[...$this->orders[0], 'assigning_seller' => ['id' => 'kim', 'name' => 'KIM GAN'], 'items' => [$this->item('Ginseng', 1300, 'AGUINALDO')]]];
        app(PancakeSync::class)->sync(CarbonImmutable::parse('2026-12-27'));

        $this->assertSame('KIM GAN', PancakeOrder::sole()->seller_name);
    }

    /** A Pancake order item, with the item's own assigned seller (its handler) when given. */
    private function item(string $name, float $price, ?string $handler): array
    {
        return [
            'variation_info' => ['name' => $name, 'retail_price' => $price], 'quantity' => 1,
            ...($handler ? ['assigning_seller' => ['id' => $handler === 'CRD ANNA PACLIBARE 2' ? 'anna' : 'id-'.md5($handler), 'name' => $handler]] : []),
        ];
    }

    public function test_a_price_edited_days_later_is_saved(): void
    {
        $this->orders = [$order = $this->order('CRD JULY ANN', [self::SEGMENTATION], 799)];
        app(PancakeSync::class)->sync(Lead::today());

        // Nine days later the price is changed to 999 in Pancake; Pancake lists it as changed that day.
        $this->travelTo(CarbonImmutable::parse('2026-10-10 12:00', 'Asia/Manila'));
        $this->orders = [];
        $this->changed = [[...$order, 'total_price' => 999, 'total_discount' => 0, 'items' => [['variation_info' => ['name' => 'Pterygium Drops'], 'quantity' => 1]]]];
        app(PancakeSync::class)->sync(CarbonImmutable::parse('2026-10-10'));

        $saved = PancakeOrder::sole();
        $this->assertEqualsWithDelta(999.0, (float) $saved->total_price, 0.001);
        $this->assertSame('Pterygium Drops', $saved->items[0]['name']);
        $this->assertSame('2026-10-01', $saved->ordered_on->toDateString());

        // Sent without the amount: it stays as saved.
        $this->changed = [['id' => $order['id'], 'display_id' => $order['display_id'], 'tags' => [self::SEGMENTATION], 'status' => 3, 'status_name' => 'delivered']];
        $this->travel(11)->minutes();
        app(PancakeSync::class)->sync(CarbonImmutable::parse('2026-10-10'));

        $this->assertEqualsWithDelta(999.0, (float) PancakeOrder::sole()->total_price, 0.001);
    }

    public function test_a_sales_date_changed_in_pancake_moves_the_order_and_its_shecom_sales_to_that_day(): void
    {
        $this->orders = [$order = $this->order('CRD JULY ANN', [self::SEGMENTATION], 799)];
        app(PancakeSync::class)->sync(Lead::today());
        $this->assertSame('2026-10-01', PancakeOrder::sole()->ordered_on->toDateString());

        // The next day a supervisor changes the order's sales date to Sep 30; Shecom now lists it on that day.
        $this->travelTo(CarbonImmutable::parse('2026-10-02 12:00', 'Asia/Manila'));
        $this->orders = [];
        $this->changed = [[...$order, 'inserted_at' => '2026-09-30T07:37:00.000000']];
        $this->sales = [['order_id' => (string) $order['display_id'], 'date' => '2026-09-30', 'sales' => '749']];
        app(PancakeSync::class)->refreshTags(CarbonImmutable::parse('2026-10-02'));

        $saved = PancakeOrder::sole();
        $this->assertSame('2026-09-30', $saved->ordered_on->toDateString());
        $this->assertSame('2026-09-30 07:37:00', $saved->ordered_at->format('Y-m-d H:i:s'));
        $this->assertEqualsWithDelta(749.0, (float) $saved->shecom_sales, 0.001);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'external/v1/orders') && $request['from'] === '2026-09-30');
    }

    public function test_a_changed_sales_date_counts_near_midnight_on_the_manila_day(): void
    {
        $this->orders = [$order = $this->order('CRD JULY ANN', [self::SEGMENTATION], 799)];
        app(PancakeSync::class)->sync(Lead::today());

        // 16:30 UTC on Sep 29 is 00:30 on Sep 30 in Manila.
        $this->changed = [[...$order, 'inserted_at' => '2026-09-29T16:30:00']];
        app(PancakeSync::class)->refreshTags(Lead::today());

        $this->assertSame('2026-09-30', PancakeOrder::sole()->ordered_on->toDateString());
    }

    public function test_a_changed_sales_date_moves_the_customers_repeat_purchase_day_unless_they_bought_again_that_day(): void
    {
        $this->cra('July', 'CRD JULY ANN');
        $moved = $this->order('CRD JULY ANN', [self::SEGMENTATION], 799);
        $this->orders = [$moved];
        app(PancakeSync::class)->sync(Lead::today());
        app(PosLeads::class)->record(Lead::today());
        $lead = Lead::where('order_id', Lead::POS_PREFIX.$moved['display_id'])->sole();
        $this->assertSame('2026-10-01', $lead->repeat_purchase_on->toDateString());

        // A second sale to the customer stays on Oct 1, so that day's purchase stands while the first order moves.
        $this->orders = [$second = [...$this->order('CRD JULY ANN', [self::SEGMENTATION], 499), 'bill_phone_number' => $moved['bill_phone_number']]];
        app(PancakeSync::class)->syncOrders(Lead::today());
        $this->changed = [[...$moved, 'inserted_at' => '2026-09-30T07:37:00']];
        app(PancakeSync::class)->refreshTags(Lead::today());
        $this->assertSame('2026-10-01', $lead->fresh()->repeat_purchase_on->toDateString());

        // With the second order moved as well nothing is left on Oct 1.
        $this->changed = [[...$second, 'inserted_at' => '2026-09-30T08:00:00']];
        $this->travel(11)->minutes();
        app(PancakeSync::class)->refreshTags(Lead::today());
        $this->assertSame('2026-09-30', $lead->fresh()->repeat_purchase_on->toDateString());
    }

    public function test_the_nightly_sales_refresh_picks_up_amounts_corrected_in_shecom(): void
    {
        $this->orders = [$order = $this->order('CRD Rej Vergara', [self::SEGMENTATION], 499)];
        $this->sales = [['order_id' => (string) $order['display_id'], 'date' => '2026-10-01', 'sales' => '749']];
        app(PancakeSync::class)->sync(Lead::today());
        $this->assertEqualsWithDelta(749.0, (float) PancakeOrder::sole()->shecom_sales, 0.001);

        // Corrected to 499 in Shecom after the order's day.
        $this->travelTo(CarbonImmutable::parse('2026-10-10 01:15', 'Asia/Manila'));
        $this->sales = [['order_id' => (string) $order['display_id'], 'date' => '2026-10-01', 'sales' => '499']];
        $this->artisan('pancake:sync --sales --last=14')->assertSuccessful();

        $this->assertEqualsWithDelta(499.0, (float) PancakeOrder::sole()->shecom_sales, 0.001);
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'external/v1/orders')
            && $request['from'] === '2026-09-27' && $request['to'] === '2026-10-10');
    }

    public function test_header_lists_order_issues_and_a_cra_sees_only_their_own(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $this->cra('Regina', 'CRD Rej Vergara');
        $this->cra('Newbie', null);
        // Listed in the CRA order: Regina, then Lhea, then anyone without a place.
        User::where('display_name', 'Regina')->update(['cra_order' => 1]);
        $lhea->update(['cra_order' => 4]);
        $this->orders = [
            $this->order('CRD Lhei', [17], 999),                                      // no CRD tag
            $this->order('CRD Lhei', [self::BROADCAST, self::SEGMENTATION], 500),     // both CRD tags
            $this->order('CRD Lhei', [self::SEGMENTATION], 800),                      // fine
            $this->order('CRD Lhei', [17], 700, status: 6),                           // canceled: not an issue
            $this->order('CRD Rej Vergara', [], 1200),                                // Regina: no CRD tag
        ];
        app(PancakeSync::class)->sync(Lead::today());

        $this->actingAs($this->owner)->get(route('dashboard'))->assertOk()
            ->assertSeeText('4 issues')
            ->assertSeeText('2 no crd tag, 1 both crd tags, 1 no pancake account')
            ->assertSee('id="issues-dialog"', false)
            ->assertSeeInOrder(['Regina', 'No CRD tag', 'Lhea', 'No CRD tag', 'Both CRD tags', 'Newbie', 'No Pancake account']);

        $this->actingAs($lhea)->get(route('conversion.index'))->assertOk()
            ->assertSeeText('2 issues')->assertDontSee('Regina');
    }

    public function test_a_tag_fixed_in_pancake_clears_from_the_header_and_the_dashboard_reloads(): void
    {
        $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [$order = $this->order('CRD Lhei', [17], 999)];
        app(PancakeSync::class)->sync(Lead::today());
        $this->actingAs($this->owner)->get(route('dashboard'))->assertSeeText('1 no crd tag');
        $before = $this->getJson(route('dashboard.live'))->assertOk()->json('version');

        // The CRA tags it in Pancake, but it isn't in Pancake's changed-orders list: the flagged order is looked up itself.
        $this->travel(11)->minutes();
        $this->current = [['id' => $order['id'], 'display_id' => $order['display_id'], 'tags' => [17, self::SEGMENTATION], 'status' => 2, 'status_name' => 'confirmed']];
        app(PancakeSync::class)->sync(Lead::today());

        $this->assertSame(PancakeOrder::SEGMENTATION, PancakeOrder::sole()->conversion_type);
        $this->actingAs($this->owner)->get(route('dashboard'))->assertSeeText('No order issues');
        $this->assertNotSame($before, $this->getJson(route('dashboard.live'))->json('version'));
    }

    public function test_the_quick_tag_refresh_clears_a_fixed_order_without_a_full_sync(): void
    {
        $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [$order = $this->order('CRD Lhei', [17], 999)];
        app(PancakeSync::class)->sync(Lead::today());

        $this->current = [['id' => $order['id'], 'display_id' => $order['display_id'], 'tags' => [self::BROADCAST], 'status' => 2, 'status_name' => 'confirmed']];
        $this->artisan('pancake:sync --tags')->assertSuccessful();

        $this->assertSame(PancakeOrder::BROADCAST, PancakeOrder::sole()->conversion_type);
    }

    public function test_opening_a_page_rechecks_the_flagged_orders_without_the_scheduler(): void
    {
        $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [$order = $this->order('CRD Lhei', [17], 999)];
        app(PancakeSync::class)->sync(Lead::today());

        // Tagged in Pancake; no sync runs. The page that shows the issue looks it up again after it is sent.
        $this->current = [['id' => $order['id'], 'display_id' => $order['display_id'], 'tags' => [self::BROADCAST], 'status' => 2, 'status_name' => 'confirmed']];
        $this->actingAs($this->owner)->get(route('dashboard'))->assertSeeText('1 no crd tag');

        $this->assertSame(PancakeOrder::BROADCAST, PancakeOrder::sole()->conversion_type);
        $this->actingAs($this->owner)->get(route('dashboard'))->assertSeeText('No order issues');
    }

    public function test_check_again_rechecks_the_flagged_orders_now(): void
    {
        $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [$order = $this->order('CRD Lhei', [17], 999)];
        app(PancakeSync::class)->sync(Lead::today());
        $this->actingAs($this->owner)->get(route('dashboard'))->assertSee(route('order-issues.recheck'));

        $this->current = [['id' => $order['id'], 'display_id' => $order['display_id'], 'tags' => [self::SEGMENTATION], 'status' => 2, 'status_name' => 'confirmed']];
        $this->actingAs($this->owner)->from(route('dashboard'))->post(route('order-issues.recheck'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('status', 'Re-checked 1 flagged order in Pancake: 1 updated.');

        $this->assertSame(PancakeOrder::SEGMENTATION, PancakeOrder::sole()->conversion_type);
    }

    public function test_check_again_finds_orders_in_the_api_key_shape(): void
    {
        $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [$order = $this->order('CRD Lhei', [17], 999)];
        app(PancakeSync::class)->sync(Lead::today());

        // With the API key Pancake sends no display_id: id is the order number, and tags come as {id, name}.
        $this->current = [['id' => $order['display_id'], 'tags' => [['id' => self::BROADCAST, 'name' => 'CRD - BROADCAST']], 'status' => 2, 'status_name' => 'confirmed']];
        $this->actingAs($this->owner)->from(route('dashboard'))->post(route('order-issues.recheck'))
            ->assertSessionHas('status', 'Re-checked 1 flagged order in Pancake: 1 updated.');

        $this->assertSame(PancakeOrder::BROADCAST, PancakeOrder::sole()->conversion_type);
    }

    public function test_an_order_gone_from_shecom_and_pancake_is_marked_deleted_and_stops_counting(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [
            $gone = $this->order('CRD Lhei', [self::SEGMENTATION], 500, 0),
            $stillInShecom = $this->order('CRD Lhei', [self::SEGMENTATION], 700, 0),
            $stillInPancake = $this->order('CRD Lhei', [self::SEGMENTATION], 900, 0),
        ];
        app(PancakeSync::class)->syncOrders(Lead::today());
        $this->sales = [['order_id' => (string) $stillInShecom['display_id'], 'sales' => 700]];
        $this->current = [['id' => $stillInPancake['id'], 'display_id' => $stillInPancake['display_id'], 'tags' => [self::SEGMENTATION], 'status' => 0, 'status_name' => 'new']];

        $this->artisan('pancake:sync', ['--gone' => true, '--date' => '2026-10-01'])->assertSuccessful();

        $this->assertSame(CraPerformance::DELETED, PancakeOrder::firstWhere('pancake_order_id', $gone['display_id'])->status);
        $this->assertSame(0, PancakeOrder::firstWhere('pancake_order_id', $stillInShecom['display_id'])->status);
        $this->assertSame(0, PancakeOrder::firstWhere('pancake_order_id', $stillInPancake['display_id'])->status);
        $day = app(ConversionBreakdown::class)->days(collect([$lhea]), Lead::today(), Lead::today())[$lhea->id]['2026-10-01'];
        $this->assertSame(2, $day['sc_orders']);
        $this->assertEqualsWithDelta(1600.0, $day['sc_gross'], 0.001);
    }

    public function test_a_gone_order_outside_the_dates_is_left_alone(): void
    {
        $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [$order = $this->order('CRD Lhei', [self::SEGMENTATION], 500, 0)];
        app(PancakeSync::class)->syncOrders(Lead::today());

        app(PancakeSync::class)->markGoneOrders(CarbonImmutable::parse('2026-09-20'), CarbonImmutable::parse('2026-09-30'));

        $this->assertSame(0, PancakeOrder::firstWhere('pancake_order_id', $order['display_id'])->status);
    }

    public function test_a_gone_waiting_order_records_that_it_left_waiting(): void
    {
        $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [$order = $this->order('CRD Lhei', [self::SEGMENTATION], 500, PancakeOrder::WAITING)];
        app(PancakeSync::class)->syncOrders(Lead::today());

        app(PancakeSync::class)->markGoneOrders(Lead::today(), Lead::today());

        $this->assertDatabaseHas('order_status_changes', [
            'pancake_order_id' => (string) $order['display_id'], 'from_status' => PancakeOrder::WAITING, 'to_status' => CraPerformance::DELETED,
        ]);
    }

    public function test_no_order_is_marked_deleted_when_the_pancake_lookup_fails(): void
    {
        $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [$order = $this->order('CRD Lhei', [self::SEGMENTATION], 500, 0)];
        app(PancakeSync::class)->syncOrders(Lead::today());
        $this->searchDown = true;

        $this->assertThrows(fn () => app(PancakeSync::class)->markGoneOrders(Lead::today(), Lead::today()), RuntimeException::class);

        $this->assertSame(0, PancakeOrder::firstWhere('pancake_order_id', $order['display_id'])->status);
    }

    public function test_no_order_is_marked_deleted_when_shecom_is_down(): void
    {
        $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [$order = $this->order('CRD Lhei', [self::SEGMENTATION], 500, 0)];
        app(PancakeSync::class)->syncOrders(Lead::today());
        $this->sales = null;

        $this->assertThrows(fn () => app(PancakeSync::class)->markGoneOrders(Lead::today(), Lead::today()), RuntimeException::class);

        $this->assertSame(0, PancakeOrder::firstWhere('pancake_order_id', $order['display_id'])->status);
    }

    public function test_check_again_says_when_pancake_refuses_the_lookup(): void
    {
        $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [$this->order('CRD Lhei', [17], 999)];
        app(PancakeSync::class)->sync(Lead::today());

        $this->searchDown = true;
        Log::spy();
        $this->actingAs($this->owner)->from(route('dashboard'))->post(route('order-issues.recheck'))
            ->assertSessionHas('status', fn (string $status) => str_starts_with($status, "Pancake didn't answer the lookup for any of the 1 flagged orders"));

        Log::shouldHaveReceived('warning')->with('Pancake order lookup failed', \Mockery::on(fn (array $context) => str_starts_with($context['error'], 'HTTP 401')));
        $this->assertNull(PancakeOrder::sole()->conversion_type);
    }

    public function test_a_broken_page_is_skipped_and_the_other_pages_engagements_still_count(): void
    {
        // Page 2002 always fails (HTTP 500), like a page whose Pancake statistics are broken.
        PancakePage::create(['name' => 'Clearsight Cataract', 'page_id' => '2002', 'access_token' => 'other-token']);
        $this->engagements = [['user_id' => 'u1', 'name' => 'CRD Lhei', 'total_engagement' => 40]];

        $result = app(PancakeSync::class)->sync(Lead::today());

        $this->assertSame(40, PancakeEngagement::sole()->engagements);
        $this->assertStringContainsString('Clearsight Cataract (2002): HTTP 500', $result['engagement_error']);
    }

    public function test_orders_still_sync_when_a_page_engagements_fail(): void
    {
        $this->engagements = [['user_id' => 'u1', 'name' => 'CRD Lhei', 'total_engagement' => 40]];
        app(PancakeSync::class)->sync(Lead::today());

        $this->engagementsDown = true;
        $this->orders = [$this->order('CRD Lhei', [self::SEGMENTATION], 800)];
        $result = app(PancakeSync::class)->sync(Lead::today());

        $this->assertNotNull($result['engagement_error']);
        $this->assertSame(1, PancakeOrder::count());
        $this->assertSame(40, PancakeEngagement::sole()->engagements);
        $this->assertFalse(PancakeSync::isStale(Lead::today()));
    }

    public function test_header_says_so_when_there_are_no_issues(): void
    {
        $this->cra('Lhea', 'CRD Lhei');
        $this->orders = [$this->order('CRD Lhei', [self::SEGMENTATION], 800)];
        app(PancakeSync::class)->sync(Lead::today());

        $this->actingAs($this->owner)->get(route('dashboard'))->assertOk()
            ->assertSeeText('No order issues')->assertDontSee('id="issues-dialog"', false);
    }

    public function test_rates_are_blank_without_engagements_or_leads(): void
    {
        $day = ConversionBreakdown::sum([]);

        $this->assertSame(0, $day['orders']);
        $this->assertNull($day['bc_rate']);
        $this->assertNull($day['sc_rate']);
        $this->assertNull($day['total_rate']);
    }

    public function test_period_totals_recalculate_rates_from_counts(): void
    {
        $week = ConversionBreakdown::sum([
            ['bc_orders' => 3, 'sc_orders' => 7, 'engagements' => 60, 'leads' => 70, 'bc_gross' => 2997.0, 'sc_gross' => 7000.0],
            ['bc_orders' => 1, 'sc_orders' => 9, 'engagements' => 40, 'leads' => 70, 'bc_gross' => 999.0, 'sc_gross' => 9500.0],
        ]);

        $this->assertEqualsWithDelta(4 / 100, $week['bc_rate'], 1e-9);
        $this->assertEqualsWithDelta(16 / 140, $week['sc_rate'], 1e-9);
        $this->assertEqualsWithDelta(20 / 240, $week['total_rate'], 1e-9);
        $this->assertEqualsWithDelta(20496.0, $week['gross'], 0.001);
    }

    public function test_supervisor_sees_every_cra_by_day_week_and_month(): void
    {
        $this->cra('Lhea', 'CRD Lhei');
        $regina = $this->cra('Regina', 'CRD Rej Vergara');

        $this->actingAs($this->owner)->get(route('conversion.index'))
            ->assertOk()
            ->assertSee('Conversion Breakdown per CRA · Thu, Oct 1')
            ->assertSee('Lhea')
            ->assertSee('Regina');

        $this->actingAs($this->owner)->get(route('conversion.index', ['view' => 'week']))
            ->assertOk()
            ->assertSee('1st week · Oct 1–7');

        $this->actingAs($this->owner)->get(route('conversion.index', ['view' => 'month', 'cras' => [$regina->id]]))
            ->assertOk()
            ->assertSee('October 2026')
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('cra.id')->all() === [$regina->id]);
    }

    public function test_cra_sees_only_their_own_numbers(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $this->cra('Regina', 'CRD Rej Vergara');

        $this->actingAs($lhea)->get(route('conversion.index', ['cras' => [$lhea->id + 1]]))
            ->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('cra.id')->all() === [$lhea->id]);

        $this->actingAs($lhea)->post(route('conversion.sync'), ['date' => '2026-10-01'])->assertForbidden();
    }

    public function test_supervisor_syncs_a_day_from_pancake(): void
    {
        $this->orders = [$this->order('CRD Lhei', [self::SEGMENTATION], 1000)];

        $this->actingAs($this->owner)->post(route('conversion.sync'), ['date' => '2026-10-01'])
            ->assertRedirect()
            ->assertSessionHas('status');
        $this->runBackgroundCommands();

        $this->assertDatabaseHas('pancake_orders', ['seller_name' => 'CRD LHEI', 'conversion_type' => PancakeOrder::SEGMENTATION]);
    }

    public function test_it_is_its_own_module_in_the_sidebar(): void
    {
        $this->actingAs($this->owner)->get(route('conversion.index'))
            ->assertOk()
            ->assertSee(route('conversion.index'))
            ->assertDontSee('Segmentation Productivity sections');
    }

    public function test_users_without_the_permission_cannot_open_it(): void
    {
        $user = User::create(['email' => 'plain@example.com', 'role_id' => Role::defaultUser()->id, 'is_active' => true]);

        $this->actingAs($user)->get(route('conversion.index'))->assertForbidden();
    }

    public function test_a_supervisor_selling_as_a_cra_shows_from_her_day_on(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $joanne = User::create([
            'email' => 'joanne@example.com', 'display_name' => 'Joanne', 'pancake_name' => 'CRD Joanne Maclang', 'sells_as_cra_from' => '2026-10-02',
            'role_id' => Role::firstWhere('slug', Role::CRA_SUPERVISOR)->id, 'is_active' => true,
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-10-03 18:00', 'Asia/Manila'));
        $make = fn (string $id, string $seller, string $day, float $total) => PancakeOrder::create([
            'pancake_order_id' => $id, 'ordered_on' => $day, 'ordered_at' => $day.' 02:00:00', 'seller_name' => $seller, 'customer_name' => "Buyer {$id}",
            'page_name' => 'Trusted Eye Care', 'status' => 2, 'total_price' => $total, 'conversion_type' => PancakeOrder::SEGMENTATION,
        ]);
        $make('J1', 'CRD JOANNE MACLANG', '2026-10-01', 7000); // before her day: not counted
        $make('J2', 'CRD JOANNE MACLANG', '2026-10-02', 3000);
        $make('L1', 'CRD LHEI', '2026-10-02', 1000);

        $week = $this->actingAs($this->owner)->get(route('conversion.index', ['view' => 'week']))->assertOk()->assertSee('Joanne');
        $week->assertViewHas('rows', fn ($rows) => $rows->firstWhere('cra.id', $joanne->id)['now']['gross'] == 3000
            && $rows->firstWhere('cra.id', $joanne->id)['now']['sc_orders'] === 1
            && $rows->firstWhere('cra.id', $lhea->id)['now']['gross'] == 1000);
        $week->assertViewHas('total', fn (array $total) => $total['gross'] == 4000);

        // Her orders pop-up adds up to the same ₱3,000.
        $this->actingAs($this->owner)->get(route('conversion.cra-orders', ['cra' => $joanne, 'from' => '2026-10-01', 'to' => '2026-10-07']))->assertOk()
            ->assertSee('J2')->assertDontSee('J1');

        // Not on a day before she sells, and never given leads.
        $this->actingAs($this->owner)->get(route('conversion.index', ['date' => '2026-10-01']))->assertOk()
            ->assertViewHas('rows', fn ($rows) => ! $rows->contains('cra.id', $joanne->id));
        $this->assertFalse(LeadGenerator::cras()->contains('id', $joanne->id));
    }
}
