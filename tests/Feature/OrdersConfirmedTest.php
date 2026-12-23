<?php

namespace Tests\Feature;

use App\Models\Lead;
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

    /**
     * They replied YES to the text, and the CRA marked them reordered on the website.
     */
    private function saidYesAndMarked(RestockReminder $text, string $repliedAt, bool $marked = true): void
    {
        SmsReply::create(['user_id' => $text->user_id, 'restock_reminder_id' => $text->id, 'phone_key' => $text->phone_key, 'phone_number' => $text->phone_number,
            'body' => 'yes po', 'kind' => SmsReply::YES, 'received_at' => CarbonImmutable::parse($repliedAt, 'Asia/Manila')]);
        if ($marked) {
            $text->update(['reordered_at' => CarbonImmutable::parse($repliedAt, 'Asia/Manila')->addHour()]);
        }
    }

    private function ordered(string $phone, string $at, float $amount, ?int $status = null, ?string $id = null, ?string $seller = null, array $tags = []): PancakeOrder
    {
        $this->seq++;
        $orderedAt = CarbonImmutable::parse($at, 'Asia/Manila');

        return PancakeOrder::create([
            'pancake_order_id' => $id ?? 'POS-'.$this->seq, 'ordered_on' => $orderedAt->toDateString(), 'ordered_at' => $orderedAt, 'phone_key' => substr($phone, -10),
            'seller_name' => $seller ?? $this->anna->pancake_name, 'tags' => $tags,
            'status' => $status, 'items_total' => $amount, 'total_price' => $amount, 'items' => [['quantity' => 2, 'variation_info' => ['name' => 'CanPro Guyabano']]],
        ]);
    }

    public function test_only_customers_who_said_yes_and_were_marked_reordered_are_listed_and_canceled_ones_stay_out_of_the_sales(): void
    {
        $this->saidYesAndMarked($this->texted('09170000001', 'Maria Santos', '2026-12-03 09:00'), '2026-12-03 10:00');
        $this->ordered('09170000001', '2026-12-04 15:00', 998);

        // Ordered straight in Pancake after the text: no YES, not marked.
        $this->texted('09170000002', 'Rose Tan', '2026-12-02 13:00');
        $this->ordered('09170000002', '2026-12-04 09:15', 619);

        $this->saidYesAndMarked($this->texted('09170000003', 'Carla Uy', '2026-12-03 18:00'), '2026-12-03 19:00');
        $this->ordered('09170000003', '2026-12-04 10:12', 500, PancakeOrder::CANCELED);

        $liza = $this->texted('09170000004', 'Liza Cruz', '2026-12-05 08:00');
        $liza->update(['reordered_at' => CarbonImmutable::parse('2026-12-05 10:30', 'Asia/Manila')]);
        $this->ordered('09170000004', '2026-12-05 11:00', 899, id: 'POS-AI');
        OrderDraft::create(['phone_key' => '9170000004', 'user_id' => $this->anna->id, 'is_ai' => true, 'data' => [], 'pancake_order_id' => 'POS-AI', 'created_in_pancake_at' => now()]);

        // Said yes, but nobody marked them reordered here.
        $this->saidYesAndMarked($this->texted('09170000008', 'Not Marked', '2026-12-03 09:00'), '2026-12-03 10:00', marked: false);
        $this->ordered('09170000008', '2026-12-04 10:00', 650);

        $this->saidYesAndMarked($this->texted('09170000005', 'Ben Garcia', '2026-11-20 10:00'), '2026-11-20 11:00');
        $this->ordered('09170000005', '2026-12-04 10:00', 700);
        $this->ordered('09170000006', '2026-12-04 10:00', 800);
        $this->saidYesAndMarked($this->texted('09170000007', 'Gone Order', '2026-12-03 10:00'), '2026-12-03 11:00');
        $this->ordered('09170000007', '2026-12-04 10:00', 800, 7);

        $response = $this->actingAs($this->anna)->get(route('sms-reminders.orders-confirmed.index'))->assertOk();

        $response->assertSeeInOrder(['Sat, Dec 5', 'Liza Cruz', 'AI-assisted', 'Fri, Dec 4', 'Maria Santos', 'Replied YES'])
            ->assertSee('Carla Uy')->assertDontSee('Rose Tan')->assertDontSee('Not Marked')->assertDontSee('Ben Garcia')->assertDontSee('Gone Order');
        $response->assertViewHas('counts', fn (array $counts) => [$counts['all'], $counts['ai'], $counts['reply'], $counts['canceled']] === [3, 1, 2, 1]);
        $response->assertViewHas('sales', 998.0 + 899);
        $response->assertViewHas('canceledAmount', 500.0);
    }

    public function test_a_cra_sees_only_orders_from_her_own_texts(): void
    {
        $mika = $this->cra('Mika');
        $this->saidYesAndMarked($this->texted('09170000001', 'Annas Customer', '2026-12-03 09:00'), '2026-12-03 10:00');
        $this->ordered('09170000001', '2026-12-04 15:00', 998);
        $this->saidYesAndMarked($this->texted('09170000002', 'Mikas Customer', '2026-12-03 09:00', $mika), '2026-12-03 10:00');
        $this->ordered('09170000002', '2026-12-04 15:00', 998, seller: $mika->pancake_name);

        $this->actingAs($this->anna)->get(route('sms-reminders.orders-confirmed.index', ['cra' => $mika->id]))->assertOk()
            ->assertSee('Annas Customer')->assertDontSee('Mikas Customer');
    }

    public function test_the_days_shown_follow_the_range_and_the_sort(): void
    {
        $this->saidYesAndMarked($this->texted('09170000001', 'Early Order', '2026-12-01 09:00'), '2026-12-01 10:00');
        $this->ordered('09170000001', '2026-12-01 15:00', 500);
        $this->saidYesAndMarked($this->texted('09170000002', 'Middle Order', '2026-12-02 09:00'), '2026-12-02 10:00');
        $this->ordered('09170000002', '2026-12-02 15:00', 500);
        $this->saidYesAndMarked($this->texted('09170000003', 'Late Order', '2026-12-03 09:00'), '2026-12-03 10:00');
        $this->ordered('09170000003', '2026-12-04 15:00', 500);

        $this->actingAs($this->anna)->get(route('sms-reminders.orders-confirmed.index', ['from' => '2026-12-02', 'to' => '2026-12-04', 'sort' => 'oldest']))->assertOk()
            ->assertDontSee('Early Order')->assertSeeInOrder(['Wed, Dec 2', 'Middle Order', 'Fri, Dec 4', 'Late Order']);
    }

    public function test_an_order_another_cra_or_a_buddy_account_made_after_her_text_is_not_hers(): void
    {
        $july = $this->cra('July');
        $this->saidYesAndMarked($this->texted('09170000001', 'Rubilyn Ranan', '2026-12-01 09:00'), '2026-12-01 10:00');
        $this->ordered('09170000001', '2026-12-03 12:45', 749, seller: $july->pancake_name);
        $this->saidYesAndMarked($this->texted('09170000002', 'Ricky Saludario', '2026-12-01 09:00'), '2026-12-01 10:00');
        $this->ordered('09170000002', '2026-12-04 19:11', 1040, seller: 'CLARICE DALONDONAN');
        $this->saidYesAndMarked($this->texted('09170000003', 'Own Sale', '2026-12-01 09:00'), '2026-12-01 10:00');
        $this->ordered('09170000003', '2026-12-04 10:00', 500);

        $this->actingAs($this->anna)->get(route('sms-reminders.orders-confirmed.index'))->assertOk()
            ->assertSee('Own Sale')->assertDontSee('Rubilyn Ranan')->assertDontSee('Ricky Saludario');
    }

    public function test_an_order_with_her_tag_or_her_lead_is_hers_whoever_processed_it(): void
    {
        $this->anna->update(['exclusive_tag_id' => 749]);
        $july = $this->cra('July');
        $july->update(['exclusive_tag_id' => 769]);

        // Her tag on the order, processed by July.
        $this->saidYesAndMarked($this->texted('09170000001', 'Tagged Hers', '2026-12-01 09:00'), '2026-12-01 10:00');
        $this->ordered('09170000001', '2026-12-02 10:00', 500, seller: $july->pancake_name, tags: [749]);
        // Her lead, processed by a buddy account, no tag yet.
        $this->saidYesAndMarked($this->texted('09170000002', 'Her Lead', '2026-12-01 09:00'), '2026-12-01 10:00');
        Lead::create(['order_id' => '9001', 'customer_name' => 'Her Lead', 'phone_number' => '09170000002', 'product_name' => 'CanPro', 'qty' => 1,
            'delivered_date' => '2026-10-01', 'consumption_days' => 30, 'est_out_of_stock_date' => '2026-11-30', 'listed_on' => '2026-11-30', 'lead_type' => Lead::TYPE_FSD, 'assigned_to' => $this->anna->id]);
        $this->ordered('09170000002', '2026-12-02 11:00', 600, seller: 'CLARICE DALONDONAN');
        // She sold it, but it carries July's tag: July's customer.
        $this->saidYesAndMarked($this->texted('09170000003', 'Julys Tag', '2026-12-01 09:00'), '2026-12-01 10:00');
        $this->ordered('09170000003', '2026-12-02 12:00', 700, tags: [769]);

        $this->actingAs($this->anna)->get(route('sms-reminders.orders-confirmed.index'))->assertOk()
            ->assertSee('Tagged Hers')->assertSee('Her Lead')->assertDontSee('Julys Tag');
    }

    public function test_an_order_made_on_the_website_counts_without_a_yes_and_is_told_apart_from_pancake_ones(): void
    {
        // Created with Create order here, no YES reply.
        $this->texted('09170000001', 'Website Order', '2026-12-02 09:00');
        $this->ordered('09170000001', '2026-12-03 10:00', 899, id: 'POS-WEB');
        OrderDraft::create(['phone_key' => '9170000001', 'user_id' => $this->anna->id, 'is_ai' => false, 'data' => [], 'pancake_order_id' => 'POS-WEB', 'created_in_pancake_at' => now()]);
        // Said yes, made in Pancake, marked reordered here.
        $this->saidYesAndMarked($this->texted('09170000002', 'Pancake Order', '2026-12-02 09:00'), '2026-12-02 10:00');
        $this->ordered('09170000002', '2026-12-03 11:00', 600);

        $response = $this->actingAs($this->anna)->get(route('sms-reminders.orders-confirmed.index'))->assertOk()
            ->assertSee('Website Order')->assertSee('Website (Create order)')->assertSee('Pancake Order')->assertSee('Pancake (marked reordered)');
        $response->assertViewHas('counts', fn (array $counts) => [$counts['all'], $counts['created'], $counts['website'], $counts['pancake']] === [2, 1, 1, 1]);

        $this->get(route('sms-reminders.orders-confirmed.index', ['show' => 'website']))->assertSee('Website Order')->assertDontSee('Pancake Order');
    }

    public function test_a_website_order_after_a_yes_counts_up_to_30_days_after_the_text_others_only_7(): void
    {
        // Said yes, the CRA made the order with Create order 12 days later.
        $this->saidYesAndMarked($this->texted('09170000001', 'Late Website Order', '2026-11-22 09:00'), '2026-11-22 10:00', marked: false);
        $this->ordered('09170000001', '2026-12-04 10:00', 899, id: 'POS-LATE');
        OrderDraft::create(['phone_key' => '9170000001', 'user_id' => $this->anna->id, 'is_ai' => false, 'data' => [], 'pancake_order_id' => 'POS-LATE', 'created_in_pancake_at' => now()]);
        // Same 12 days, website order but no yes.
        $this->texted('09170000002', 'Late No Yes', '2026-11-22 09:00');
        $this->ordered('09170000002', '2026-12-04 10:00', 899, id: 'POS-NOYES');
        OrderDraft::create(['phone_key' => '9170000002', 'user_id' => $this->anna->id, 'is_ai' => false, 'data' => [], 'pancake_order_id' => 'POS-NOYES', 'created_in_pancake_at' => now()]);
        // Same 12 days, yes and marked, but made in Pancake.
        $this->saidYesAndMarked($this->texted('09170000003', 'Late Pancake Order', '2026-11-22 09:00'), '2026-11-22 10:00');
        $this->ordered('09170000003', '2026-12-04 10:00', 600);
        // Website order after a yes, but 31 days after the text.
        $this->saidYesAndMarked($this->texted('09170000004', 'Too Late', '2026-11-03 09:00'), '2026-11-03 10:00', marked: false);
        $this->ordered('09170000004', '2026-12-04 10:00', 899, id: 'POS-OLD');
        OrderDraft::create(['phone_key' => '9170000004', 'user_id' => $this->anna->id, 'is_ai' => false, 'data' => [], 'pancake_order_id' => 'POS-OLD', 'created_in_pancake_at' => now()]);

        $this->actingAs($this->anna)->get(route('sms-reminders.orders-confirmed.index'))->assertOk()
            ->assertSee('Late Website Order')->assertDontSee('Late No Yes')->assertDontSee('Late Pancake Order')->assertDontSee('Too Late');
    }
}
