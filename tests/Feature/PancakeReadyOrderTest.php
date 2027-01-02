<?php

namespace Tests\Feature;

use App\Models\OrderDraft;
use App\Models\PancakeInboxChat;
use App\Models\PancakeOrder;
use App\Models\PancakePage;
use App\Models\PancakeReadyOrder;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pancake Chats → Ready to Order: a chat marked ready in the Inbox waits there; Create order makes the order in Pancake
 * as an order of that chat under the CRA picked, with the CRD tag and without her exclusive-list tag.
 */
class PancakeReadyOrderTest extends TestCase
{
    use RefreshDatabase;

    private const SELLER = 'seller-regina';

    private User $supervisor;

    private User $regina;

    private PancakeInboxChat $chat;

    /** @var list<array<string, mixed>> orders POSTed to Pancake */
    private array $created = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-02 10:00', 'Asia/Manila'));
        config(['services.pancake.chat_url' => 'https://pages.test/api', 'services.pancake.key' => 'pos-key', 'services.pancake.access_token' => null, 'services.pancake.shop_id' => '1']);
        $this->supervisor = User::create(['email' => 'joanne@example.com', 'display_name' => 'Joanne', 'role_id' => Role::firstWhere('slug', Role::CRA_SUPERVISOR)->id, 'is_active' => true]);
        $this->regina = User::create(['email' => 'regina@example.com', 'display_name' => 'Regina', 'pancake_name' => 'CRD REJ', 'exclusive_tag_id' => 768,
            'exclusive_tag_name' => 'CRD - Regina (EXCLUSIVE LEADS)', 'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true]);
        PancakeOrder::create(['pancake_order_id' => 'P-1', 'ordered_on' => '2026-11-01', 'ordered_at' => '2026-11-01 02:00:00', 'seller_pancake_id' => self::SELLER,
            'seller_name' => 'CRD REJ', 'phone_key' => '9170000102', 'status' => PancakeOrder::DELIVERED, 'total_price' => 500]);
        PancakePage::create(['name' => 'Pterygium Care', 'page_id' => 'page-9', 'access_token' => 'token-9', 'is_active' => true]);
        $this->chat = PancakeInboxChat::factory()->create(['page_id' => 'page-9', 'conversation_id' => 'page-9_conv-1', 'customer_name' => 'Benjamin Tolentino', 'phone_key' => '9170000102']);
        $this->fakePancake();
    }

    private function fakePancake(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'pages.test/api/pages/page-9/conversations/page-9_conv-1/messages')) {
                return Http::response(['success' => true, 'messages' => [
                    ['id' => 'm1', 'original_message' => 'Benjamin Tolentino, Blk 4 Lot 12 Sampaguita St., 09170000102', 'inserted_at' => '2027-01-02T01:50:00', 'from' => ['id' => 'psid-1'], 'attachments' => []],
                ]]);
            }
            if ($request->method() === 'POST') {
                $this->created[] = $request->data();

                return Http::response(['success' => true, 'data' => ['id' => 'new-1']]);
            }
            if (str_contains($request->url(), '/orders/new-1')) {
                $order = end($this->created);

                return Http::response(['success' => true, 'data' => ['id' => 'new-1', 'system_id' => 50001, 'assigning_seller' => ['id' => self::SELLER],
                    'conversation_id' => $order['conversation_id'] ?? null, 'tags' => array_map(fn (int $id) => ['id' => $id], $order['tags'] ?? []), 'total_price' => 1790]]);
            }
            if (str_contains($request->url(), 'search=')) {
                return Http::response(['success' => true, 'data' => [[
                    'id' => 'old-1', 'inserted_at' => '2026-06-21T02:00:00', 'status' => 3, 'total_price' => 1790, 'page' => ['name' => 'Pterygium Care'],
                    'partner' => ['partner_name' => 'J&T Phi', 'extend_code' => 'JT0028153735496'],
                    'customer' => ['id' => 'shop-cust-5', 'customer_id' => 'cust-77'], 'bill_full_name' => 'Benjamin T.', 'bill_phone_number' => '09170000102',
                    'page_id' => 'page-9', 'warehouse_id' => 'wh-1', 'shipping_fee' => 50, 'conversation_id' => 'page-9_conv-1',
                    'shipping_address' => ['full_address' => 'Blk 4 Lot 12 Sampaguita St., Fe, Jamindan, Capiz', 'address' => 'Blk 4 Lot 12 Sampaguita St.', 'province_id' => '63_196'],
                    'items' => [['product_id' => 'prod-1', 'variation_id' => 'var-1', 'quantity' => 2, 'variation_info' => ['name' => 'Pterygium', 'display_id' => '2 Pterygium Drops', 'retail_price' => 895]]],
                ]]]);
            }

