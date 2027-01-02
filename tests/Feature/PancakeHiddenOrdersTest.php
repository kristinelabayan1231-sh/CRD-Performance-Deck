<?php

namespace Tests\Feature;

use App\Models\PancakeOrder;
use App\Services\CraPerformance;
use App\Services\PancakeSync;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pancake's order list and search sometimes leave new orders out (2 Jan 2027) while they still open by number: the sync
 * finds them as missing order numbers, and the removed-orders check never takes them for gone.
 */
class PancakeHiddenOrdersTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array<string, mixed>> Orders Pancake opens by number, keyed by number. */
    private array $byNumber = [];

    /** @var list<array<string, mixed>> Orders Pancake's list and search return. */
    private array $listed = [];

    /** @var list<string> Numbers opened by number, in order. */
    private array $opened = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.pancake.key' => 'pos-key',
            'services.pancake.shop_id' => '1',
            'services.shecom.product_cost_key' => 'orders-key',
        ]);
        $this->withoutDefer();
        $this->travelTo(CarbonImmutable::parse('2027-01-02 08:30', 'Asia/Manila'));

        Http::fake(function (Request $request) {
            if (preg_match('#/orders/(\d+)\?#', $request->url(), $match)) {
                $this->opened[] = $match[1];

                return isset($this->byNumber[$match[1]])
                    ? Http::response(['success' => true, 'data' => $this->byNumber[$match[1]]])
                    : Http::response(['success' => false, 'message' => 'You do not have permission to view this order']);
            }

            return match (true) {
                str_contains($request->url(), 'external/v1/orders') => Http::response(['rows' => []]),
                str_contains($request->url(), 'search=') => Http::response(['success' => true, 'total_pages' => 1, 'data' => array_values(array_filter(
                    $this->listed, fn (array $order) => str_contains($request->url(), 'search='.$order['id'].'&')
                ))]),
                str_contains($request->url(), 'pos.pages.fm') => Http::response(['success' => true, 'total_pages' => 1, 'data' => $this->listed]),
                default => Http::response(['success' => true, 'count' => 0, 'stock_outs' => [], 'data' => []]),
            };
        });
    }

    /**
     * A POS order as Pancake sends it with the API key (id is the order number).
     *
     * @param  list<int>  $tags
     * @return array<string, mixed>
     */
    private function order(int $number, string $seller, string $insertedAt = '2027-01-02T00:10:00', array $tags = [398], int $status = 0): array
    {
        return ['id' => $number, 'inserted_at' => $insertedAt, 'status' => $status, 'status_name' => 'new', 'total_price' => 1000, 'tags' => $tags,
            'bill_phone_number' => '0917000'.substr((string) $number, -4), 'assigning_seller' => ['id' => 'u-'.$seller, 'name' => $seller],
            'items' => [['quantity' => 1, 'variation_info' => ['name' => 'AUDICURE', 'retail_price' => 1000]]]];
    }

    /**
     * Save $orders as the list sync does.
     *
     * @param  list<array<string, mixed>>  $orders
     */
    private function listAndSync(array $orders): void
    {
        $this->listed = $orders;
        app(PancakeSync::class)->syncOrders(CarbonImmutable::parse('2027-01-02'));
    }

    public function test_an_order_missing_from_the_list_is_saved_by_its_number_for_its_seller(): void
    {
        $this->listAndSync([$this->order(1414010, 'Kim Gan'), $this->order(1414012, 'Ronato Russell')]);
        $this->byNumber['1414011'] = $this->order(1414011, 'CRD REJ');

        $saved = app(PancakeSync::class)->fillOrderGaps();

        $this->assertSame(1, $saved);
        $this->assertDatabaseHas('pancake_orders', ['pancake_order_id' => '1414011', 'seller_name' => 'CRD REJ', 'conversion_type' => 'segmentation', 'total_price' => 1000]);
    }

    public function test_a_number_pancake_has_no_order_for_is_given_up_after_three_tries(): void
    {
        $this->listAndSync([$this->order(1414010, 'Kim Gan'), $this->order(1414012, 'Ronato Russell')]);

        foreach (range(1, 4) as $run) {
            app(PancakeSync::class)->fillOrderGaps();
        }

        $this->assertSame(['1414011', '1414011', '1414011'], $this->opened);
        $this->assertSame(2, PancakeOrder::count());
    }

    public function test_orders_made_before_the_last_six_hours_are_not_checked(): void
    {
        $this->listAndSync([$this->order(1413000, 'Kim Gan', '2027-01-01T16:00:00'), $this->order(1414010, 'Kim Gan'), $this->order(1414012, 'Kim Gan')]);

        app(PancakeSync::class)->fillOrderGaps();

        $this->assertSame(['1414011'], $this->opened);
    }

    public function test_a_hidden_order_picks_up_its_later_tag_and_status(): void
    {
        $this->listAndSync([$this->order(1414010, 'Kim Gan'), $this->order(1414012, 'Kim Gan')]);
        $this->byNumber['1414011'] = $this->order(1414011, 'CRD JULY ANN', tags: []);
        app(PancakeSync::class)->fillOrderGaps();
        $this->assertNull(PancakeOrder::firstWhere('pancake_order_id', '1414011')->conversion_type);

        $this->byNumber['1414011'] = $this->order(1414011, 'CRD JULY ANN', status: 1);
        $this->artisan('pancake:sync --tags')->assertSuccessful();

        $order = PancakeOrder::firstWhere('pancake_order_id', '1414011');
        $this->assertSame(['segmentation', 1], [$order->conversion_type, $order->status]);
    }

    public function test_an_order_the_search_misses_but_opens_by_number_is_not_marked_deleted(): void
    {
        $this->listAndSync([$this->order(1414010, 'CRD REJ'), $this->order(1414011, 'CRD REJ')]);
        $this->listed = [$this->order(1414010, 'CRD REJ')];
        $this->byNumber['1414011'] = $this->order(1414011, 'CRD REJ');

        $gone = app(PancakeSync::class)->markGoneOrders(CarbonImmutable::parse('2027-01-02'), CarbonImmutable::parse('2027-01-02'));

        $this->assertSame([], $gone);
        $this->assertSame(0, PancakeOrder::firstWhere('pancake_order_id', '1414011')->status);
    }

    public function test_an_order_neither_search_nor_number_finds_is_still_marked_deleted(): void
    {
        $this->listAndSync([$this->order(1414010, 'CRD REJ'), $this->order(1414011, 'CRD REJ')]);
        $this->listed = [$this->order(1414010, 'CRD REJ')];

        $gone = app(PancakeSync::class)->markGoneOrders(CarbonImmutable::parse('2027-01-02'), CarbonImmutable::parse('2027-01-02'));

        $this->assertSame(['1414011'], $gone);
        $this->assertSame(CraPerformance::DELETED, PancakeOrder::firstWhere('pancake_order_id', '1414011')->status);
    }
}
