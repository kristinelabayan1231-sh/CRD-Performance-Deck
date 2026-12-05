<?php

namespace Tests\Feature;

use App\Models\CvrOrderEntry;
use App\Models\DeliveredOrder;
use App\Models\DutyLogin;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\PancakePage;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\BacklogFill;
use App\Services\CvrTracker;
use App\Services\LeadGenerator;
use App\Services\PancakeSync;
use App\Services\SegmentationProductivity;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class SegmentationProductivityTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private int $seq = 0;

    /** Staff rows the fake engagement API returns. */
    private array $engagements = [];

    /** Orders the fake POS API returns. */
    private array $orders = [];

    /** When set, the fake POS API refuses every request with this body. */
    private ?array $posRefusal = null;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.shecom.key' => 'test-key',
            'services.pancake.key' => 'pos-key',
            'services.pancake.shop_id' => '1',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-10-01 18:00', 'Asia/Manila'));
        $this->owner = User::create(['email' => 'kristinelabayan1231@gmail.com', 'role_id' => Role::superAdmin()->id, 'is_active' => true]);
        PancakePage::create(['name' => 'Trusted Eye Care', 'page_id' => '1001', 'access_token' => 'page-token']);

        Http::fake(function (Request $request) {
            return match (true) {
                str_contains($request->url(), 'pos.pages.fm') => $this->posRefusal
                    ? Http::response($this->posRefusal, 403)
                    : Http::response(['success' => true, 'total_pages' => 1, 'total_entries' => count($this->orders), 'data' => $this->orders]),
                str_contains($request->url(), 'customer_engagements') => Http::response(['success' => true, 'users_engagements' => $this->engagements]),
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

    private function lead(User $cra, string $phone, array $extra = []): Lead
    {
        $this->seq++;

        return Lead::create([
            'order_id' => "o{$this->seq}", 'customer_name' => "Customer {$this->seq}", 'phone_number' => $phone,
            'product_name' => 'Pterygium Drops', 'qty' => 1, 'delivered_date' => '2026-09-01', 'consumption_days' => 30,
            'est_out_of_stock_date' => '2026-10-01', 'lead_type' => Lead::TYPE_CRD, 'assigned_to' => $cra->id, 'assigned_at' => now(),
            ...$extra,
        ]);
    }

    private function order(string $phone, string $seller, int $status = 3, float $total = 800, array $tags = []): array
    {
        $this->seq++;

        // 2026-10-01 10:00 UTC = 6 PM in Manila.
        return [
            'id' => 360301022569000 + $this->seq, 'display_id' => $this->seq === 1 ? 1374947 : 9000 + $this->seq, 'inserted_at' => '2026-10-01T10:00:00.000000', 'status' => $status, 'status_name' => 'delivered',
            'bill_phone_number' => $phone, 'bill_full_name' => 'Buyer', 'total_price' => $total, 'account_name' => 'Trusted Eye Care', 'tags' => $tags,
            'assigning_seller' => ['id' => 'seller-'.md5($seller), 'name' => $seller],
        ];
    }

    public function test_numbers_follow_the_report_rules(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $other = $this->cra('Regina', 'CRD Rej Vergara');

        $this->lead($lhea, '09170000001', ['repeat_purchase' => 'yes', 'contact_date' => '2026-10-01']);
        $this->lead($lhea, '09170000002', ['contact_date' => '2026-10-01']);
        $this->lead($lhea, '09170000003');
        $this->lead($other, '09170000004');
        $this->lead($lhea, '09170000005', ['contact_date' => '2026-09-30']);

        // Pancake sends names with stray spaces and its own casing.
        $this->engagements = [
            ['user_id' => 'u-lhea', 'name' => 'CRD  LHEI', 'total_engagement' => 5],
            ['user_id' => 'u-x', 'name' => 'Someone Else', 'total_engagement' => 40],
        ];
        $this->orders = [
            // Confirmed = Lhea's own orders tagged CRD - SEGMENTATION or CRD - BROADCAST.
            // Assigned lead conversion (as on the CVR Tracker): broadcast orders from her own lead and from another CRA's lead,
            // and every CRD - SEGMENTATION order, even from a customer on no list.
            $this->order('09170000002', 'CRD Lhei', tags: [397]),
            $this->order('09170000004', 'CRD Lhei', tags: [397]),
            $this->order('639998887777', 'CRD Lhei', tags: [398]),
            $this->order('09998887777', 'CRD  LHEI', tags: [398]),
            // Pancake conversion: a broadcast order from a customer on no list.
            $this->order('09998887777', 'CRD Lhei', tags: [397]),
            // Not Lhea's: another seller's sale to her Repeat Purchase = Yes lead. Untagged doesn't count; canceled is gross sales only.
            $this->order('+63 917 000 0001', 'Someone Else', tags: [398]),
            $this->order('09170000003', 'CRD Lhei'),
            $this->order('09111111111', 'CRD Lhei', status: 6, tags: [398]),
        ];

        app(PancakeSync::class)->sync(Lead::today());

        $day = app(SegmentationProductivity::class)->days(collect([$lhea]), Lead::today(), Lead::today())[$lhea->id]['2026-10-01'];

        $this->assertSame(4, $day['assigned']);
        $this->assertSame(2, $day['calls']);
        $this->assertSame(5, $day['chat']);
        $this->assertSame(7, $day['answered']);
        $this->assertSame(4, $day['alc']);
        $this->assertSame(1, $day['pc']);
        $this->assertSame(5, $day['confirmed']);
        $this->assertEqualsWithDelta(5 / 7, $day['conversion_rate'], 1e-9);
        $this->assertEqualsWithDelta(7 / 4, $day['pickup_rate'], 1e-9);
        // Sales: Lhea's six tagged orders, 800 each, the canceled one included (every status); untagged adds nothing.
        // AOV = gross ÷ the five confirmed orders.
        $this->assertEqualsWithDelta(4800.0, $day['gross'], 0.001);
        $this->assertEqualsWithDelta(960.0, $day['aov'], 0.001);
    }

    public function test_conversions_match_the_cvr_trackers_orders_and_assigned_column(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $regina = $this->cra('Regina', 'CRD Rej Vergara');

        $this->orders = [
            // Made under another account, counted for Lhea on the CVR Tracker: a broadcast order from no list.
            $this->order('09998887771', 'AJ Dela Cruz', tags: [397]),
            // Lhea's own, but counted for Regina there.
            $this->order('09998887772', 'CRD Lhei', tags: [397]),
            // Lhea's own broadcast order the CRA's sheet marked Assigned.
            $this->order('09998887773', 'CRD Lhei', tags: [397]),
        ];
        app(PancakeSync::class)->sync(Lead::today());
        [$claimed, $given, $marked] = collect($this->orders)->pluck('display_id')->map(fn ($id) => (string) $id)->all();
        CvrOrderEntry::create(['pancake_order_id' => $claimed, 'user_id' => $lhea->id]);
        CvrOrderEntry::create(['pancake_order_id' => $given, 'user_id' => $regina->id]);
        CvrOrderEntry::create(['pancake_order_id' => $marked, 'lead_source' => CvrOrderEntry::ASSIGNED]);

        $cras = collect([$lhea, $regina]);
        $days = app(SegmentationProductivity::class)->days($cras, Lead::today(), Lead::today());

        foreach ($cras as $cra) {
            $summary = app(CvrTracker::class)->day($cra, Lead::today())['summary'];
            $this->assertSame([$summary['assigned_leads'], $summary['pancake_leads']], [$days[$cra->id]['2026-10-01']['alc'], $days[$cra->id]['2026-10-01']['pc']]);
        }
        $this->assertSame([1, 1], [$days[$lhea->id]['2026-10-01']['alc'], $days[$lhea->id]['2026-10-01']['pc']]);
        $this->assertSame([0, 1], [$days[$regina->id]['2026-10-01']['alc'], $days[$regina->id]['2026-10-01']['pc']]);
    }

    public function test_rates_are_blank_without_assigned_or_answered(): void
    {
        $rose = $this->cra('Rose-An', 'CRD Rose-An Orbaneja');

        $day = app(SegmentationProductivity::class)->days(collect([$rose]), Lead::today(), Lead::today())[$rose->id]['2026-10-01'];

        $this->assertSame(0, $day['confirmed']);
        $this->assertNull($day['conversion_rate']);
        $this->assertNull($day['pickup_rate']);
    }

    public function test_week_totals_recalculate_rates_from_counts(): void
    {
        $week = SegmentationProductivity::sum([
            ['assigned' => 70, 'calls' => 10, 'chat' => 51, 'alc' => 2, 'pc' => 4, 'gross' => 10497.0],
            ['assigned' => 70, 'calls' => 20, 'chat' => 40, 'alc' => 10, 'pc' => 9, 'gross' => 21782.0],
        ]);

        $this->assertSame(140, $week['assigned']);
        $this->assertSame(121, $week['answered']);
        $this->assertSame(25, $week['confirmed']);
        $this->assertEqualsWithDelta(25 / 121, $week['conversion_rate'], 1e-9);
        $this->assertEqualsWithDelta(121 / 140, $week['pickup_rate'], 1e-9);
        $this->assertEqualsWithDelta(32279.0, $week['gross'], 0.001);
        $this->assertEqualsWithDelta(32279 / 25, $week['aov'], 1e-9);
    }

    public function test_supervisor_compares_every_cra_and_can_focus_one(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $regina = $this->cra('Regina', 'CRD Rej Vergara');
        $this->lead($lhea, '09170000001');

        $this->actingAs($this->owner)->get(route('productivity.index'))
            ->assertOk()
            ->assertSee('Segmentation Productivity Report')
            ->assertSee('Assigned base 70 per CRA per day')
            ->assertSee('Sales per CRA')
            ->assertSee('Lhea')
            ->assertSee('Regina')
            // By default today is shown and compared with today.
            ->assertViewHas('period', fn ($period) => $period['key'] === now()->toDateString())
            ->assertViewHas('compare', fn ($compare) => $compare['key'] === now()->toDateString());

        $this->actingAs($this->owner)->get(route('productivity.index', ['cras' => [$regina->id], 'view' => 'week']))
            ->assertOk()
            ->assertSee('1st week · Oct 1–7')
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('cra.id')->all() === [$regina->id]);
    }

    public function test_sales_chart_names_the_top_seller_by_day_week_and_month(): void
    {
        $this->cra('Lhea', 'CRD Lhei');
        $this->cra('Regina', 'CRD Rej Vergara');
        $this->orders = [
            $this->order('09990000001', 'CRD Lhei', total: 1500, tags: [397]),
            $this->order('09990000002', 'CRD Rej Vergara', total: 900, tags: [398]),
            $this->order('09990000003', 'CRD Rej Vergara', total: 900, tags: [397]),
        ];
        app(PancakeSync::class)->sync(Lead::today());

        foreach (['day', 'week', 'month'] as $by) {
            $this->actingAs($this->owner)->get(route('productivity.index', ['sales' => $by]))
                ->assertOk()
                ->assertViewHas('sales', function ($sales) {
                    $selected = $sales->firstWhere('selected', true);

                    return $selected['top']['name'] === 'Regina' && $selected['top']['value'] === 1800.0 && $selected['total'] === 3300.0;
                });
        }
    }

    public function test_pancake_delivered_orders_are_saved_for_the_lead_fallback(): void
    {
        $delivered = fn (int $display, int $status, array $items) => [
            'id' => 5000 + $display, 'display_id' => $display, 'status' => $status, 'bill_phone_number' => '0917000'.$display,
            'bill_full_name' => "Buyer {$display}", 'partner' => ['extend_code' => "JT{$display}"], 'items' => $items,
        ];
        Product::create(['name' => 'Pterygium', 'consumption_days' => 15]);
        $this->orders = [
            // Two lines of the tracked product plus a freebie: 3 units of Pterygium.
            $delivered(101, 3, [['variation_info' => ['name' => 'Free Pouch'], 'quantity' => 1], ['variation_info' => ['name' => 'Pterygium Eye Drops'], 'quantity' => 2], ['variation_info' => ['name' => 'Pterygium'], 'quantity' => 1]]),
            // Returned after delivery: not saved.
            $delivered(102, 5, [['variation_info' => ['name' => 'Pterygium'], 'quantity' => 1]]),
            // Already saved from the retention API: left alone.
            $delivered(103, 3, [['variation_info' => ['name' => 'Pterygium'], 'quantity' => 9]]),
        ];
        DeliveredOrder::create(['order_id' => '103', 'customer_name' => 'From Shecom', 'phone_number' => '0917000103', 'product_raw' => 'Pterygium Drops',
            'qty' => 1, 'delivered_date' => '2026-09-30', 'consumption_days_per_unit' => 15, 'source' => DeliveredOrder::SOURCE_SHECOM]);

        $this->assertSame(1, app(PancakeSync::class)->syncDelivered(Lead::today()));

        $order = DeliveredOrder::firstWhere('order_id', '101');
        $this->assertSame(3, $order->qty);
        $this->assertSame('Pterygium Eye Drops', $order->product_raw);
        $this->assertSame('2026-10-01', $order->delivered_date->toDateString());
        $this->assertSame('JT101', $order->tracking_number);
        $this->assertNull(DeliveredOrder::firstWhere('order_id', '102'));
        $this->assertSame(1, DeliveredOrder::firstWhere('order_id', '103')->qty);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'updateStatus=3'));
    }

    public function test_supervisor_syncs_a_day_from_pancake(): void
    {
        $this->orders = [$this->order('09998887777', 'CRD Lhei')];
        $this->engagements = [['user_id' => 'u-lhea', 'name' => 'CRD Lhei', 'total_engagement' => 12]];

        $this->actingAs($this->owner)->post(route('productivity.sync'), ['date' => '2026-10-01'])
            ->assertRedirect()
            ->assertSessionHas('status');

        // The page only starts the sync in its own process; nothing is fetched inside the request.
        Process::assertRan(fn (PendingProcess $process) => str_contains($process->command, "'syncs:page' 'pancake' '--date=2026-10-01' '--force'"));
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'pages.fm'));

        $this->artisan('syncs:page', ['task' => 'pancake', '--date' => '2026-10-01', '--force' => true])->assertSuccessful();

        $this->assertDatabaseHas('pancake_orders', ['phone_key' => '9998887777', 'seller_name' => 'CRD LHEI', 'ordered_on' => '2026-10-01']);
        // Stored under the shop's order number, not Pancake's internal id.
        $this->assertDatabaseHas('pancake_orders', ['pancake_order_id' => '1374947']);
        $this->assertDatabaseHas('pancake_engagements', ['staff_name' => 'CRD LHEI', 'engagements' => 12]);
        $this->assertNotNull(PancakeSync::lastSync(Lead::today()));
    }

    public function test_opening_the_page_starts_one_background_sync_of_a_stale_day(): void
    {
        $this->actingAs($this->owner)->get(route('productivity.index'))->assertOk();
        $this->actingAs($this->owner)->get(route('productivity.index'))->assertOk();

        Process::assertRanTimes(fn (PendingProcess $process) => str_contains($process->command, "'syncs:page' 'pancake' '--date=2026-10-01'"), 1);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'pages.fm'));
    }

    public function test_scheduled_sync_skips_a_day_another_process_is_syncing(): void
    {
        $lock = Cache::lock('pancake-sync-2026-10-01', 60);
        $lock->get();

        $this->artisan('pancake:sync')
            ->expectsOutputToContain('already being synced by another process')
            ->assertSuccessful();

        $this->assertNull(PancakeSync::lastSync(Lead::today()));
        $lock->release();
    }

    public function test_engagements_backfill_saves_only_engagements_and_dry_run_saves_nothing(): void
    {
        $this->orders = [$this->order('09998887777', 'CRD Lhei')];
        $this->engagements = [['user_id' => 'u-lhea', 'name' => 'CRD Lhei', 'total_engagement' => 12]];

        $this->artisan('pancake:sync', ['--engagements' => true, '--dry-run' => true, '--from' => '2026-07-01', '--to' => '2026-07-02'])
            ->expectsOutputToContain('1 staff, 12 engagements (not saved)')
            ->assertSuccessful();
        $this->assertDatabaseCount('pancake_engagements', 0);

        $this->artisan('pancake:sync', ['--engagements' => true, '--from' => '2026-07-01', '--to' => '2026-07-02'])->assertSuccessful();

        $this->assertDatabaseHas('pancake_engagements', ['date' => '2026-07-01', 'staff_name' => 'CRD LHEI', 'engagements' => 12]);
        $this->assertDatabaseHas('pancake_engagements', ['date' => '2026-07-02', 'staff_name' => 'CRD LHEI', 'engagements' => 12]);
        $this->assertDatabaseMissing('pancake_orders', ['phone_key' => '9998887777']);
        Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'pos.pages.fm'));
    }

    public function test_engagements_backfill_leaves_out_skipped_staff(): void
    {
        $this->engagements = [
            ['user_id' => 'u-lhea', 'name' => 'CRD Lhei', 'total_engagement' => 12],
            ['user_id' => 'u-gatdula', 'name' => 'Lhea  Gatdula', 'total_engagement' => 8498],
        ];

        $this->artisan('pancake:sync', ['--engagements' => true, '--skip' => ['Lhea Gatdula'], '--date' => '2026-07-15'])->assertSuccessful();

        $this->assertDatabaseHas('pancake_engagements', ['date' => '2026-07-15', 'staff_name' => 'CRD LHEI', 'engagements' => 12]);
        $this->assertDatabaseMissing('pancake_engagements', ['staff_name' => 'LHEA GATDULA']);
    }

    public function test_an_order_transferred_to_a_cra_page_is_saved_on_that_page(): void
    {
        $offPage = ['page_id' => '2002', 'page' => ['id' => '2002', 'name' => 'Gabay ng Kapalaran']];
        $transferred = [...$this->order('09170000001', 'CRD REJ'), ...$offPage, 'account' => '1001', 'account_name' => 'Daily Lucky'];
        $notCraAccount = [...$this->order('09170000002', 'CRD REJ'), ...$offPage, 'account' => '3003', 'account_name' => 'Other Shop'];
        $this->orders = [$transferred, $notCraAccount];

        app(PancakeSync::class)->sync(Lead::today());

        $this->assertDatabaseHas('pancake_orders', ['pancake_order_id' => (string) $transferred['display_id'], 'page_id' => '1001', 'page_name' => 'Trusted Eye Care']);
        $this->assertDatabaseHas('pancake_orders', ['pancake_order_id' => (string) $notCraAccount['display_id'], 'page_id' => '2002', 'page_name' => 'Gabay ng Kapalaran']);

        // Transferred after it was saved: the changed-orders refresh moves it too.
        PancakeOrder::where('pancake_order_id', (string) $transferred['display_id'])->update(['page_id' => '2002', 'page_name' => 'Gabay ng Kapalaran']);

        app(PancakeSync::class)->refreshTags(Lead::today());

        $this->assertDatabaseHas('pancake_orders', ['pancake_order_id' => (string) $transferred['display_id'], 'page_id' => '1001', 'page_name' => 'Trusted Eye Care']);
        $this->assertDatabaseHas('pancake_orders', ['pancake_order_id' => (string) $notCraAccount['display_id'], 'page_id' => '2002']);
    }

    public function test_orders_use_the_api_key_before_an_access_token_and_ask_only_for_needed_fields(): void
    {
        config(['services.pancake.key' => 'shop-key', 'services.pancake.access_token' => 'user-token']);

        app(PancakeSync::class)->sync(Lead::today());

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'pos.pages.fm')
            && str_contains($request->url(), 'api_key=shop-key')
            && ! str_contains($request->url(), 'access_token=')
            && str_contains(urldecode($request->url()), 'fields[]=total_price'));
    }

    public function test_orders_fall_back_to_the_access_token_without_an_api_key(): void
    {
        config(['services.pancake.key' => null, 'services.pancake.access_token' => 'user-token']);

        app(PancakeSync::class)->sync(Lead::today());

        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'pos.pages.fm')
            && str_contains($request->url(), 'access_token=user-token')
            && ! str_contains($request->url(), 'api_key='));
    }

    public function test_connection_check_reports_a_refused_pancake_credential(): void
    {
        $this->artisan('connections:check')->assertSuccessful();

        $this->posRefusal = ['success' => false, 'message' => 'api_key is invalid', 'error_code' => 105];

        $this->artisan('connections:check')
            ->expectsOutputToContain('api_key is invalid')
            ->assertFailed();
    }

    public function test_backlog_progress_counts_leads_handed_out_catered_and_reordered(): void
    {
        $ana = $this->cra('Ana', null);
        $old = fn (?User $cra, string $name) => Lead::create([
            'order_id' => $name, 'customer_name' => $name, 'phone_number' => '0917'.crc32($name), 'product_name' => 'Pterygium', 'qty' => 1,
            'delivered_date' => '2026-08-01', 'consumption_days' => 15, 'est_out_of_stock_date' => '2026-09-20', 'lead_type' => 'fsd', 'assigned_to' => $cra?->id,
        ]);
        $own = $old($ana, 'Own A');
        $old($ana, 'Own B');
        $pool = $old(null, 'Pool C');
        $old($ana, 'Worked D')->update(['status' => 'active']);

        app(BacklogFill::class)->fill(Lead::today(), collect([$ana]));
        $own->update(['status' => 'pjr_drop_call', 'contact_date' => '2026-10-01']);
        $pool->update(['status' => 'active', 'repeat_purchase' => 'yes', 'repeat_purchase_on' => '2026-10-01']);

        $today = CarbonImmutable::parse('2026-10-01');
        $backlog = app(SegmentationProductivity::class)->backlog(collect([$ana]), $today, $today)[$ana->id];

        // 3 handed out (2 own, 1 pool; the worked one stays put), 2 catered, 1 reordered.
        $this->assertSame(['handed' => 3, 'catered' => 2, 'reordered' => 1], array_slice($backlog, 0, 3));
        $this->assertEqualsWithDelta(2 / 3, $backlog['progress'], 0.0001);
        $this->assertEqualsWithDelta(1 / 3, $backlog['rate'], 0.0001);

        $this->actingAs($ana)->get('/segmentation-productivity')->assertOk()
            ->assertSee('Backlog progress')->assertSeeInOrder(['Ana', '3', '2', '66.67%', '1', '33.33%']);
    }

    public function test_a_cra_not_on_duty_while_others_were_is_labeled_absent(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $regina = $this->cra('Regina', 'CRD Rej Vergara');
        DutyLogin::factory()->create(['user_id' => $lhea->id]);

        $this->actingAs($this->owner)->get(route('productivity.index'))
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('absent_days', 'cra.display_name')->all() === ['Lhea' => 0, 'Regina' => 1])
            ->assertSeeTextInOrder(['Regina', 'Absent / Leave', 'Confirmed orders']);
    }

    public function test_cra_sees_only_their_own_numbers(): void
    {
        $lhea = $this->cra('Lhea', 'CRD Lhei');
        $this->cra('Regina', 'CRD Rej Vergara');

        $this->actingAs($lhea)->get(route('productivity.index', ['cras' => [$lhea->id + 1]]))
            ->assertOk()
            ->assertViewHas('rows', fn ($rows) => $rows->pluck('cra.id')->all() === [$lhea->id]);

        $this->actingAs($lhea)->post(route('productivity.sync'), ['date' => '2026-10-01'])->assertForbidden();
    }

    public function test_users_without_the_permission_cannot_open_it(): void
    {
        $user = User::create(['email' => 'plain@example.com', 'role_id' => Role::defaultUser()->id, 'is_active' => true]);

        $this->actingAs($user)->get(route('productivity.index'))->assertForbidden();
    }

    public function test_manager_sets_a_cras_pancake_account(): void
    {
        $lhea = $this->cra('Lhea', null);

        $this->actingAs($this->owner)
            ->patchJson(route('user-access.pancake-account', $lhea), ['pancake_name' => '  CRD   Lhei '])
            ->assertOk();

        $this->assertSame('CRD Lhei', $lhea->fresh()->pancake_name);
    }
}
