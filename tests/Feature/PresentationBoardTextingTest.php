<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\OrderDraft;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SmsMessage;
use App\Models\SmsReply;
use App\Models\User;
use App\Services\PresentationBoard;
use App\Services\PresentationBoardTexting;
use App\Support\SmsNoOrderReason;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PresentationBoardTextingTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private User $cra;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-21 18:00', 'Asia/Manila'));
        $this->supervisor = User::create(['email' => 'sup@example.com', 'role_id' => Role::firstWhere('slug', Role::CRA_SUPERVISOR)->id, 'is_active' => true]);
        $this->cra = User::create(['email' => 'regina@example.com', 'display_name' => 'Regina', 'pancake_name' => 'CRD REGINA',
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true, 'shift_start' => '06:00', 'shift_end' => '15:00']);
        Setting::put('customers.crd_accounts', json_encode(['CRD REGINA']));
    }

    private function text(string $phone, string $at, string $kind = RestockReminder::REMINDER, string $status = RestockReminder::SENT): RestockReminder
    {
        $sentAt = CarbonImmutable::parse($at, 'Asia/Manila');
        $text = RestockReminder::create(['phone_key' => $phone, 'phone_number' => '0'.$phone, 'customer_name' => 'JUAN DELA CRUZ', 'products' => 'Sinuxyl', 'customer_type' => 'Exclusive',
            'run_out_on' => $sentAt->toDateString(), 'remind_on' => $sentAt->toDateString(), 'user_id' => $this->cra->id, 'status' => $status, 'kind' => $kind,
            'follow_up_number' => $kind === RestockReminder::FOLLOW_UP ? 1 : 0, 'sent_at' => $status === RestockReminder::SENT ? $sentAt->utc() : null]);
        $text->forceFill(['created_at' => $sentAt->utc()])->save();

        return $text;
    }

    private function order(string $phone, string $at, float $amount, string $seller = 'CRD REGINA', int $status = 3): PancakeOrder
    {
        $orderedAt = CarbonImmutable::parse($at, 'Asia/Manila');

        return PancakeOrder::create(['pancake_order_id' => 'P'.++$this->seq, 'phone_key' => $phone, 'phone_number' => '0'.$phone, 'customer_name' => 'Juan', 'seller_name' => $seller,
            'ordered_at' => $orderedAt->utc(), 'ordered_on' => $orderedAt->toDateString(), 'status' => $status, 'status_name' => 'delivered', 'items_total' => $amount, 'total_price' => $amount,
            'items' => [['name' => 'Sinuxyl', 'quantity' => 1]]]);
    }

    private function reply(RestockReminder $text, string $at, string $body, string $kind, bool $readByAi = false): SmsReply
    {
        $receivedAt = CarbonImmutable::parse($at, 'Asia/Manila')->utc();

        return SmsReply::create(['user_id' => $this->cra->id, 'restock_reminder_id' => $text->id, 'phone_key' => $text->phone_key, 'phone_number' => $text->phone_number,
            'body' => $body, 'kind' => $kind, 'received_at' => $receivedAt, 'ai_read_at' => $readByAi ? $receivedAt : null]);
    }

    /**
     * @return array{summary: array<string, mixed>, details: array<string, mixed>}
     */
    private function build(): array
    {
        return app(PresentationBoardTexting::class)->build(CarbonImmutable::parse('2026-12-01'), CarbonImmutable::now());
    }

    /**
     * An order made on the website for the customer (Create order), which confirms it came from the text.
     */
    private function madeHere(PancakeOrder $order, bool $byAi = false): void
    {
        OrderDraft::create(['pancake_order_id' => $order->pancake_order_id, 'phone_key' => $order->phone_key, 'user_id' => $this->cra->id, 'data' => [], 'is_ai' => $byAi]);
    }

    public function test_only_orders_confirmed_from_a_text_and_sold_by_a_cra_count(): void
    {
        $this->text('9170000001', '2026-12-05 09:00');
        $this->madeHere($this->order('9170000001', '2026-12-06 09:00', 1000));
        $this->text('9170000002', '2026-12-05 09:00');
        $this->order('9170000002', '2026-12-06 09:00', 700); // soon after a text, but not confirmed
        $this->text('9170000003', '2026-12-05 09:00');
        $this->madeHere($this->order('9170000003', '2026-12-06 09:00', 700, status: PancakeOrder::CANCELED));
        $this->text('9170000004', '2026-12-05 09:00');
        $this->madeHere($this->order('9170000004', '2026-12-13 09:00', 700)); // past 7 days
        $this->text('9170000005', '2026-11-28 09:00');
        $this->madeHere($this->order('9170000005', '2026-12-02 09:00', 300)); // a late November text, ordered in December

        $built = $this->build();

        $this->assertSame(['orders' => 2, 'sales' => 1300.0], $built['summary']['orders']);
        $this->assertSame(['orders' => 0, 'sales' => 0.0], $built['summary']['ai']);
        $this->assertSame(2, array_sum(array_column($built['summary']['days'], 'orders')));
    }

    public function test_an_order_counts_under_the_last_text_and_follow_ups_are_told_apart(): void
    {
        $this->text('9170000001', '2026-12-05 09:00');
        $this->text('9170000001', '2026-12-09 09:00', RestockReminder::FOLLOW_UP);
        $this->madeHere($this->order('9170000001', '2026-12-10 09:00', 1000));

        $built = $this->build();

        $this->assertSame(1, $built['summary']['follow_up_orders']);
        $this->assertSame('Follow-up 1', $built['details']['orders'][0]['what']);
        $this->assertSame(['Restock text', 'Follow-up 1'], array_column($built['details']['steps'], 'what'));
        $this->assertSame([0, 1], array_column($built['details']['steps'], 'settled_orders'));
    }

    public function test_the_ai_orders_are_part_of_the_orders_from_texts(): void
    {
        $text = $this->text('9170000001', '2026-12-09 09:00');
        $this->reply($text, '2026-12-09 16:00', 'Yes po', SmsReply::YES, readByAi: true);
        SmsMessage::create(['restock_reminder_id' => $text->id, 'phone_user_id' => $this->cra->id, 'phone_number' => $text->phone_number, 'body' => 'Address: 12 Mabini St', 'is_ai' => true,
            'sent_at' => CarbonImmutable::parse('2026-12-09 16:00:20', 'Asia/Manila')->utc()]);
        $this->madeHere($this->order('9170000001', '2026-12-09 17:00', 1000), byAi: true);

        $built = $this->build();

        $one = ['orders' => 1, 'sales' => 1000.0];
        $this->assertSame([$one, $one, $one], [$built['summary']['orders'], $built['summary']['ai'], $built['summary']['agent']['full']]);
        // Answered within a minute, after the 6 AM–3 PM shift.
        $this->assertSame([1, 1, 1, 1], [$built['summary']['agent']['read'], $built['summary']['agent']['quick'], $built['summary']['agent']['late'], $built['summary']['agent']['wanted']]);
        $this->assertSame(['Yes po', '(Message with their name and address)'], array_column($built['details']['chats'][0]['chat'], 2));
        $this->assertStringNotContainsString('9170000001', json_encode($built));
    }

    public function test_a_website_order_after_a_yes_counts_up_to_30_days_after_the_text(): void
    {
        $text = $this->text('9170000001', '2026-12-01 09:00');
        $this->reply($text, '2026-12-01 10:00', 'Yes', SmsReply::YES);
        $this->madeHere($this->order('9170000001', '2026-12-13 09:00', 999)); // 12 days later, as Orders Confirmed counts it

        $built = $this->build();

        $this->assertSame(['orders' => 1, 'sales' => 999.0], $built['summary']['orders']);
        $this->assertSame('Dec 1', $built['details']['orders'][0]['sent']);
    }

    public function test_the_ai_helped_only_when_it_answered_the_customer_not_when_it_read_or_handed_over(): void
    {
        $aiText = fn (RestockReminder $text, string $at, string $body) => SmsMessage::create(['restock_reminder_id' => $text->id, 'phone_user_id' => $this->cra->id,
            'phone_number' => $text->phone_number, 'body' => $body, 'is_ai' => true, 'sent_at' => CarbonImmutable::parse($at, 'Asia/Manila')->utc()]);
        $answered = $this->text('9170000001', '2026-12-09 09:00');
        $this->reply($answered, '2026-12-09 10:00', 'Yes', SmsReply::YES, readByAi: true);
        $aiText($answered, '2026-12-09 10:00:05', 'Salamat po Juan! Same po ba sa last order ninyo: 1 Sinuxyl?');
        $this->madeHere($this->order('9170000001', '2026-12-09 12:00', 1000));
        $handedOver = $this->text('9170000002', '2026-12-09 09:00');
        $this->reply($handedOver, '2026-12-09 10:00', 'Magkano po?', SmsReply::YES, readByAi: true);
        $aiText($handedOver, '2026-12-09 10:00:05', 'Sige po Juan, may tatawag po sa inyo na personal order assistant para masagot ito. Salamat po!');
        $this->madeHere($this->order('9170000002', '2026-12-09 12:00', 700));
        $onlyRead = $this->text('9170000003', '2026-12-09 09:00');
        $this->reply($onlyRead, '2026-12-09 10:00', 'order aq', SmsReply::YES, readByAi: true);
        $this->madeHere($this->order('9170000003', '2026-12-09 12:00', 500));

        $built = $this->build();

        $this->assertSame(['orders' => 3, 'sales' => 2200.0], $built['summary']['orders']);
        $this->assertSame(['orders' => 1, 'sales' => 1000.0], $built['summary']['ai']);
        $this->assertSame([1000.0], array_column($built['details']['chats']->all(), 'amt'));
        $this->assertSame([1000 => true, 700 => false, 500 => false], array_column($built['details']['orders']->all(), 'ai', 'amt'));
    }

    public function test_quick_answers_leave_out_requests_to_stop(): void
    {
        $text = $this->text('9170000001', '2026-12-09 09:00');
        $this->reply($text, '2026-12-09 16:00', 'STOP', SmsReply::STOP, readByAi: true);
        SmsMessage::create(['restock_reminder_id' => $text->id, 'phone_user_id' => $this->cra->id, 'phone_number' => $text->phone_number, 'body' => 'Sige po, hindi na po kayo makakatanggap ng text.',
            'is_ai' => true, 'sent_at' => CarbonImmutable::parse('2026-12-09 16:00:10', 'Asia/Manila')->utc()]);

        $agent = $this->build()['summary']['agent'];

        $this->assertSame([1, 0, 1, 0], [$agent['read'], $agent['quick'], $agent['quick_stops'], $agent['late']]);
    }

    public function test_reasons_count_each_customer_once_and_leave_out_who_ordered_after_replying(): void
    {
        $stock = $this->text('9170000001', '2026-12-05 09:00');
        $this->reply($stock, '2026-12-05 10:00', 'Meron pa po', SmsReply::HAS_STOCK);
        $this->reply($stock, '2026-12-05 11:00', 'STOP', SmsReply::STOP);
        $ordered = $this->text('9170000002', '2026-12-05 09:00');
        $this->reply($ordered, '2026-12-05 10:00', 'Meron pa po', SmsReply::HAS_STOCK);
        $this->order('9170000002', '2026-12-08 09:00', 1000);
        $this->reply($this->text('9170000003', '2026-12-05 09:00'), '2026-12-05 10:00', 'STOP', SmsReply::STOP);
        $complaint = $this->reply($this->text('9170000004', '2026-12-05 09:00'), '2026-12-05 10:00', 'Yes', SmsReply::YES);
        $complaint->forceFill(['no_order_reason' => SmsNoOrderReason::NO_RESULTS])->save();
        $this->reply($this->text('9170000005', '2026-12-05 09:00'), '2026-12-05 10:00', 'Hello po', SmsReply::OTHER);

        $built = $this->build();

        $this->assertEqualsCanonicalizing([['Still has stock', 0, 1], ['No result from the product', 1, 0], ['Opted out, gave no reason', 0, 1]],
            array_map(fn (array $reason) => [$reason['label'], $reason['on'], $reason['out']], $built['summary']['reasons']));
        $this->assertSame('Opted out, gave no reason', last($built['summary']['reasons'])['label']);
        $this->assertSame(['customers' => 5, 'yes' => 0, 'stop' => 2], $built['summary']['replied']);
    }

    public function test_texts_count_customers_out_of_the_text_lists(): void
    {
        $this->text('9170000001', '2026-12-05 09:00');
        $this->text('9170000001', '2026-12-12 09:00', RestockReminder::FOLLOW_UP);
        $this->text('9170000002', '2026-12-05 09:00', status: RestockReminder::PENDING);
        $this->text('9170000003', '2026-12-05 09:00', status: RestockReminder::SKIPPED);

        $this->assertSame(['sent' => 2, 'follow_ups' => 1, 'customers' => 1, 'listed' => 3, 'waiting' => 1], $this->build()['summary']['texts']);
    }

    public function test_backlog_counts_customers_handled_after_they_were_handed_out(): void
    {
        $lead = fn (string $phone, array $fields = []) => Lead::create(['order_id' => 'L'.++$this->seq, 'customer_name' => 'Juan Cruz', 'phone_number' => '0'.$phone, 'product_name' => 'Sinuxyl', 'qty' => 1, 'consumption_days' => 30, 'lead_type' => 'fsd',
            'delivered_date' => '2026-08-01', 'est_out_of_stock_date' => '2026-09-01', 'listed_on' => '2026-09-01', 'assigned_to' => $this->cra->id, ...$fields]);
        $handled = $lead('9170000001', ['status' => 'answered', 'repeat_purchase' => 'yes', 'repeat_purchase_on' => '2026-12-20']);
        $lead('9170000001'); // the same customer's other lead, never touched
        $waiting = $lead('9170000002');
        $lead('9170000003');
        foreach ([$handled, $waiting] as $handed) {
            DB::table('backlog_handouts')->insert(['lead_id' => $handed->id, 'user_id' => $this->cra->id, 'handed_on' => '2026-12-10', 'source' => 'pool', 'created_at' => '2026-12-10 01:00:00', 'updated_at' => '2026-12-10 01:00:00']);
        }

        $built = $this->build();

        $this->assertSame(['reached' => 1, 'texted' => 0, 'left' => 2, 'reordered' => 1], $built['summary']['backlog']);
        $this->assertSame([['Jul – Sep 2026', 2]], $built['details']['left']);
    }

    public function test_the_board_shows_the_section_from_december_and_fetches_the_rows_on_a_click(): void
    {
        $this->text('9170000001', '2026-12-05 09:00');
        $this->madeHere($this->order('9170000001', '2026-12-06 09:00', 1000));
        app(PresentationBoard::class)->refresh();

        $this->actingAs($this->supervisor)->get(route('presentation-board.index'))->assertOk()->assertDontSee('what texting and the AI contributed');
        $this->artisan('presentation-board:refresh-texting')->assertSuccessful();

        $this->get(route('presentation-board.index'))->assertOk()->assertSee('December sales: what texting and the AI contributed')->assertSee('100.0%');
        $this->get(route('presentation-board.index', ['from' => '2026-10', 'to' => '2026-11']))->assertOk()->assertDontSee('what texting and the AI contributed');
        $this->getJson(route('presentation-board.texting', ['month' => '2026-12']))->assertOk()->assertJsonPath('orders.0.n', 'Juan C.')->assertJsonPath('orders.0.p', '0001');
        $this->getJson(route('presentation-board.texting', ['month' => '2026-11']))->assertNotFound();
        $this->actingAs($this->cra)->getJson(route('presentation-board.texting', ['month' => '2026-12']))->assertForbidden();
    }

    #[DataProvider('replies')]
    public function test_why_a_reply_says_no(string $kind, string $body, ?string $aiReason, string $expected): void
    {
        $this->assertSame($expected, SmsNoOrderReason::of($kind, $body, null, $aiReason));
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: ?string, 3: string}>
     */
    public static function replies(): array
    {
        return [
            'the AI read why' => [SmsReply::NOT_INTERESTED, 'Financial reason', 'price', SmsNoOrderReason::NO_BUDGET],
            'complaint in other words' => [SmsReply::OTHER, 'Hindi po gumaling sa gamot nyo po.', null, SmsNoOrderReason::NO_RESULTS],
            'complaint read as a yes' => [SmsReply::YES, 'di gumaling mata ko', null, SmsNoOrderReason::NO_RESULTS],
            'fake' => [SmsReply::OTHER, 'Fake nmn ung oil sayang 400 ko', null, SmsNoOrderReason::BAD_ITEM],
            'stock over later' => [SmsReply::HAS_STOCK, 'Next time, meron pa po ako', null, SmsNoOrderReason::STOCK],
            'stop with a reason' => [SmsReply::STOP, 'Stop meron pa ako', 'opted_out', SmsNoOrderReason::STOCK],
            'bare stop' => [SmsReply::STOP, 'STOP', 'opted_out', SmsNoOrderReason::OPTED_OUT],
            'plain no' => [SmsReply::OTHER, 'Hinde na po', null, SmsNoOrderReason::SAID_NO],
            'a yes' => [SmsReply::YES, 'Yes po', null, SmsNoOrderReason::NONE],
            'a question' => [SmsReply::OTHER, 'Magkano po?', null, SmsNoOrderReason::NONE],
        ];
    }
}