            return Http::response(['data' => [], 'total_pages' => 1]);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function form(array $changes = []): array
    {
        return array_replace([
            'bill_full_name' => 'Benjamin Tolentino', 'bill_phone_number' => '09170000102', 'address' => 'Blk 4 Lot 12 Sampaguita St.',
            'original_address' => 'Blk 4 Lot 12 Sampaguita St.', 'province_id' => '63_196', 'page_id' => 'some-other-page', 'warehouse_id' => 'wh-1',
            'shipping_fee' => 50, 'crd_tag' => 'broadcast', 'cra_id' => $this->regina->id,
            'items' => [['variation_id' => 'var-1', 'product_id' => 'prod-1', 'name' => '2 Pterygium Drops', 'quantity' => 2, 'price' => 895]],
        ], $changes);
    }

    public function test_marking_a_chat_puts_it_once_on_ready_to_order_and_in_the_inbox_tab(): void
    {
        $this->actingAs($this->supervisor)->post(route('pancake-chats.ready.mark', $this->chat))->assertRedirect();
        $this->actingAs($this->supervisor)->post(route('pancake-chats.ready.mark', $this->chat))->assertRedirect();

        $ready = PancakeReadyOrder::sole();
        $this->assertSame([PancakeReadyOrder::OPEN, $this->supervisor->id, '9170000102'], [$ready->status, $ready->marked_by, $ready->phone_key]);
        $this->actingAs($this->supervisor)->get(route('pancake-chats.rows', ['tab' => 'ready']))->assertSee('Benjamin Tolentino');
        $this->actingAs($this->supervisor)->get(route('pancake-chats.chat', $this->chat))->assertSee('On Ready to Order')->assertDontSee('Mark ready to order');
    }

    public function test_ready_to_order_shows_the_chat_beside_the_last_waybill_and_the_form_filled_in(): void
    {
        $ready = PancakeReadyOrder::factory()->create(['pancake_inbox_chat_id' => $this->chat->id]);

        $this->actingAs($this->supervisor)->get(route('pancake-chats.ready.index'))
            ->assertOk()
            ->assertSee('Check before creating')
            ->assertSee('Benjamin Tolentino, Blk 4 Lot 12 Sampaguita St.,')
            ->assertSee('JT0028153735496')
            ->assertSee('Blk 4 Lot 12 Sampaguita St., Fe, Jamindan, Capiz')
            ->assertSee(route('pancake-chats.ready.create', $ready))
            ->assertSee('Seller (CRA)');
    }

    public function test_create_makes_an_order_of_this_chat_under_the_cra_picked_without_her_exclusive_tag(): void
    {
        $ready = PancakeReadyOrder::factory()->create(['pancake_inbox_chat_id' => $this->chat->id]);

        $this->actingAs($this->supervisor)->post(route('pancake-chats.ready.create', $ready), $this->form())
            ->assertRedirect(route('pancake-chats.ready.index'))->assertSessionHas('status', fn (string $status) => str_contains($status, 'Order #50001 created'));

        $order = $this->created[0];
        $this->assertSame(['page-9_conv-1', 'page-9', 'shop-cust-5', self::SELLER], [$order['conversation_id'], $order['page_id'], $order['customer_id'], $order['assigning_seller_id']]);
        $this->assertSame([(int) config('segmentation.conversion_tags.broadcast')], $order['tags']);
        $ready->refresh();
        $this->assertSame([PancakeReadyOrder::ORDERED, '50001', $this->regina->id], [$ready->status, $ready->pancake_order_id, $ready->cra_id]);
        $this->assertSame($this->regina->id, OrderDraft::sole()->user_id);
    }

    public function test_create_needs_a_seller_and_the_crd_tag(): void
    {
        $ready = PancakeReadyOrder::factory()->create(['pancake_inbox_chat_id' => $this->chat->id]);

        $this->actingAs($this->supervisor)->post(route('pancake-chats.ready.create', $ready), $this->form(['cra_id' => null]))->assertSessionHasErrors('cra_id');
        $this->actingAs($this->supervisor)->post(route('pancake-chats.ready.create', $ready), $this->form(['crd_tag' => null]))->assertSessionHasErrors('order');
        $this->assertSame([], $this->created);
        $this->assertSame(PancakeReadyOrder::OPEN, $ready->fresh()->status);
    }

    public function test_not_interested_and_remove_take_the_customer_off(): void
    {
        $first = PancakeReadyOrder::factory()->create(['pancake_inbox_chat_id' => $this->chat->id]);
        $second = PancakeReadyOrder::factory()->create();

        $this->actingAs($this->supervisor)->post(route('pancake-chats.ready.not-interested', $first), ['reason' => 'price'])->assertRedirect();
        $this->actingAs($this->supervisor)->post(route('pancake-chats.ready.remove', $second))->assertRedirect();

        $this->assertSame([PancakeReadyOrder::NOT_INTERESTED, 'Mahal / walang budget'], [$first->fresh()->status, $first->fresh()->reason]);
        $this->assertSame(PancakeReadyOrder::REMOVED, $second->fresh()->status);
        $this->assertSame(0, PancakeReadyOrder::open()->count());
    }

    public function test_only_people_with_the_permission_work_ready_to_order(): void
    {
        $this->actingAs($this->regina)->get(route('pancake-chats.ready.index'))->assertForbidden();
        $this->actingAs($this->regina)->post(route('pancake-chats.ready.mark', $this->chat))->assertForbidden();
    }
}
