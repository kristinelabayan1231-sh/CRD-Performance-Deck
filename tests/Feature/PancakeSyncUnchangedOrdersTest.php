<?php

namespace Tests\Feature;

use App\Models\PancakeOrder;
use App\Services\PancakeClient;
use App\Services\PancakeSync;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The every-minute order sync sees most of the day's orders again: it saves only new orders and ones that changed.
 */
class PancakeSyncUnchangedOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutDefer();
        Http::fake(fn () => Http::response(['success' => true, 'count' => 0, 'stock_outs' => [], 'data' => [], 'users_engagements' => []]));
    }

    /**
     * @return array<string, mixed>
     */
    private function pancakeOrder(string $id, int $status, float $total): array
    {
        return ['display_id' => $id, 'inserted_at' => '2026-12-09T02:00:00', 'status' => $status, 'total_price' => $total, 'tags' => [398],
            'bill_phone_number' => '09170000001', 'assigning_seller' => ['id' => 'u1', 'name' => 'CRD Lhei'], 'items' => [['name' => 'GINSENG SERUM', 'quantity' => 1]]];
    }

    public function test_a_second_sync_rewrites_only_the_order_that_changed(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-09 12:00', 'Asia/Manila'));
        $client = $this->mock(PancakeClient::class);
        $client->shouldReceive('orders')->once()->andReturn([$this->pancakeOrder('8001', 1, 899), $this->pancakeOrder('8002', 1, 999)]);
        app(PancakeSync::class)->syncOrders(CarbonImmutable::parse('2026-12-09'));

        $this->travelTo(CarbonImmutable::parse('2026-12-09 12:05', 'Asia/Manila'));
        $client->shouldReceive('orders')->once()->andReturn([$this->pancakeOrder('8001', 1, 899), $this->pancakeOrder('8002', 2, 999)]);
        app(PancakeSync::class)->syncOrders(CarbonImmutable::parse('2026-12-09'));

        $unchanged = PancakeOrder::firstWhere('pancake_order_id', '8001');
        $changed = PancakeOrder::firstWhere('pancake_order_id', '8002');
        $this->assertSame(['2026-12-09 04:00:00', 1], [$unchanged->updated_at->toDateTimeString(), $unchanged->status]);
        $this->assertSame(['2026-12-09 04:05:00', 2], [$changed->updated_at->toDateTimeString(), $changed->status]);
    }
}
