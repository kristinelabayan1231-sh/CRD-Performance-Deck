<?php

namespace Tests\Feature;

use App\Models\CvrOrderEntry;
use App\Models\DeliveredOrder;
use App\Models\Lead;
use App\Models\LogisticsOrder;
use App\Models\PancakeEngagement;
use App\Models\PancakeOrder;
use App\Models\PancakePage;
use App\Models\Product;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\ConversionBreakdown;
use App\Services\CustomerChurn;
use App\Services\DailyIncomeStatement;
use App\Services\HighValueCustomers;
use App\Services\LeadGenerator;
use App\Services\PancakePageBackfill;
use App\Services\PresentationBoard;
use App\Services\PresentationBoardCras;
use App\Support\CustomerPrivacy;
use App\Support\UpsellBreakdown;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class PresentationBoardTest extends TestCase
{
    use RefreshDatabase;

    private const CRD_SELLER = 'CRD REJ VERGARA';

    private const FSD_SELLER = 'FSD SELLER';

    private const PAGE = '111';

    private User $supervisor;

    private User $cra;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        // Customer Database pages are checked by customers' names and numbers; hiding them is tested on its own.
        Setting::put(CustomerPrivacy::SHOWN_TO_ALL_KEY, '1');

        $this->travelTo(CarbonImmutable::parse('2026-11-06 10:00', 'Asia/Manila'));
        $this->supervisor = User::create(['email' => 'sup@example.com', 'role_id' => Role::firstWhere('slug', Role::CRA_SUPERVISOR)->id, 'is_active' => true]);
        $this->cra = User::create([
            'email' => 'regina@example.com', 'display_name' => 'Regina', 'pancake_name' => self::CRD_SELLER,
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true,
        ]);
        Setting::put('customers.crd_accounts', json_encode([self::CRD_SELLER]));
        Product::create(['name' => 'Sinuxyl', 'keywords' => 'Sinuxyl', 'consumption_days' => 30, 'srp' => 500]);
        PancakePage::create(['name' => 'Sinuxyl Page', 'page_id' => self::PAGE, 'access_token' => 'token', 'is_active' => true]);
    }

    /**
     * A delivered order with its Pancake order; runs out 29 days after $delivered with the default qty.
     */
    private function delivery(string $phone, string $delivered, string $team, ?string $page = self::PAGE, string $product = 'Sinuxyl', string $orderedOn = '', int $qty = 1): string
    {
        $id = 'L'.++$this->seq;
        LogisticsOrder::create([
            'order_id' => $id, 'team' => $team, 'source' => LogisticsOrder::SOURCE_LOGISTICS, 'customer_name' => 'Buyer', 'phone_number' => $phone,
            'phone_key' => $phone, 'product' => $product, 'qty' => $qty, 'delivered_date' => $delivered,
        ]);
        PancakeOrder::create([
            'pancake_order_id' => $id, 'ordered_on' => $orderedOn ?: $delivered, 'seller_name' => $team === LogisticsOrder::TEAM_CRD ? self::CRD_SELLER : self::FSD_SELLER,
            'phone_number' => $phone, 'phone_key' => $phone, 'status' => 3, 'total_price' => 1000, 'page_id' => $page, 'items' => [['name' => $product, 'qty' => $qty]],
        ]);

        return $id;
    }

    private function sale(string $day, float $total, string $type = PancakeOrder::SEGMENTATION, int $status = 3, ?float $shecom = null): PancakeOrder
    {
        $order = PancakeOrder::create([
            'pancake_order_id' => 'S'.++$this->seq, 'ordered_on' => $day, 'seller_name' => self::CRD_SELLER, 'phone_number' => '09'.$this->seq, 'phone_key' => '09'.$this->seq,
            'status' => $status, 'total_price' => $total, 'conversion_type' => $type, 'items' => [['name' => 'Sinuxyl', 'qty' => 2]],
        ]);
        $order->forceFill(['shecom_sales' => $shecom])->save();

        return $order;
    }

    /**
     * @return array<string, mixed>
     */
    private function month(array $snapshot, string $key): array
    {
        return app(PresentationBoard::class)->range($snapshot, $key, $key, 'monthly')['months'][0];
    }

    private function snapshot(): array
    {
        return app(PresentationBoard::class)->build(CarbonImmutable::parse('2026-11-06'));
    }

    public function test_one_customer_is_one_lead_per_month_on_their_first_out_of_stock_day(): void
    {
        $this->delivery('0911', '2026-02-01', LogisticsOrder::TEAM_CRD);
        $this->delivery('0911', '2026-02-10', LogisticsOrder::TEAM_CRD);
        $this->delivery('0911', '2026-04-01', LogisticsOrder::TEAM_CRD);

        $snapshot = $this->snapshot();

        $this->assertSame(1, $this->month($snapshot, '2026-03')['crd_leads']);
        $this->assertSame(1, $snapshot['days']['2026-03-02']['crd_leads']);
        $this->assertSame(0, $snapshot['days']['2026-03-11']['crd_leads']);
        $this->assertSame(1, $this->month($snapshot, '2026-04')['crd_leads'] + $this->month($snapshot, '2026-05')['crd_leads']);
    }

    public function test_a_customer_in_both_teams_in_one_month_counts_once_under_crd(): void
    {
        // FSD runs out Mar 2; the CRD order comes after it, so the customer wasn't handled yet by then.
        $this->delivery('0922', '2026-02-01', LogisticsOrder::TEAM_FSD);
        $this->delivery('0922', '2026-02-20', LogisticsOrder::TEAM_CRD);

        $march = $this->month($this->snapshot(), '2026-03');

        $this->assertSame(1, $march['crd_leads']);
        $this->assertSame(0, $march['fsd_leads']);
    }

    public function test_an_order_in_both_delivery_records_counts_once(): void
    {
        $id = $this->delivery('1701', '2026-02-01', LogisticsOrder::TEAM_FSD);
        DeliveredOrder::create(['order_id' => $id, 'customer_name' => 'Buyer', 'phone_number' => '1701', 'product_raw' => 'Sinuxyl', 'qty' => 1, 'delivered_date' => '2025-12-20', 'source' => DeliveredOrder::SOURCE_PANCAKE]);

        $snapshot = $this->snapshot();

        $this->assertSame(1, $this->month($snapshot, '2026-03')['fsd_leads']);
        $this->assertSame(0, $this->month($snapshot, '2026-01')['fsd_leads']);
        $this->assertSame(1, $this->month($snapshot, '2026-02')['added']);
    }

    public function test_an_older_delivery_takes_its_team_page_and_customer_from_its_pancake_order(): void
    {
        // Delivered Dec 20, 2025, 1 × 30 days: runs out Jan 18. Sold by a CRD account, so a CRD lead, under Pancake's phone key.
        DeliveredOrder::create(['order_id' => 'D1', 'customer_name' => 'Buyer', 'phone_number' => '+63 917 000 1801', 'product_raw' => 'Sinuxyl', 'qty' => 1, 'delivered_date' => '2025-12-20', 'source' => DeliveredOrder::SOURCE_PANCAKE]);
        PancakeOrder::create([
            'pancake_order_id' => 'D1', 'ordered_on' => '2025-12-15', 'seller_name' => self::CRD_SELLER, 'phone_number' => '1801', 'phone_key' => '1801',
            'status' => 3, 'total_price' => 1000, 'page_id' => self::PAGE, 'items' => [['name' => 'Sinuxyl', 'qty' => 1]],
        ]);

        $january = $this->month($this->snapshot(), '2026-01');

        $this->assertSame(1, $january['crd_leads']);
        $this->assertSame(0, $january['fsd_leads']);
        $this->assertSame('1801', app(PresentationBoard::class)->listed('crd_leads', '2026-01', '2026-01')[0][0]);
    }

    public function test_a_delivery_without_its_own_quantity_uses_the_saved_one_over_the_order_items(): void
    {
        // 3 × 30 days from Feb 1 runs out May 1; the order's items say 1, which would be Mar 2.
        $id = $this->delivery('1501', '2026-02-01', LogisticsOrder::TEAM_FSD);
        LogisticsOrder::where('order_id', $id)->update(['qty' => null]);
        DeliveredOrder::create(['order_id' => $id, 'customer_name' => 'Buyer', 'phone_number' => '1501', 'product_raw' => 'Sinuxyl', 'qty' => 3, 'delivered_date' => '2026-02-01', 'source' => DeliveredOrder::SOURCE_PANCAKE]);

        $snapshot = $this->snapshot();

        $this->assertSame(0, $this->month($snapshot, '2026-03')['fsd_leads']);
        $this->assertSame(1, $this->month($snapshot, '2026-05')['fsd_leads']);
    }

    public function test_an_fsd_customer_already_handled_by_a_cra_is_not_an_fsd_lead(): void
    {
        $this->delivery('0933', '2026-02-01', LogisticsOrder::TEAM_FSD);
        PancakeOrder::create(['pancake_order_id' => 'H1', 'ordered_on' => '2026-01-20', 'seller_name' => self::CRD_SELLER, 'phone_key' => '0933', 'status' => 3, 'total_price' => 500]);
        $this->delivery('0944', '2026-02-01', LogisticsOrder::TEAM_FSD);

        $this->assertSame(1, $this->month($this->snapshot(), '2026-03')['fsd_leads']);
    }

    public function test_leads_follow_the_listed_pages_and_products(): void
    {
        $this->delivery('0955', '2026-02-01', LogisticsOrder::TEAM_FSD, page: '999');
        $this->delivery('0956', '2026-02-01', LogisticsOrder::TEAM_FSD, product: 'Not On The List');
        PancakePage::create(['name' => 'New Page', 'page_id' => '222', 'access_token' => 'token', 'is_active' => true, 'counts_from' => '2026-06-01']);
        $this->delivery('0957', '2026-02-01', LogisticsOrder::TEAM_FSD, page: '222');

        $march = $this->month($this->snapshot(), '2026-03');

        $this->assertSame(0, $march['fsd_leads'] + $march['fsd_waiting']);
    }

    public function test_an_order_without_its_page_waits_until_the_backfill_finishes_its_month(): void
    {
        $this->delivery('0966', '2026-02-01', LogisticsOrder::TEAM_FSD, page: null);

        $waiting = $this->month($this->snapshot(), '2026-03');
        $this->assertSame(0, $waiting['fsd_leads']);
        $this->assertSame(1, $waiting['fsd_waiting']);

        Setting::put(PancakePageBackfill::SETTING, json_encode([self::PAGE.'-2026-02']));

        $finished = $this->month($this->snapshot(), '2026-03');
        $this->assertSame(0, $finished['fsd_leads']);
        $this->assertSame(0, $finished['fsd_waiting']);
    }

    public function test_added_is_a_customers_first_delivery_from_fsd(): void
    {
        $this->delivery('0971', '2026-03-05', LogisticsOrder::TEAM_FSD);
        $this->delivery('0972', '2026-01-05', LogisticsOrder::TEAM_FSD);
        $this->delivery('0972', '2026-03-05', LogisticsOrder::TEAM_FSD);
        $this->delivery('0973', '2026-03-05', LogisticsOrder::TEAM_CRD);

        $snapshot = $this->snapshot();

        $this->assertSame(1, $this->month($snapshot, '2026-03')['added']);
        $this->assertSame(1, $this->month($snapshot, '2026-01')['added']);
    }

    private function craOrder(string $phone, string $day, string $seller = self::CRD_SELLER, int $status = 3): void
    {
        PancakeOrder::create([
            'pancake_order_id' => 'C'.++$this->seq, 'ordered_on' => $day, 'seller_name' => $seller, 'phone_number' => $phone, 'phone_key' => $phone,
            'status' => $status, 'total_price' => 500, 'conversion_type' => PancakeOrder::SEGMENTATION, 'items' => [['name' => 'Sinuxyl', 'qty' => 1]],
        ]);
    }

    public function test_a_due_lead_counts_as_ordered_only_with_a_cra_order_within_30_days_of_running_out(): void
    {
        // Each runs out Mar 2.
        $this->delivery('2001', '2026-02-01', LogisticsOrder::TEAM_FSD);
        $this->craOrder('2001', '2026-03-20');
        $this->delivery('2002', '2026-02-01', LogisticsOrder::TEAM_FSD);
        $this->craOrder('2002', '2026-04-02');
        $this->delivery('2003', '2026-02-01', LogisticsOrder::TEAM_FSD);
        $this->craOrder('2003', '2026-03-10', self::FSD_SELLER);
        $this->delivery('2004', '2026-02-01', LogisticsOrder::TEAM_CRD);
        $this->craOrder('2004', '2026-04-01');

        $march = $this->month($this->snapshot(), '2026-03');

        $this->assertSame(3, $march['fsd_leads']);
        $this->assertSame(1, $march['retained']);
        $this->assertSame(3, $march['retained_base']);
        $this->assertSame(1, $march['crd_leads']);
        $this->assertSame(1, $march['repeat']);
        $this->assertSame(2, $march['conversion_customers']);
        $this->assertSame(0.5, $march['conversion_rate']);
        $this->assertSame(['2001'], array_column(app(PresentationBoard::class)->listed('retained', '2026-03', '2026-03'), 0));
    }

    public function test_orders_split_by_when_they_came_against_running_out_and_add_up_to_orders(): void
    {
        $this->delivery('2101', '2026-02-01', LogisticsOrder::TEAM_FSD);
        $this->craOrder('2101', '2026-03-05');
        // Ordered 10 days before running out (Mar 2): not a lead.
        $this->delivery('2102', '2026-02-01', LogisticsOrder::TEAM_FSD);
        $this->craOrder('2102', '2026-02-20');
        // Ordered 39 days after running out (Mar 2).
        $this->delivery('2107', '2026-02-01', LogisticsOrder::TEAM_FSD);
        $this->craOrder('2107', '2026-04-10');
        // 8 days after running out (Mar 2), on a page not counted for leads.
        $this->delivery('2109', '2026-02-01', LogisticsOrder::TEAM_FSD, page: '999');
        $this->craOrder('2109', '2026-03-10');
        // Bought before, without a delivery on record.
        $this->craOrder('2108', '2026-02-01');
        $this->craOrder('2108', '2026-03-20');
        // Ran out Dec 20, 2025: its 30 days still claim a January order.
        $this->delivery('2103', '2025-11-21', LogisticsOrder::TEAM_FSD);
        $this->craOrder('2103', '2026-01-10');
        $this->craOrder('2104', '2026-03-15');
        $this->craOrder('2105', '2026-03-16', status: PancakeOrder::CANCELED);
        $this->craOrder('2106', '2026-03-17', self::FSD_SELLER);

        $range = app(PresentationBoard::class)->range($this->snapshot(), '2026-01', '2026-04', 'monthly');
        $totals = $range['totals'];

        $this->assertSame(1, $range['months'][0]['orders_fsd']);
        $this->assertSame(0, $range['months'][0]['fsd_leads']);
        $this->assertSame(2, $totals['orders_fsd']);
        $this->assertSame(0, $totals['orders_crd']);
        $this->assertSame(1, $totals['orders_within']);
        $this->assertSame(3, $totals['orders_in_range']);
        $this->assertSame(1, $totals['orders_early']);
        $this->assertEquals(10, $totals['early_days_average']);
        $this->assertSame(1, $totals['orders_late']);
        // Late, but still the FSD lead they were due as (2107); 2102 ordered early on an FSD supply.
        $this->assertSame(1, $totals['orders_late_fsd']);
        $this->assertSame(0, $totals['orders_late_other']);
        $this->assertSame(1, $totals['fsd_late']);
        // Late counts on the month of the late order (2107 was due in March, ordered in April).
        $this->assertSame(1, $range['months'][3]['fsd_late']);
        $this->assertSame(0, $range['months'][2]['fsd_late']);
        $this->assertSame(1, $totals['fsd_early']);
        $this->assertSame(0, $totals['crd_early']);
        // Every FSD retained customer: 2101 within 30 days, 2107 late, 2102 early.
        $this->assertSame([1, 3], [$totals['retained'], $totals['retained_total']]);
        $wins = collect(app(PresentationBoard::class)->wins($range['months'], $totals, CarbonImmutable::parse('2026-11-06')))->keyBy('kind');
        $this->assertSame('3 customers', $wins['fsd']['value']);
        $this->assertStringContainsString('1 within 30 days of running out', $wins['fsd']['line']);
        $this->assertStringContainsString('+ 1 late + 1 early', $wins['fsd']['line']);
        $this->assertSame(1, $totals['orders_reorder']);
        // 2104, 2108's first order and the canceled 2105 (canceled orders count, as in Shecom).
        $this->assertSame(3, $totals['orders_new']);
        $this->assertSame($totals['orders'], array_sum(array_map(fn (string $source) => $totals[$source], array_keys(PresentationBoard::ORDER_SOURCES))));

        // The card lists within range once, naming its parts on one line, so its rows add up to the total shown.
        app(PresentationBoard::class)->refresh();
        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-01', 'to' => '2026-04']))->assertOk()
            ->assertSeeInOrder(['Reordered within range', 'Of which: FSD leads 2 · CRD leads 0 · Not a due lead 1', 'Reordered early', 'Total orders', $totals['orders']]);
    }

    public function test_conversion_adds_late_and_early_customers_once_a_month(): void
    {
        // Due Mar 2 (CRD lead), orders Mar 20: converted.
        $this->delivery('2401', '2026-02-01', LogisticsOrder::TEAM_CRD);
        $this->craOrder('2401', '2026-03-20');
        // Supply runs to Apr 3; orders twice in March while not due: one early reorderer.
        $this->delivery('2402', '2026-03-05', LogisticsOrder::TEAM_CRD);
        $this->craOrder('2402', '2026-03-12');
        $this->craOrder('2402', '2026-03-18');
        // Due Mar 2 and orders a day early: early, but already on March's due list.
        $this->delivery('2403', '2026-02-01', LogisticsOrder::TEAM_CRD);
        $this->craOrder('2403', '2026-03-01');

        $march = $this->month($this->snapshot(), '2026-03');

        $this->assertSame(3, $march['orders_early']);
        $this->assertSame(1, $march['early_customers']);
        $this->assertSame(2, $march['crd_leads']);
        $this->assertSame(1, $march['repeat']);
        $this->assertSame(0.5, $march['due_conversion_rate']);
        // Conversion uses the cards' totals: 2401 repeat plus both early customers (2402, 2403), once each.
        $this->assertSame(2, $march['crd_early']);
        $this->assertSame(3, $march['repeat_total']);
        $this->assertSame(3, $march['conversion_customers']);
        $this->assertSame(4, $march['conversion_base']);
        $this->assertEqualsWithDelta(3 / 4, $march['conversion_rate'], 1e-9);
    }

    public function test_a_lead_still_within_its_30_days_is_counted_as_open(): void
    {
        // Runs out Oct 30; the snapshot is taken Nov 6.
        $this->delivery('2201', '2026-10-01', LogisticsOrder::TEAM_FSD);
        $this->delivery('2202', '2026-08-01', LogisticsOrder::TEAM_FSD);

        $snapshot = $this->snapshot();

        $this->assertSame(1, $this->month($snapshot, '2026-10')['fsd_open']);
        $this->assertSame(0, $this->month($snapshot, '2026-08')['fsd_open']);
    }

    public function test_churn_matches_customer_churn_and_adds_up_from_its_days(): void
    {
        $this->delivery('1001', '2026-05-01', LogisticsOrder::TEAM_CRD);
        $this->delivery('1002', '2026-05-02', LogisticsOrder::TEAM_FSD);
        $this->delivery('1002', '2026-06-10', LogisticsOrder::TEAM_FSD);

        $july = $this->month($this->snapshot(), '2026-07');
        $churn = app(CustomerChurn::class)->for(CarbonImmutable::parse('2026-07-01'), CarbonImmutable::parse('2026-07-31'));

        $this->assertSame($churn['all']['customers'], $july['all_due']);
        $this->assertSame($churn['all']['lost'], $july['all_lost']);
        $this->assertSame($churn['fsd']['lost'], $july['fsd_lost']);
        $this->assertSame($churn['crd']['lost'], $july['crd_lost']);
        $this->assertSame($churn['all']['reactivation'], $july['all_reactivation']);
    }

    public function test_sales_are_every_cra_order_but_deleted_canceled_and_untagged_too_as_shecom_counts_them(): void
    {
        $this->sale('2026-08-03', 1000);
        $this->sale('2026-08-04', 400, status: PancakeOrder::CANCELED);
        $this->sale('2026-08-05', 300, status: 7);
        $this->sale('2026-08-06', 900, shecom: 800);
        // Never tagged, after the tags started: Shecom still counts it as the CRA's sale.
        $this->sale('2026-08-07', 250)->forceFill(['conversion_type' => null])->save();
        PancakeOrder::create(['pancake_order_id' => 'NOTCRA', 'ordered_on' => '2026-08-03', 'seller_name' => self::FSD_SELLER, 'phone_key' => '09', 'status' => 3, 'total_price' => 5000, 'conversion_type' => PancakeOrder::SEGMENTATION]);

        $board = app(PresentationBoard::class);
        $range = $board->range($this->snapshot(), '2026-08', '2026-08', 'monthly');
        $from = CarbonImmutable::parse('2026-08-01');
        $to = CarbonImmutable::parse('2026-08-31');
        $breakdown = ConversionBreakdown::sum(app(ConversionBreakdown::class)->days(LeadGenerator::cras(), $from, $to)[$this->cra->id]);

        // Conversion Breakdown keeps tagged orders only and leaves canceled ones out of its order count.
        $this->assertEquals($breakdown['gross'] + 250, $range['totals']['gross']);
        $this->assertEquals(2450, $range['totals']['gross']);
        $this->assertSame(4, $range['totals']['orders']);
        $this->assertEquals(250, $range['totals']['untagged_gross']);
        $this->assertEquals(800, $range['totals']['shecom_gross']);
        $this->assertSame('Sinuxyl', $range['products'][0]['name']);
        $this->assertEquals(2450, $range['products'][0]['sales']);
        $this->assertSame(4, $range['products'][0]['orders']);
    }

    public function test_sales_split_into_segmentation_and_broadcast_by_tag_with_the_cvr_trackers_type_winning(): void
    {
        $this->sale('2026-07-03', 500, PancakeOrder::SEGMENTATION)->forceFill(['conversion_type' => null])->save();
        $this->sale('2026-08-03', 1000);
        $this->sale('2026-08-04', 600, PancakeOrder::BROADCAST);
        $switched = $this->sale('2026-08-05', 300, PancakeOrder::BROADCAST);
        $this->sale('2026-08-06', 200, PancakeOrder::BROADCAST, status: PancakeOrder::CANCELED);
        CvrOrderEntry::create(['pancake_order_id' => $switched->pancake_order_id, 'order_type' => PancakeOrder::SEGMENTATION]);

        $range = app(PresentationBoard::class)->range($this->snapshot(), '2026-07', '2026-08', 'monthly');
        $totals = $range['totals'];

        $this->assertEquals(1300, $totals['sc_gross']);
        $this->assertSame(2, $totals['sc_orders']);
        // The canceled Broadcast order counts too, as in Shecom.
        $this->assertEquals(800, $totals['bc_gross']);
        $this->assertSame(2, $totals['bc_orders']);
        $this->assertEquals(400, $totals['bc_aov']);
        $this->assertEquals(500, $totals['untagged_gross']);
        $this->assertEquals($totals['gross'], $totals['sc_gross'] + $totals['bc_gross'] + $totals['untagged_gross']);
        $this->assertEquals(500, $range['months'][0]['untagged_gross']);
    }

    public function test_a_snapshot_from_before_the_split_says_it_comes_with_the_next_refresh(): void
    {
        $this->sale('2026-08-03', 1000);
        $board = app(PresentationBoard::class);
        $board->refresh();
        $page = fn () => $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-08', 'to' => '2026-08']));
        $notice = "These figures appear after the board's next refresh";

        $page()->assertOk()->assertDontSee($notice);

        $old = $board->snapshot();
        foreach ($old['days'] as $day => $figures) {
            $old['days'][$day] = array_diff_key($figures, array_flip(['sc_gross', 'sc_orders', 'bc_gross', 'bc_orders', 'untagged_gross', 'untagged_orders']));
        }
        Cache::forever(PresentationBoard::CACHE_KEY, $old);

        $page()->assertOk()->assertSee($notice, false)->assertSee('₱1,000');
    }

    public function test_an_account_used_in_fsd_counts_as_crd_only_from_the_day_its_cra_joined(): void
    {
        config(['customers.crd_accounts_from' => ['Crd Rej  Vergara' => '2026-07-29']]);
        $this->sale('2026-07-28', 1000);
        $this->sale('2026-07-29', 400);
        // Delivered under the account before it was CRD's, so it runs out Mar 2 as an FSD lead.
        $this->delivery('0955', '2026-02-01', LogisticsOrder::TEAM_CRD);

        $snapshot = $this->snapshot();
        $july = $this->month($snapshot, '2026-07');
        $breakdown = ConversionBreakdown::sum(app(ConversionBreakdown::class)->days(LeadGenerator::cras(), CarbonImmutable::parse('2026-07-01'), CarbonImmutable::parse('2026-07-31'))[$this->cra->id]);

        $this->assertEquals(400, $july['gross']);
        $this->assertSame(1, $july['orders']);
        $this->assertEquals($breakdown['gross'], $july['gross']);
        $this->assertSame(1, $this->month($snapshot, '2026-03')['fsd_leads']);
        $this->assertSame(0, $this->month($snapshot, '2026-03')['crd_leads']);
        $this->assertSame(1, $this->month($snapshot, '2026-02')['added']);
    }

    public function test_an_order_is_split_by_its_pancake_item_prices_and_by_srp_for_an_item_without_one(): void
    {
        PancakeOrder::create([
            'pancake_order_id' => 'PRICED', 'ordered_on' => '2026-08-03', 'seller_name' => self::CRD_SELLER, 'phone_key' => '0978', 'status' => 3,
            'total_price' => 1299, 'conversion_type' => PancakeOrder::SEGMENTATION,
            'items' => [['name' => 'Sinuxyl', 'qty' => 1, 'price' => 500], ['name' => 'Lumicare Oil', 'qty' => 1, 'price' => 799]],
        ]);
        PancakeOrder::create([
            'pancake_order_id' => 'NOPRICE', 'ordered_on' => '2026-08-04', 'seller_name' => self::CRD_SELLER, 'phone_key' => '0979', 'status' => 3,
            'total_price' => 1000, 'conversion_type' => PancakeOrder::SEGMENTATION,
            'items' => [['name' => 'Sinuxyl', 'qty' => 1], ['name' => 'Garlic Oil', 'qty' => 1, 'price' => 500]],
        ]);

        $products = $this->products('2026-08');
        $others = array_column(app(PresentationBoard::class)->range($this->snapshot(), '2026-08', '2026-08', 'monthly')['others'], 'sales', 'name');

        // Sinuxyl without a price counts its ₱500 SRP: 500 + 500 of the second order.
        $this->assertEquals(1000, $products['Sinuxyl']['sales']);
        $this->assertEquals(['Lumicare Oil' => 799, 'Garlic Oil' => 500], $others);
    }

    public function test_shecoms_sale_goes_to_the_crd_product_and_an_upsold_add_on_is_valued_at_its_pancake_price(): void
    {
        Product::create(['name' => 'Haplunas', 'keywords' => 'Haplunas', 'consumption_days' => 30, 'srp' => 500, 'is_tsd' => true]);
        $this->order('0985', '2026-07-10', ['Sinuxyl' => 1]);
        // Shecom has 1,000: it leaves out the Haplunas child row.
        PancakeOrder::create([
            'pancake_order_id' => 'SYNCED', 'ordered_on' => '2026-08-03', 'seller_name' => self::CRD_SELLER, 'phone_key' => '0985', 'status' => 3,
            'total_price' => 1800, 'conversion_type' => PancakeOrder::SEGMENTATION,
            'items' => [['name' => 'Sinuxyl', 'qty' => 1, 'price' => 1000], ['name' => 'Haplunas', 'qty' => 1, 'price' => 800]],
        ])->forceFill(['shecom_sales' => 1000])->save();
        // Saved before item prices were kept: the add-on is worth what Shecom left out (1,500 − 900).
        $this->order('0985', '2026-08-04', ['Sinuxyl' => 1, 'Garlic Oil' => 1], total: 1500)->forceFill(['shecom_sales' => 900])->save();

        $products = $this->products('2026-08');

        $this->assertEquals(1900, $products['Sinuxyl']['sales']);
        $this->assertEquals(0, $products['Haplunas']['sales']);
        $this->assertEquals(800, $products['Haplunas']['upsell_value']);
        $this->assertEquals(['Haplunas' => 800, 'Garlic Oil' => 600], array_column($products['Sinuxyl']['upsold'], 'value', 'name'));
        $this->assertEquals(1400, $products['Sinuxyl']['upsold_value']);
    }

    public function test_an_add_on_tsd_processed_is_left_out_and_one_the_cra_sold_takes_its_share_so_the_breakdown_is_gross(): void
    {
        Product::create(['name' => 'Haplunas', 'keywords' => 'Haplunas', 'consumption_days' => 30, 'srp' => 500, 'is_tsd' => true]);
        $this->order('0986', '2026-07-10', ['Sinuxyl' => 1]);
        $priced = fn (string $id, string $day, int $haplunas, float $shecom, float $tsd) => PancakeOrder::create([
            'pancake_order_id' => $id, 'ordered_on' => $day, 'seller_name' => self::CRD_SELLER, 'phone_key' => '0986', 'status' => 3,
            'total_price' => 1000 + $haplunas, 'conversion_type' => PancakeOrder::SEGMENTATION,
            'items' => [['name' => 'Sinuxyl', 'qty' => 1, 'price' => 1000], ['name' => 'Haplunas', 'qty' => 1, 'price' => $haplunas]],
        ])->forceFill(['shecom_sales' => $shecom, 'shecom_tsd_sales' => $tsd])->save();
        // Telesales processed the Haplunas (Shecom's child row): TSD's sale, not the CRA's.
        $priced('TSDS', '2026-08-05', 800, 1000, 800);
        // The CRA sold the Haplunas: Shecom's 1,500 includes it, split by Pancake's prices.
        $priced('CRAS', '2026-08-03', 500, 1500, 0);

        $range = app(PresentationBoard::class)->range($this->snapshot(), '2026-08', '2026-08', 'monthly');
        $products = array_column($range['products'], null, 'name');
        $split = UpsellBreakdown::totals($range, ['Haplunas']);

        $this->assertEquals(2000, $products['Sinuxyl']['sales']);
        $this->assertEquals(500, $products['Haplunas']['sales']);
        $this->assertSame(1, $products['Haplunas']['orders']);
        $this->assertEquals(['Haplunas' => 500], array_column($products['Sinuxyl']['upsold'], 'value', 'name'));
        $this->assertEquals(2500, $range['totals']['gross']);
        $this->assertEquals(2000, $split['main']);
        $this->assertEquals(500, $split['upsell']);
        $this->assertEquals($range['totals']['gross'], $split['total']);
    }

    public function test_top_products_shows_its_own_dates_and_rejects_a_backwards_range(): void
    {
        $this->sale('2026-08-03', 1000);
        $this->sale('2026-08-20', 400);
        app(PresentationBoard::class)->refresh();

        $top = app(PresentationBoard::class)->products(app(PresentationBoard::class)->snapshot(), '2026-08-15', '2026-08-21');

        $this->assertEquals(400, $top['products'][0]['sales']);
        $this->assertEquals(400, $top['gross']);
        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-08', 'to' => '2026-08', 'products_from' => '2026-08-15', 'products_to' => '2026-08-21']))
            ->assertOk()->assertSee('Aug 15 – Aug 21, 2026')->assertSee('Same as the months')->assertSee('gross ₱400');
        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['products_from' => '2026-08-21', 'products_to' => '2026-08-15']))
            ->assertSessionHasErrors('products_to');
    }

    public function test_others_opens_into_the_unlisted_items_it_holds(): void
    {
        PancakeOrder::create([
            'pancake_order_id' => 'MIX', 'ordered_on' => '2026-08-03', 'seller_name' => self::CRD_SELLER, 'phone_key' => '0977', 'status' => 3,
            'total_price' => 1500, 'conversion_type' => PancakeOrder::SEGMENTATION, 'items' => [['name' => 'Sinuxyl', 'qty' => 1], ['name' => 'Mystery Tea', 'qty' => 2]],
        ]);
        $this->sale('2026-08-04', 300)->forceFill(['items' => [['name' => 'Garlic Oil', 'qty' => 1]]])->save();
        $board = app(PresentationBoard::class);
        $board->refresh();

        $others = $board->range($board->snapshot(), '2026-08', '2026-08', 'monthly')['others'];

        // Highest sales first: an item without an SRP takes a small share of its order.
        $this->assertSame(['Garlic Oil', 'Mystery Tea'], array_column($others, 'name'));
        $this->assertSame([1, 2], array_column($others, 'qty'));
        $this->assertSame([1, 1], array_column($others, 'orders'));
        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-08', 'to' => '2026-08']))
            ->assertOk()->assertSee('2 items not in Product Consumption')->assertSee('Mystery Tea')->assertSee('Garlic Oil');
    }

    /**
     * A Pancake order of $items (name => qty) for $phone; a CRA's tagged order unless another seller is given.
     *
     * @param  array<string, int>  $items
     */
    private function order(string $phone, string $day, array $items, float $total = 1000, string $seller = self::CRD_SELLER, int $status = 3): PancakeOrder
    {
        return PancakeOrder::create([
            'pancake_order_id' => 'O'.++$this->seq, 'ordered_on' => $day, 'seller_name' => $seller, 'phone_key' => $phone, 'status' => $status,
            'total_price' => $total, 'conversion_type' => $seller === self::CRD_SELLER ? PancakeOrder::SEGMENTATION : null,
            'items' => collect($items)->map(fn (int $qty, string $name) => ['name' => $name, 'qty' => $qty])->values()->all(),
        ]);
    }

    /**
     * @return array<string, array<string, mixed>> product name => its Top products row
     */
    private function products(string $month): array
    {
        return array_column(app(PresentationBoard::class)->range($this->snapshot(), $month, $month, 'monthly')['products'], null, 'name');
    }

    public function test_a_product_new_to_the_customer_on_an_order_with_one_they_bought_before_is_upsold_on_that_product(): void
    {
        Product::create(['name' => 'Lumicare', 'keywords' => 'Lumicare', 'consumption_days' => 30, 'srp' => 250]);
        // Bought from FSD before: any seller counts.
        $this->order('0911', '2026-07-10', ['Sinuxyl' => 1], seller: self::FSD_SELLER);
        $this->order('0911', '2026-08-03', ['Sinuxyl' => 2, 'Lumicare' => 2], total: 1500);

        $products = $this->products('2026-08');
        $range = app(PresentationBoard::class)->range($this->snapshot(), '2026-08', '2026-08', 'monthly');

        // 1,500 split by qty × SRP: Sinuxyl 1,000, Lumicare 500.
        $this->assertEquals(0, $products['Sinuxyl']['upsell_value']);
        $this->assertEquals(500, $products['Sinuxyl']['upsold_value']);
        $this->assertEquals([['sales' => 500, 'value' => 500, 'orders' => 1, 'qty' => 2, 'name' => 'Lumicare']], $products['Sinuxyl']['upsold']);
        $this->assertEquals(500, $products['Lumicare']['upsell_value']);
        $this->assertSame(1, $products['Lumicare']['upsell_orders']);
        $this->assertSame(2, $products['Lumicare']['upsell_qty']);
        $this->assertEquals(500, $range['totals']['upsell_value']);
        $this->assertSame(1, $range['totals']['upsell_orders']);
    }

    public function test_an_order_without_a_product_bought_before_is_all_main(): void
    {
        Product::create(['name' => 'Lumicare', 'keywords' => 'Lumicare', 'consumption_days' => 30, 'srp' => 250]);
        // First order, a same-day order, and a switch to only a new product.
        $this->order('0921', '2026-08-03', ['Sinuxyl' => 1, 'Lumicare' => 1]);
        $this->order('0921', '2026-08-03', ['Lumicare' => 1]);
        $this->order('0922', '2026-07-10', ['Sinuxyl' => 1]);
        $this->order('0922', '2026-08-04', ['Lumicare' => 1]);

        $products = $this->products('2026-08');

        $this->assertEquals(0, $products['Lumicare']['upsell_value']);
        $this->assertSame([], $products['Sinuxyl']['upsold']);
    }

    public function test_a_canceled_order_is_not_a_product_bought_before(): void
    {
        Product::create(['name' => 'Lumicare', 'keywords' => 'Lumicare', 'consumption_days' => 30, 'srp' => 250]);
        $this->order('0931', '2026-07-10', ['Sinuxyl' => 1], status: PancakeOrder::CANCELED);
        $this->order('0931', '2026-08-03', ['Sinuxyl' => 1, 'Lumicare' => 1]);

        $this->assertEquals(0, $this->products('2026-08')['Lumicare']['upsell_value']);
    }

    public function test_a_product_bought_before_it_was_on_product_consumption_is_not_an_upsell(): void
    {
        Product::create(['name' => 'Lumicare', 'keywords' => 'Lumicare', 'consumption_days' => 30, 'srp' => 250, 'counts_from' => '2026-08-01']);
        // In July Lumicare wasn't listed yet, so that order filed it under its own name.
        $this->order('0941', '2026-07-10', ['Sinuxyl' => 1, 'Lumicare Oil' => 1]);
        $this->order('0941', '2026-08-03', ['Sinuxyl' => 1, 'Lumicare Oil' => 1]);

        $this->assertEquals(0, $this->products('2026-08')['Lumicare']['upsell_value']);
    }

    public function test_an_item_sold_as_a_product_bought_before_is_not_an_upsell_though_it_is_a_tsd_product_later(): void
    {
        Product::create(['name' => 'Sinuxyl Inhaler', 'keywords' => 'Sinuxyl Nasal Inhaler', 'consumption_days' => 30, 'srp' => 500, 'is_tsd' => true, 'counts_from' => '2026-09-01']);
        // Before September the inhaler is sold as Sinuxyl, which the customer bought in July.
        $this->order('0945', '2026-07-10', ['Sinuxyl' => 1]);
        $this->order('0945', '2026-08-03', ['Sinuxyl Nasal Inhaler' => 1]);

        $products = $this->products('2026-08');

        $this->assertEquals(0, $products['Sinuxyl']['upsell_value']);
        $this->assertSame([], $products['Sinuxyl']['upsold']);
    }

    public function test_an_upsell_is_filed_once_under_the_biggest_product_bought_before(): void
    {
        Product::create(['name' => 'Clear Sight', 'keywords' => 'Clear Sight', 'consumption_days' => 30, 'srp' => 1000]);
        $this->order('0951', '2026-07-10', ['Sinuxyl' => 1, 'Clear Sight' => 1]);
        $this->order('0951', '2026-08-03', ['Sinuxyl' => 1, 'Clear Sight' => 1, 'Garlic Oil' => 1], total: 1501);

        $products = $this->products('2026-08');

        $this->assertSame(['Garlic Oil'], array_column($products['Clear Sight']['upsold'], 'name'));
        $this->assertSame([], $products['Sinuxyl']['upsold']);
        // Unlisted, so it's Others' upsell and its own item's.
        $this->assertEquals(1, $products[PresentationBoard::OTHERS]['upsell_value']);
    }

    public function test_top_products_compares_main_with_the_tsd_upsold_and_keeps_other_products_added_apart(): void
    {
        Product::create(['name' => 'Haplunas', 'keywords' => 'Haplunas', 'consumption_days' => 30, 'srp' => 500, 'is_tsd' => true]);
        Product::create(['name' => 'Lumicare', 'keywords' => 'Lumicare', 'consumption_days' => 30, 'srp' => 250]);
        $this->order('0961', '2026-07-10', ['Sinuxyl' => 1]);
        // A product new to the customer (Lumicare) and a TSD add-on (Haplunas), each on its own Sinuxyl order.
        $this->order('0961', '2026-08-03', ['Sinuxyl' => 2, 'Lumicare' => 2], total: 1500);
        $this->order('0961', '2026-08-05', ['Sinuxyl' => 1, 'Haplunas' => 1], total: 1000);
        app(PresentationBoard::class)->refresh();

        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-08', 'to' => '2026-08']))
            ->assertOk()
            // The bar: Sinuxyl's own ₱1,500 against the ₱500 of TSD upsold on its orders; Lumicare isn't in it.
            ->assertSee('+₱500 TSD')
            ->assertSeeInOrder(['75.0% main', '25.0% TSD'])
            // Its breakdown: main vs TSD (TSD on 1 of its 2 orders), the TSD added, then the other products added apart.
            ->assertSeeInOrder(['Main vs TSD on Sinuxyl orders', 'TSD added on 50.0% of orders', '₱1,500', '₱500'])
            ->assertSeeInOrder(['TSD products added', 'Haplunas', 'Other products added on Sinuxyl orders', '₱500', 'Lumicare'])
            // By upsell %, the month-by-month table shows each month's TSD %: July 0%, August 25% (+25 pts), Overall
            // over the months picked (August; one month, so no Best).
            ->assertSeeInOrder(['data-upsell-by-month', 'Sinuxyl', '0.0%', '25.0%', '₱500 TSD', '▲ +25.0 pts', '25.0%', '₱500 of ₱2,000'], false);
    }

    public function test_a_tsd_product_counts_as_upsell_in_its_own_row_also_bought_alone(): void
    {
        Product::create(['name' => 'Haplunas', 'keywords' => 'Haplunas', 'consumption_days' => 30, 'srp' => 500, 'is_tsd' => true]);
        $this->order('0971', '2026-08-03', ['Sinuxyl' => 1]);
        // Bought with no main product: still an upsell.
        $this->order('0972', '2026-08-04', ['Haplunas' => 1], total: 500);
        app(PresentationBoard::class)->refresh();

        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-08', 'to' => '2026-08']))
            ->assertOk()
            ->assertSeeInOrder(['Sales breakdown', 'Main product', '₱1,000', '66.7%', 'Upsell', '₱500', '33.3%', 'TSD Product', '₱500', 'Total', '₱1,500', '100%'])
            // Listed in the TSD row, not ranked with the products.
            ->assertSeeInOrder(['data-product-rows', 'Sinuxyl', 'TSD Product', 'Haplunas'], false)
            ->assertSee('0.0% main')
            // By upsell %, the donut is the products' main vs TSD upsold and the legend ranks them by TSD %.
            ->assertSeeInOrder(['Donut: main vs TSD upsold of these dates; the legend ranks the products by TSD %', '0.0%', 'Sinuxyl', '0.0%']);
    }

    public function test_totals_add_the_months_and_weeks_add_up_to_their_month(): void
    {
        $this->delivery('1101', '2026-02-01', LogisticsOrder::TEAM_FSD);
        $this->delivery('1101', '2026-03-10', LogisticsOrder::TEAM_FSD);
        $this->delivery('1102', '2026-02-20', LogisticsOrder::TEAM_FSD);

        $board = app(PresentationBoard::class);
        $snapshot = $this->snapshot();
        $weekly = $board->range($snapshot, '2026-03', '2026-03', 'weekly');
        $both = $board->range($snapshot, '2026-03', '2026-04', 'daily');

        $this->assertSame(3, $both['totals']['fsd_leads']);
        $this->assertSame($weekly['totals']['fsd_leads'], collect($weekly['periods'])->sum('fsd_leads'));
        $this->assertCount(61, $both['periods']);
    }

    public function test_cra_performance_gross_matches_the_boards_sales_and_engagements_divide_by_days_with_any(): void
    {
        $this->sale('2026-06-03', 700)->forceFill(['conversion_type' => null])->save();
        $this->sale('2026-08-03', 1000);
        $this->sale('2026-08-04', 400, status: PancakeOrder::CANCELED);
        $this->sale('2026-08-06', 900, shecom: 800);
        PancakeEngagement::create(['pancake_user_id' => 'U1', 'staff_name' => self::CRD_SELLER, 'date' => '2026-08-03', 'engagements' => 30]);
        PancakeEngagement::create(['pancake_user_id' => 'U1', 'staff_name' => self::CRD_SELLER, 'date' => '2026-08-04', 'engagements' => 10]);
        $this->mock(DailyIncomeStatement::class)->shouldReceive('netIncome')->andReturn([$this->cra->id => 0.0]);

        $cras = app(PresentationBoardCras::class);
        $snapshot = $cras->build(CarbonImmutable::parse('2026-11-06'));
        $row = $cras->range($snapshot, '2026-08', '2026-08')['rows'][0];
        $board = app(PresentationBoard::class)->range($this->snapshot(), '2026-08', '2026-08', 'monthly');

        $this->assertEquals($board['totals']['gross'], $row['gross']);
        $this->assertEquals(2200, $row['gross']);
        // The canceled order counts as an order too, as in Shecom.
        $this->assertSame(3, $row['orders']);
        $this->assertEqualsWithDelta(2200 / 3, $row['aov'], 0.01);
        $this->assertSame($board['totals']['orders'], $row['orders']);
        // Three customers on three days, all Segmentation: one a day; 40 Pancake engagements over the 2 days with any.
        $this->assertEquals(1, $row['convert_per_day']);
        $this->assertEquals(1, $row['segmentation_per_day']);
        $this->assertEquals(0, $row['broadcast_per_day']);
        $this->assertEquals(20, $row['engagements_per_day']);
        $this->assertNull($row['leads_per_day']);
        $this->assertEquals(2900, $cras->range($snapshot, '2026-01', '2026-11')['gross']);
    }

    public function test_a_cra_who_left_counts_for_the_months_they_sold_on_the_board_and_in_cra_performance(): void
    {
        $left = User::create([
            'email' => 'rose@example.com', 'display_name' => 'Rose', 'pancake_name' => 'CRD ROSE', 'role_id' => Role::firstWhere('slug', Role::CRA)->id,
            'is_active' => false,
        ]);
        $left->forceFill(['deactivated_at' => '2026-09-20 03:00:00'])->save();
        Setting::put('customers.crd_accounts', json_encode([self::CRD_SELLER, 'CRD ROSE']));
        $sold = fn (string $id, string $day) => PancakeOrder::create([
            'pancake_order_id' => $id, 'ordered_on' => $day, 'seller_name' => 'CRD ROSE', 'phone_key' => '09'.$id, 'status' => 3,
            'total_price' => 600, 'conversion_type' => PancakeOrder::SEGMENTATION, 'items' => [['name' => 'Sinuxyl', 'qty' => 1]],
        ]);
        $sold('R1', '2026-08-10');
        $sold('R2', '2026-09-10');
        // After she left her account isn't a CRA's any more.
        $sold('R3', '2026-10-10');
        $this->sale('2026-08-03', 1000);
        $this->mock(DailyIncomeStatement::class)->shouldReceive('netIncome')->andReturn([]);

        $board = app(PresentationBoard::class)->range($this->snapshot(), '2026-08', '2026-10', 'monthly');
        $cras = app(PresentationBoardCras::class);
        $performance = $cras->range($cras->build(CarbonImmutable::parse('2026-11-06')), '2026-08', '2026-10');

        $this->assertSame([2, 1, 0], array_column($board['months'], 'orders'));
        $this->assertEquals(2200, $board['totals']['gross']);
        $this->assertEquals($board['totals']['gross'], $performance['gross']);
        $this->assertEquals(['Regina' => 1000, 'Rose' => 1200], collect($performance['rows'])->mapWithKeys(fn (array $row) => [$row['user']->display_name => $row['gross']])->all());
    }

    public function test_capacity_to_convert_counts_customers_a_day_out_of_the_leads_on_her_list(): void
    {
        $day = CarbonImmutable::parse('2026-08-10');
        $listed = WorkingDate::leadDayFor($day)->toDateString();
        foreach (['A1', 'A2', 'A3', 'A4'] as $orderId) {
            Lead::create([
                'order_id' => $orderId, 'customer_name' => 'Buyer', 'phone_number' => '09'.$orderId, 'product_name' => 'Sinuxyl', 'qty' => 1, 'delivered_date' => '2026-07-01',
                'consumption_days' => 30, 'est_out_of_stock_date' => $listed, 'listed_on' => $listed, 'lead_type' => Lead::TYPE_CRD, 'assigned_to' => $this->cra->id,
            ]);
        }
        $order = fn (string $phone, string $type) => PancakeOrder::create([
            'pancake_order_id' => 'K'.++$this->seq, 'ordered_on' => '2026-08-10', 'seller_name' => self::CRD_SELLER, 'phone_key' => $phone,
            'status' => 3, 'total_price' => 500, 'conversion_type' => $type, 'items' => [['name' => 'Sinuxyl', 'qty' => 1]],
        ]);
        // One Segmentation customer (twice in the day: once) and one Broadcast customer.
        $order('0911', PancakeOrder::SEGMENTATION);
        $order('0911', PancakeOrder::SEGMENTATION);
        $order('0922', PancakeOrder::BROADCAST);
        $this->mock(DailyIncomeStatement::class)->shouldReceive('netIncome')->andReturn([]);

        $cras = app(PresentationBoardCras::class);
        $row = $cras->range($cras->build(CarbonImmutable::parse('2026-11-06')), '2026-08', '2026-08')['rows'][0];

        $this->assertEquals(2, $row['convert_per_day']);
        $this->assertEquals(4, $row['leads_per_day']);
        $this->assertEquals(1, $row['segmentation_per_day']);
        $this->assertEquals(1, $row['broadcast_per_day']);
        $this->assertSame(3, $row['orders']);
    }

    public function test_cra_performance_ni_shows_only_with_november_in_the_range_and_ranks_by_gross(): void
    {
        $other = User::create([
            'email' => 'lhea@example.com', 'display_name' => 'Lhea', 'pancake_name' => 'CRD LHEA',
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true,
        ]);
        $empty = ['gross' => 0.0, 'answered' => 0, 'answered_days' => 0, 'ni' => null];
        $snapshot = [
            'months' => [
                '2026-10' => [$this->cra->id => [...$empty, 'gross' => 100.0], $other->id => [...$empty, 'gross' => 900.0]],
                '2026-11' => [$this->cra->id => [...$empty, 'gross' => 100.0, 'ni' => -50.0], $other->id => [...$empty, 'gross' => 100.0, 'ni' => 0.0]],
            ],
            'high_value' => [$this->cra->id => ['high_aov' => 3, 'vip' => 1]],
        ];
        $cras = app(PresentationBoardCras::class);

        $october = $cras->range($snapshot, '2026-10', '2026-10');
        $this->assertSame('Lhea', $october['rows'][0]['user']->displayName());
        $this->assertSame(1, $october['rows'][0]['rank']);
        $this->assertEquals(.9, $october['rows'][0]['share']);
        $this->assertNull($october['rows'][0]['ni']);

        $both = $cras->range($snapshot, '2026-10', '2026-11');
        $this->assertEquals(0.0, $both['rows'][0]['ni']);
        $this->assertNotNull($both['rows'][0]['ni']);
        $this->assertEquals(-50.0, $both['rows'][1]['ni']);
        $this->assertSame(3, $both['high_aov']);
    }

    public function test_cra_performance_counts_high_aov_and_vip_under_the_cra_assigned_now(): void
    {
        $this->mock(HighValueCustomers::class, function ($mock) {
            $mock->shouldReceive('all')->andReturn([
                '9171' => ['high_aov' => true, 'vip' => true],
                '9172' => ['high_aov' => true, 'vip' => false],
                '9173' => ['high_aov' => true, 'vip' => false],
            ]);
            $mock->shouldReceive('crasFor')->andReturn(['9171' => $this->cra->id, '9172' => $this->cra->id]);
        });
        $this->mock(DailyIncomeStatement::class)->shouldReceive('netIncome')->andReturn([$this->cra->id => 0.0]);

        $high = app(PresentationBoardCras::class)->build(CarbonImmutable::parse('2026-11-06'))['high_value'][$this->cra->id];

        $this->assertSame(['high_aov' => 2, 'vip' => 1], $high);
    }

    public function test_the_page_shows_each_cras_card_and_says_so_until_the_first_cra_snapshot(): void
    {
        Cache::forever(PresentationBoard::CACHE_KEY, $this->snapshot());

        $this->actingAs($this->supervisor)->get(route('presentation-board.index'))
            ->assertOk()->assertSee('These figures appear after the next scheduled refresh.');

        Cache::forever(PresentationBoardCras::CACHE_KEY, [
            'months' => [
                '2026-10' => [$this->cra->id => ['gross' => 1000.0, 'orders' => 2, 'converted' => 60, 'converted_days' => 2, 'converted_sc' => 60, 'converted_bc' => 0, 'converted_untagged' => 0, 'leads' => 200, 'lead_days' => 2, 'engagements' => 40, 'engagement_days' => 2, 'ni' => null]],
                '2026-11' => [$this->cra->id => ['gross' => 2000.0, 'orders' => 2, 'converted' => 120, 'converted_days' => 2, 'converted_sc' => 100, 'converted_bc' => 20, 'converted_untagged' => 0, 'leads' => 200, 'lead_days' => 2, 'engagements' => 50, 'engagement_days' => 1, 'ni' => -500.0]],
            ],
            'high_value' => [$this->cra->id => ['high_aov' => 7, 'vip' => 2]],
        ]);

        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-10', 'to' => '2026-11']))
            ->assertOk()
            // Months picked, so the heading names them rather than "year to date".
            ->assertSee('CRA performance, Oct 2026 – Nov 2026')
            ->assertSee('Regina')
            ->assertSee('−₱500')
            ->assertSee('100.0% of team gross')
            // Each month's dot opens its gross, orders and AOV, and its change from the month before.
            ->assertSeeInOrder(['data-cra-dot="1"', 'Nov 1–6 2026', '₱2,000', '2 orders · AOV ₱1,000', 'vs Oct'], false)
                        // High AOV and VIP beside her name.
            ->assertSeeInOrder(['Regina', 'High AOV', '7', 'VIP', '2'], false)
            // Capacity to convert: 60 customers a day of 100 leads a day, then its parts for the month shown.
            ->assertSeeInOrder(['data-cra-compare="default"', 'Nov 1–6 vs Oct', 'AOV', '₱1,000', '₱500', 'Average capacity to convert a day', 'of an average of 100 leads a day · 60%', '60', '30', 'Segmentation', '50', 'Broadcast', '10', 'Pancake engagements', '50'], false)
            ->assertDontSee('These figures appear after the next scheduled refresh.');
    }

    public function test_a_cra_card_compares_with_her_first_full_month_not_one_she_started_partway(): void
    {
        Cache::forever(PresentationBoard::CACHE_KEY, $this->snapshot());
        $month = fn (float $gross, int $orders) => [$this->cra->id => ['gross' => $gross, 'orders' => $orders, 'ni' => null]];
        // Her account counts from Jul 29: three July orders, then whole months.
        Cache::forever(PresentationBoardCras::CACHE_KEY, [
            'months' => [
                '2026-06' => $month(0, 0),
                '2026-07' => $month(3000, 3),
                '2026-08' => $month(350000, 400),
                '2026-09' => $month(360000, 410),
                '2026-10' => $month(340000, 400),
                '2026-11' => $month(70000, 80),
            ],
            'high_value' => [],
        ]);

        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-07', 'to' => '2026-11']))
            ->assertOk()
            ->assertSeeInOrder(['data-cra-compare="default"', 'Nov 1–6 vs Aug', 'vs Aug, her first full month', '₱350K'], false)
            // August against July: the month she started partway is named, not compared.
            ->assertSeeInOrder(['data-cra-dot="1"', 'vs Jul, a part month'], false)
            ->assertSeeInOrder(['data-cra-compare="1"', 'Aug vs Jul', '₱350K', '₱3,000', 'part month'], false)
            ->assertSeeInOrder(['CRAs by month, side by side', 'Regina', '₱3,000', 'part month', '₱350K', '400 orders', '₱360K', '▲ +2.9%'], false)
            ->assertDontSee('11,566.7%');
    }

    public function test_a_cra_with_no_full_month_yet_is_compared_with_her_part_month_and_says_so(): void
    {
        Cache::forever(PresentationBoard::CACHE_KEY, $this->snapshot());
        Cache::forever(PresentationBoardCras::CACHE_KEY, [
            'months' => [
                '2026-09' => [$this->cra->id => ['gross' => 0.0, 'orders' => 0, 'ni' => null]],
                '2026-10' => [$this->cra->id => ['gross' => 1000.0, 'orders' => 1, 'ni' => null]],
                '2026-11' => [$this->cra->id => ['gross' => 30000.0, 'orders' => 30, 'ni' => null]],
            ],
            'high_value' => [],
        ]);

        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-10', 'to' => '2026-11']))
            ->assertOk()
            ->assertSeeInOrder(['data-cra-compare="default"', 'Nov 1–6 vs Oct', 'vs Oct, a part month: no full month yet', '₱30K', '₱1,000', 'part month'], false);
    }

    public function test_a_change_over_tenfold_reads_as_a_multiple(): void
    {
        Cache::forever(PresentationBoard::CACHE_KEY, $this->snapshot());
        Cache::forever(PresentationBoardCras::CACHE_KEY, [
            'months' => [
                '2026-08' => [$this->cra->id => ['gross' => 10000.0, 'orders' => 10, 'ni' => null]],
                '2026-09' => [$this->cra->id => ['gross' => 10000.0, 'orders' => 10, 'ni' => null]],
                '2026-10' => [$this->cra->id => ['gross' => 200000.0, 'orders' => 200, 'ni' => null]],
            ],
            'high_value' => [],
        ]);

        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-09', 'to' => '2026-10']))
            ->assertOk()
            ->assertSeeInOrder(['CRAs by month, side by side', 'Regina', '₱200K', '▲ 20.0×'], false)
            ->assertDontSee('+1,900.0%');
    }

    public function test_an_exclusive_cra_gets_their_own_section_and_other_cras_do_not(): void
    {
        $this->sale('2026-11-03', 1000);
        app(PresentationBoard::class)->refresh();
        $board = fn () => $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-11', 'to' => '2026-11']));

        app(PresentationBoardCras::class)->refresh();
        $board()->assertOk()->assertDontSee('Leads on her list');

        $this->cra->update(['exclusive_from' => '2026-10-01']);

        // Worked out by the CRA refresh, not inside the page view.
        $board()->assertOk()->assertDontSee('Leads on her list');

        app(PresentationBoardCras::class)->refresh();
        // The exclusive vs normal sales chart is gone.
        $board()->assertOk()->assertSeeInOrder(['Exclusive leads · Regina', 'Leads on her list'])->assertDontSee('Her exclusive vs normal sales');
        $board()->assertOk()->assertSee(' quota) · running 0 of ');
        // Her share of every CRA's revenue, with the amounts behind it.
        $board()->assertOk()->assertSeeInOrder(['CRA revenue share', '₱1,000', '100.0% of ₱1,000 CRA revenue'])->assertDontSee('Share of team gross')->assertDontSee('vs an even share');
        // Her month goals as the Exclusive Lead Tracker shows them, with a link to it.
        $board()->assertOk()->assertSeeInOrder(['Month goals', 'Open in the Exclusive Lead Tracker', 'Leads', 'Repeat purchases', 'Confirmed orders']);
    }

    public function test_the_page_needs_its_permission_and_says_so_until_the_first_snapshot(): void
    {
        $this->actingAs($this->cra)->get(route('presentation-board.index'))->assertForbidden();

        $this->actingAs($this->supervisor)->get(route('presentation-board.index'))
            ->assertOk()->assertSee('being prepared');
    }

    public function test_the_page_shows_the_backfill_label_only_until_it_finishes(): void
    {
        $this->sale('2026-08-03', 1000);
        app(PresentationBoard::class)->refresh();

        $this->actingAs($this->supervisor)->get(route('presentation-board.index'))
            ->assertOk()
            ->assertSee('In short')
            ->assertSee('Overall total sales')
            ->assertSee('₱1,000')
            ->assertSee('Older months may still go up or down until it finishes.')
            ->assertSee('0 of 17 page-months loaded', false);

        $done = array_map(fn (int $i) => self::PAGE.'-'.CarbonImmutable::parse('2025-06-01')->addMonths($i)->format('Y-m'), range(0, 16));
        Setting::put(PancakePageBackfill::SETTING, json_encode($done));

        $this->get(route('presentation-board.index'))->assertOk()->assertDontSee('Older months may still');
    }

    public function test_a_figure_opens_the_same_customers_it_counts(): void
    {
        $this->delivery('1301', '2026-02-01', LogisticsOrder::TEAM_FSD);
        $this->delivery('1301', '2026-02-10', LogisticsOrder::TEAM_FSD);
        $this->delivery('1302', '2026-02-03', LogisticsOrder::TEAM_CRD);
        $this->delivery('1303', '2026-02-04', LogisticsOrder::TEAM_FSD, page: null);
        $board = app(PresentationBoard::class);
        $board->refresh();
        $march = $this->month($board->snapshot(), '2026-03');

        foreach (['fsd_leads' => ['1301'], 'crd_leads' => ['1302'], 'fsd_waiting' => ['1303']] as $metric => $customers) {
            $rows = $board->listed($metric, '2026-03', '2026-03');
            $this->assertSame($customers, array_column($rows, 0));
            $this->assertSame($march[$metric], count($rows));
        }

        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-03', 'to' => '2026-03']))
            ->assertOk()
            ->assertSee(route('presentation-board.customers', ['metric' => 'fsd_leads', 'from' => '2026-03', 'to' => '2026-03']));

        $this->get(route('presentation-board.index'))->assertOk()
            ->assertSee(route('customers.churn', ['from' => '2026-07-01', 'to' => '2026-11-06', 'status' => 'lost', 'list' => 'fsd']));
        $this->get(route('presentation-board.customers', ['metric' => 'fsd_leads', 'from' => '2026-03', 'to' => '2026-03']))
            ->assertOk()->assertSee('FSD leads')->assertSee('1 customer,')->assertSeeInOrder(['1301', 'Sinuxyl', 'L1', 'Feb 1, 2026', 'Mar 2, 2026']);
    }

    /**
     * Three customers delivered on $delivered: a High AOV one, a VIP and a plain one, with their names, on team $team.
     *
     * @return array{high_aov: string, vip: string, plain: string} order ids
     */
    private function valuedCustomers(string $delivered): array
    {
        // The ₱500 product's CLTV is ₱5,000 here: Vina reached it, Ana's ₱2,500 is only High AOV.
        config(['customers.high_aov_min' => 2000, 'customers.cltv_units' => 10]);
        $orders = [];
        foreach ([['high_aov', '9171111111', 'Ana Cruz', 2500, 1], ['vip', '9172222222', 'Vina Lim', 15000, 2], ['plain', '9173333333', 'Ben Reyes', 500, 1]] as [$key, $phone, $name, $total, $qty]) {
            $orders[$key] = $this->delivery($phone, $delivered, LogisticsOrder::TEAM_CRD, qty: $qty);
            LogisticsOrder::where('order_id', $orders[$key])->update(['customer_name' => $name]);
            PancakeOrder::where('pancake_order_id', $orders[$key])->update(['total_price' => $total, 'customer_name' => $name, 'conversion_type' => PancakeOrder::SEGMENTATION]);
            DeliveredOrder::create(['order_id' => $orders[$key], 'source' => DeliveredOrder::SOURCE_SHECOM, 'customer_name' => $name, 'phone_number' => $phone, 'product_raw' => 'Sinuxyl', 'qty' => $qty, 'delivered_date' => $delivered]);
        }

        return $orders;
    }

    public function test_a_board_customer_list_can_be_searched_and_narrowed_to_high_aov_or_vip(): void
    {
        $orders = $this->valuedCustomers('2026-02-03');
        // 2 units run out a month later, so the range covers both months.
        $board = app(PresentationBoard::class);
        $board->refresh();
        $query = ['metric' => 'crd_leads', 'from' => '2026-03', 'to' => '2026-08'];
        $list = fn (array $extra = []) => $this->actingAs($this->supervisor)->get(route('presentation-board.customers', [...$query, ...$extra]))->assertOk();

        $list()->assertSee('Ana Cruz')->assertSee('Vina Lim')->assertSee('Ben Reyes')->assertSee('HIGH AOV')->assertSee('VIP');
        $list(['show' => 'high_aov'])->assertSee('Ana Cruz')->assertDontSee('Ben Reyes')->assertSee('2 of the 3 the board counts');
        $list(['show' => 'vip'])->assertSee('Vina Lim')->assertDontSee('Ana Cruz')->assertDontSee('Ben Reyes');

        $list(['search' => 'ana cr'])->assertSee('Ana Cruz')->assertDontSee('Ben Reyes')->assertDontSee('Vina Lim');
        $list(['search' => '0917 333 3333'])->assertSee('Ben Reyes')->assertDontSee('Ana Cruz');
        $list(['search' => $orders['vip']])->assertSee('Vina Lim')->assertDontSee('Ana Cruz');
        $list(['search' => 'sinuxyl'])->assertSee('Ana Cruz')->assertSee('Ben Reyes');
        $list(['search' => 'nobody here'])->assertSee('No customers match.');
        // Together they narrow further.
        $list(['search' => 'ben', 'show' => 'high_aov'])->assertSee('No customers match.');

        $this->get(route('presentation-board.customers', [...$query, 'show' => 'everyone']))->assertSessionHasErrors('show');
    }

    public function test_the_churn_list_is_searched_and_filtered_but_its_tiles_keep_the_totals(): void
    {
        $this->valuedCustomers('2026-09-01');
        $churn = fn (array $extra = []) => $this->actingAs($this->supervisor)->get(route('customers.churn', ['from' => '2026-10-01', 'to' => '2026-11-06', ...$extra]))->assertOk();

        $churn()->assertSee('Ana Cruz')->assertSee('Ben Reyes')->assertSee('HIGH AOV');
        $due = $churn()->viewData('counts')['due'];

        $churn(['show' => 'high_aov'])->assertSee('Ana Cruz')->assertDontSee('Ben Reyes')->assertViewHas('counts', fn (array $counts) => $counts['due'] === $due);
        $churn(['search' => 'ben'])->assertSee('Ben Reyes')->assertDontSee('Ana Cruz');
        // The tiles keep the search on when switching status.
        $churn(['search' => 'ben'])->assertSee('search=ben', false);
    }

    public function test_confirmed_orders_are_searched_and_filtered_and_the_totals_follow(): void
    {
        $orders = $this->valuedCustomers('2026-10-05');
        $list = fn (array $extra = []) => $this->actingAs($this->supervisor)->get(route('conversion.orders', ['from' => '2026-10-01', 'to' => '2026-10-31', ...$extra]))->assertOk();

        $list()->assertViewHas('count', 3)->assertSee('HIGH AOV');
        $list(['show' => 'high_aov'])->assertViewHas('count', 2)->assertSee('Ana Cruz')->assertDontSee('Ben Reyes');
        $list(['show' => 'vip'])->assertViewHas('count', 1)->assertViewHas('gross', 15000.0)->assertSee('Vina Lim')->assertDontSee('Ana Cruz');
        $list(['search' => 'ben'])->assertViewHas('count', 1)->assertSee('Ben Reyes')->assertDontSee('Ana Cruz');
        $list(['search' => '9171111111'])->assertSee('Ana Cruz')->assertDontSee('Ben Reyes');
        $list(['search' => $orders['plain']])->assertSee('Ben Reyes')->assertDontSee('Vina Lim');
    }

    public function test_the_customer_list_needs_the_permission_and_a_known_figure(): void
    {
        $query = ['metric' => 'fsd_leads', 'from' => '2026-03', 'to' => '2026-03'];

        $this->actingAs($this->cra)->get(route('presentation-board.customers', $query))->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('presentation-board.customers', [...$query, 'metric' => 'passwords']))->assertSessionHasErrors('metric');
    }

    public function test_every_rate_shows_what_it_is_out_of(): void
    {
        $this->delivery('1601', '2026-03-05', LogisticsOrder::TEAM_FSD);
        $this->delivery('1602', '2026-03-06', LogisticsOrder::TEAM_FSD);
        $this->craOrder('1601', '2026-04-10');
        app(PresentationBoard::class)->refresh();

        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-04', 'to' => '2026-04']))
            ->assertOk()
            ->assertSee('FSD retained 50.0% (1 of 2)')
            ->assertSee('of 2');
    }

    public function test_side_by_side_shows_what_each_rate_is_out_of(): void
    {
        $this->delivery('1611', '2026-03-05', LogisticsOrder::TEAM_FSD);
        $this->delivery('1612', '2026-03-06', LogisticsOrder::TEAM_FSD);
        $this->craOrder('1611', '2026-04-10');
        app(PresentationBoard::class)->refresh();

        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-03', 'to' => '2026-04']))
            ->assertOk()
            ->assertSeeInOrder(['Side by side', 'FSD retained %', '50.0%', '1 of 2 FSD leads', 'Orders', 'Reordered within range', '100.0% of 1 orders']);
    }

    public function test_the_page_filters_by_month_range_and_rejects_a_backwards_one(): void
    {
        $this->sale('2026-02-03', 1000);
        $this->sale('2026-08-03', 7000);
        app(PresentationBoard::class)->refresh();

        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-08', 'to' => '2026-08', 'period' => 'daily']))
            ->assertOk()->assertSee('₱7,000')->assertDontSee('₱8,000')->assertSee('Aug 31');

        $this->get(route('presentation-board.index', ['from' => '2026-08', 'to' => '2026-02']))->assertSessionHasErrors('to');
    }

    public function test_the_change_compares_the_last_month_picked_with_the_first_and_names_the_running_months_days(): void
    {
        $this->sale('2026-08-03', 1000);
        $this->sale('2026-09-03', 5000);
        $this->sale('2026-10-03', 2000);
        $this->sale('2026-11-03', 500);
        app(PresentationBoard::class)->refresh();

        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-08', 'to' => '2026-10']))
            ->assertOk()->assertSee('▲ +100.0% · Oct vs Aug')->assertSee('Oct vs Aug</th>', false)->assertDontSee('Oct vs Sep');

        $this->get(route('presentation-board.index', ['from' => '2026-10', 'to' => '2026-11']))
            ->assertOk()->assertSee('Nov 1–6 vs Oct')->assertSee('Nov 1–6 so far');
    }

    public function test_side_by_side_shows_every_month_picked_and_only_for_a_range(): void
    {
        $this->sale('2026-08-03', 1000);
        $this->sale('2026-09-03', 5000);
        $this->sale('2026-10-03', 2000);
        app(PresentationBoard::class)->refresh();

        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-08', 'to' => '2026-10']))
            ->assertOk()
            ->assertSee('Side by side, Aug 2026 – Oct 2026')
            // Each month's sales in its column, the best month starred, the change against the month before.
            ->assertSeeInOrder(['data-side-view="all"', 'Total sales', '₱1,000', '₱5,000', '▲ +400.0%', '★ Best', '₱2,000', '▼ −60.0%'], false);

        $this->get(route('presentation-board.index', ['from' => '2026-09', 'to' => '2026-09']))
            ->assertOk()->assertDontSee('Side by side, ')->assertDontSee('data-side-view', false);
    }

    public function test_top_products_and_cras_compare_each_month_with_the_month_before_the_range(): void
    {
        $this->sale('2026-09-03', 1000);
        $this->sale('2026-10-03', 3000);
        app(PresentationBoard::class)->refresh();
        Cache::forever(PresentationBoardCras::CACHE_KEY, [
            'months' => [
                '2026-09' => [$this->cra->id => ['gross' => 1000.0, 'orders' => 1, 'answered' => 10, 'answered_days' => 1, 'ni' => null]],
                '2026-10' => [$this->cra->id => ['gross' => 3000.0, 'orders' => 2, 'answered' => 10, 'answered_days' => 1, 'ni' => null]],
            ],
            'high_value' => [],
        ]);

        $this->actingAs($this->supervisor)->get(route('presentation-board.index', ['from' => '2026-10', 'to' => '2026-10']))
            ->assertOk()
            ->assertSeeInOrder(['Top products by month, side by side', 'Sep', 'month before', 'Oct', 'Overall', 'Sinuxyl', '₱1,000', '₱3,000', '▲ +200.0%'])
            ->assertSeeInOrder(['CRAs by month, side by side', 'Sep', 'month before', 'Oct', 'Overall', 'Regina', '₱1,000', '₱3,000', '▲ +200.0%']);
    }

    public function test_wins_name_the_best_sales_month_and_only_changes_that_went_up(): void
    {
        $board = app(PresentationBoard::class);
        $snapshot = $this->snapshot();
        $snapshot['days']['2026-08-10'] = [...$snapshot['days']['2026-08-10'], 'gross' => 1000, 'repeat' => 1, 'crd_leads' => 4];
        $snapshot['days']['2026-09-10'] = [...$snapshot['days']['2026-09-10'], 'gross' => 3000, 'repeat' => 1, 'crd_leads' => 2];
        $range = $board->range($snapshot, '2026-08', '2026-09', 'monthly');

        $wins = collect($board->wins($range['months'], $range['totals'], CarbonImmutable::parse('2026-11-06')))->keyBy('kind');

        $this->assertSame('₱3,000', $wins['sales']['value']);
        $this->assertStringStartsWith('Sep was the best month for sales, and sales are up 200% since Aug', $wins['sales']['line']);
        $this->assertSame('▲ +200.0% since Aug', $wins['sales']['change']);
        $this->assertSame('2 customers', $wins['crd']['value']);
        $this->assertSame('▲ +25.0 pts since Aug', $wins['crd']['change']);
        $this->assertArrayNotHasKey('fsd', $wins->all());

        $range = $board->range($snapshot, '2026-09', '2026-09', 'monthly');
        $this->assertNull(collect($board->wins($range['months'], $range['totals'], CarbonImmutable::parse('2026-11-06')))->firstWhere('kind', 'sales')['change']);
    }

    public function test_the_backfill_fills_only_empty_pages_and_picks_up_where_it_stopped(): void
    {
        Sleep::fake();
        $empty = $this->delivery('1201', '2025-06-10', LogisticsOrder::TEAM_FSD, page: null);
        $kept = $this->delivery('1202', '2025-06-10', LogisticsOrder::TEAM_FSD, page: '999');
        PancakeOrder::where('pancake_order_id', $empty)->update(['updated_at' => '2026-01-01 00:00:00']);

        Http::fake(function ($request) {
            if (str_contains($request->url(), 'startDateTime='.CarbonImmutable::parse('2025-08-01', 'Asia/Manila')->getTimestamp())) {
                return Http::response(['success' => false, 'message' => 'Too many requests'], 403);
            }

            return Http::response(['success' => true, 'total_pages' => 1, 'data' => [['display_id' => 'L1'], ['display_id' => 'L2']]]);
        });
        config(['services.pancake.shop_id' => '1', 'services.pancake.key' => 'key', 'services.pancake.access_token' => null]);

        $this->artisan('pancake:backfill-pages', ['--minutes' => 5])->assertFailed();

        $this->assertSame(self::PAGE, PancakeOrder::where('pancake_order_id', $empty)->value('page_id'));
        $this->assertSame('999', PancakeOrder::where('pancake_order_id', $kept)->value('page_id'));
        $this->assertSame('2026-01-01 00:00:00', (string) PancakeOrder::where('pancake_order_id', $empty)->value('updated_at'));
        $this->assertSame(['done' => 2, 'total' => 17, 'complete' => false], app(PancakePageBackfill::class)->progress());
    }

    public function test_the_backfill_skips_a_pages_months_before_it_counts(): void
    {
        PancakePage::create(['name' => 'New Page', 'page_id' => '222', 'access_token' => 'token', 'is_active' => true, 'counts_from' => '2026-10-15']);

        $this->assertSame(18, app(PancakePageBackfill::class)->progress()['total']);
    }

    public function test_the_overall_churn_rate_adds_up_complete_months_and_leaves_out_partial_ones(): void
    {
        $snapshot = $this->snapshot();
        $set = function (string $day, int $due, int $lost) use (&$snapshot) {
            $snapshot['days'][$day] = [...$snapshot['days'][$day], 'all_due' => $due, 'all_lost' => $lost];
        };
        $set('2026-05-10', 1000, 1000);
        $set('2026-08-10', 100, 10);
        $set('2026-09-10', 900, 450);
        $set('2026-11-02', 10, 10);

        $totals = app(PresentationBoard::class)->range($snapshot, '2026-01', '2026-11', 'monthly')['totals'];

        // (10 + 450 + 10) ÷ (100 + 900 + 10), not the average of 10%, 50% and 100%, and without May.
        $this->assertEqualsWithDelta(470 / 1010, $totals['churn_rate'], 0.00001);
        $this->assertSame('Jul–Nov', $totals['churn_label']);
        $this->assertTrue($totals['churn_partial']);
    }

    public function test_churn_has_a_rate_for_fsd_crd_and_overall(): void
    {
        $snapshot = $this->snapshot();
        $snapshot['days']['2026-08-10'] = [...$snapshot['days']['2026-08-10'],
            'fsd_due' => 100, 'fsd_lost' => 10, 'fsd_reactivation' => 80, 'crd_due' => 50, 'crd_lost' => 20, 'crd_reactivation' => 25,
            'all_due' => 140, 'all_lost' => 28, 'all_reactivation' => 100];

        $lists = app(PresentationBoard::class)->range($snapshot, '2026-08', '2026-08', 'monthly')['totals']['churn_lists'];

        $this->assertSame(['name' => 'FSD leads', 'due' => 100, 'lost' => 10, 'reactivation' => 80, 'back' => 10, 'rate' => 0.1], $lists['fsd']);
        $this->assertSame(['name' => 'CRD leads', 'due' => 50, 'lost' => 20, 'reactivation' => 25, 'back' => 5, 'rate' => 0.4], $lists['crd']);
        $this->assertSame(['name' => 'Overall', 'due' => 140, 'lost' => 28, 'reactivation' => 100, 'back' => 12, 'rate' => 0.2], $lists['all']);
    }

    public function test_insights_are_short_and_only_warn_when_it_applies(): void
    {
        $board = app(PresentationBoard::class);
        $snapshot = $this->snapshot();
        $snapshot['days']['2026-08-10'] = [...$snapshot['days']['2026-08-10'], 'gross' => 1000, 'shecom_gross' => 1000, 'orders' => 2, 'all_due' => 100, 'all_lost' => 5, 'all_reactivation' => 88, 'fsd_leads' => 40];
        $august = $board->range($snapshot, '2026-08', '2026-08', 'monthly');
        $lines = $board->insights($august['months'], $august['totals'], $august['products']);

        $this->assertStringNotContainsString('waiting', implode(' ', $lines));
        $this->assertStringNotContainsString("Pancake's", implode(' ', $lines));
        foreach ($lines as $line) {
            $this->assertLessThanOrEqual(90, mb_strlen($line));
        }

        $snapshot['days']['2026-08-11'] = [...$snapshot['days']['2026-08-11'], 'gross' => 1000, 'fsd_waiting' => 7];
        $mixed = $board->range($snapshot, '2026-08', '2026-08', 'monthly');
        $lines = implode(' ', $board->insights($mixed['months'], $mixed['totals'], $mixed['products']));

        $this->assertStringContainsString("the rest at Pancake's", $lines);
        $this->assertStringContainsString('7 leads still waiting', $lines);
    }
}
