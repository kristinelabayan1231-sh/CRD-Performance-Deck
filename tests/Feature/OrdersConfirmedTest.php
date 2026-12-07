<?php

namespace Tests\Feature;

use App\Models\OrderDraft;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\SmsReply;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Orders Confirmed: the orders customers made within 7 days after our texts, marked by how they came (AI-assisted,
 * Replied YES, Texted), canceled ones kept but out of the sales, for a CRA's own texts and a day range.
 */
class OrdersConfirmedTest extends TestCase
{
    use RefreshDatabase;

    private User $anna;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00', 'Asia/Manila'));
        $this->anna = $this->cra('Anna');
    }

    private function cra(string $name): User
    {
        return User::create(['email' => strtolower($name).'@example.com', 'display_name' => $name, 'pancake_name' => 'CRD '.strtoupper($name),
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true]);
    }

    private function texted(string $phone, string $name, string $sentAt, ?User $cra = null): RestockReminder
    {
        $this->seq++;

        return RestockReminder::create([
            'phone_key' => substr($phone, -10), 'phone_number' => $phone, 'customer_name' => $name, 'products' => 'CanPro Guyabano', 'customer_type' => 'repeat',
            'run_out_on' => '2026-12-10', 'remind_on' => CarbonImmutable::parse($sentAt)->toDateString(), 'kind' => RestockReminder::REMINDER, 'follow_up_number' => 0,
            'user_id' => ($cra ?? $this->anna)->id, 'status' => RestockReminder::SENT, 'message' => 'Hi!', 'sent_at' => CarbonImmutable::parse($sentAt, 'Asia/Manila'),
        ]);
    }

    private function ordered(string $phone, string $at, float $amount, ?int $status = null, ?string $id = null, ?string $seller = null): PancakeOrder
    {
        $this->seq++;
        $orderedAt = CarbonImmutable::parse($at, 'Asia/Manila');

        return PancakeOrder::create([
            'pancake_order_id' => $id ?? 'POS-'.$this->seq, 'ordered_on' => $orderedAt->toDateString(), 'ordered_at' => $orderedAt, 'phone_key' => substr($phone, -10),
            'seller_name' => $seller ?? $this->anna->pancake_name,
            'status' => $status, 'items_total' => $amount, 'total_price' => $amount, 'items' => [['quantity' => 2, 'variation_info' => ['name' => 'CanPro Guyabano']]],
        ]);
    }

    public function test_orders_after_our_texts_are_listed_by_how_they_came_and_canceled_ones_stay_out_of_the_sales(): void
    {
        $maria = $this->texted('09170000001', 'Maria Santos', '2026-12-03 09:00');
        SmsReply::create(['user_id' => $this->anna->id, 'restock_reminder_id' => $maria->id, 'phone_key' => '9170000001', 'phone_number' => '09170000001',
            'body' => 'yes po', 'kind' => SmsReply::YES, 'received_at' => CarbonImmutable::parse('2026-12-03 10:00', 'Asia/Manila')]);
        $this->ordered('09170000001', '2026-12-04 15:00', 998);

        $this->texted('09170000002', 'Rose Tan', '2026-12-02 13:00');
        $this->ordered('09170000002', '2026-12-04 09:15', 619);

        $this->texted('09170000003', 'Carla Uy', '2026-12-03 18:00');
        $this->ordered('09170000003', '2026-12-04 10:12', 500, PancakeOrder::CANCELED);

        $this->texted('09170000004', 'Liza Cruz', '2026-12-05 08:00');
        $this->ordered('09170000004', '2026-12-05 11:00', 899, id: 'POS-AI');
        OrderDraft::create(['phone_key' => '9170000004', 'user_id' => $this->anna->id, 'is_ai' => true, 'data' => [], 'pancake_order_id' => 'POS-AI', 'created_in_pancake_at' => now()]);

        $this->texted('09170000005', 'Ben Garcia', '2026-11-20 10:00');
        $this->ordered('09170000005', '2026-12-04 10:00', 700);
        $this->ordered('09170000006', '2026-12-04 10:00', 800);
        $this->texted('09170000007', 'Gone Order', '2026-12-03 10:00');
        $this->ordered('09170000007', '2026-12-04 10:00', 800, 7);

        $response = $this->actingAs($this->anna)->get(route('sms-reminders.orders-confirmed.index'))->assertOk();

        $response->assertSeeInOrder(['Sat, Dec 5', 'Liza Cruz', 'AI-assisted', 'Fri, Dec 4', 'Maria Santos', 'Replied YES'])
            ->assertSee('Rose Tan')->assertSee('Carla Uy')->assertDontSee('Ben Garcia')->assertDontSee('Gone Order');
        $response->assertViewHas('counts', fn (array $counts) => [$counts['all'], $counts['ai'], $counts['reply'], $counts['texted'], $counts['canceled']] === [4, 1, 1, 2, 1]);
        $response->assertViewHas('sales', 998.0 + 619 + 899);
        $response->assertViewHas('canceledAmount', 500.0);
    }

    public function test_a_cra_sees_only_orders_from_her_own_texts(): void
    {
        $mika = $this->cra('Mika');
        $this->texted('09170000001', 'Annas Customer', '2026-12-03 09:00');
        $this->ordered('09170000001', '2026-12-04 15:00', 998);
        $this->texted('09170000002', 'Mikas Customer', '2026-12-03 09:00', $mika);
        $this->ordered('09170000002', '2026-12-04 15:00', 998, seller: $mika->pancake_name);

        $this->actingAs($this->anna)->get(route('sms-reminders.orders-confirmed.index', ['cra' => $mika->id]))->assertOk()
            ->assertSee('Annas Customer')->assertDontSee('Mikas Customer');
    }

    public function test_the_days_shown_follow_the_range_and_the_sort(): void
    {
        $this->texted('09170000001', 'Early Order', '2026-12-01 09:00');
        $this->ordered('09170000001', '2026-12-01 15:00', 500);
        $this->texted('09170000002', 'Middle Order', '2026-12-02 09:00');
        $this->ordered('09170000002', '2026-12-02 15:00', 500);
        $this->texted('09170000003', 'Late Order', '2026-12-03 09:00');
        $this->ordered('09170000003', '2026-12-04 15:00', 500);

        $this->actingAs($this->anna)->get(route('sms-reminders.orders-confirmed.index', ['from' => '2026-12-02', 'to' => '2026-12-04', 'sort' => 'oldest']))->assertOk()
            ->assertDontSee('Early Order')->assertSeeInOrder(['Wed, Dec 2', 'Middle Order', 'Fri, Dec 4', 'Late Order']);
    }

    public function test_an_order_another_cra_or_a_buddy_account_made_after_her_text_is_not_hers(): void
    {
        $july = $this->cra('July');
        $this->texted('09170000001', 'Rubilyn Ranan', '2026-12-01 09:00');
        $this->ordered('09170000001', '2026-12-03 12:45', 749, seller: $july->pancake_name);
        $this->texted('09170000002', 'Ricky Saludario', '2026-12-01 09:00');
        $this->ordered('09170000002', '2026-12-04 19:11', 1040, seller: 'CLARICE DALONDONAN');
        $this->texted('09170000003', 'Own Sale', '2026-12-01 09:00');
        $this->ordered('09170000003', '2026-12-04 10:00', 500);

        $this->actingAs($this->anna)->get(route('sms-reminders.orders-confirmed.index'))->assertOk()
            ->assertSee('Own Sale')->assertDontSee('Rubilyn Ranan')->assertDontSee('Ricky Saludario');
    }
}
