<?php

namespace Tests\Feature;

use App\Models\OrderDraft;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SmsDeclineReason;
use App\Models\SmsReply;
use App\Models\User;
use App\Support\SmsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Ready to order: customers who replied YES and haven't ordered since, and Create order, a draft filled in from their
 * last Pancake order until the CRA presses Create, which makes the order in Pancake POS under her account and tag.
 */
class ReadyToOrderTest extends TestCase
{
    use RefreshDatabase;

    private const SELLER = 'bc206850-e54c-41f8-8c5b-c4cafdb04d28';

    private User $regina;

    private User $lhea;

    /** @var list<array<string, mixed>> orders POSTed to Pancake */
    private array $created = [];

    /** @var list<array{url: string, data: array<string, mixed>}> customer notes POSTed to Pancake */
    private array $notes = [];

    /** The customer's Messenger chat on their last order's page (null: that order didn't come from a chat). */
    private ?string $chatId = 'page-9_conv-1';

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-04 10:00', 'Asia/Manila'));
        config(['services.pancake.key' => 'pos-key', 'services.pancake.access_token' => null, 'services.pancake.shop_id' => '1']);
        Setting::put(SmsSettings::ENABLED, '1');
        $this->regina = $this->cra('Regina', 'CRD REJ', 768);
        $this->lhea = $this->cra('Lhea', 'CRD Lhei', 770);
        PancakeOrder::create(['pancake_order_id' => 'P-1', 'ordered_on' => '2026-11-01', 'ordered_at' => '2026-11-01 02:00:00', 'seller_pancake_id' => self::SELLER,
            'seller_name' => 'CRD REJ', 'phone_key' => '9990000000', 'status' => 3, 'total_price' => 500]);
        $this->fakePancake();
    }

    private function cra(string $name, string $pancake, int $tag): User
    {
        return User::create(['email' => strtolower($name).'@example.com', 'display_name' => $name, 'pancake_name' => $pancake, 'exclusive_tag_id' => $tag,
            'exclusive_tag_name' => "CRD - {$name} (EXCLUSIVE LEADS)", 'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true]);
    }

    /** A customer of $cra texted yesterday who replied YES this morning. */
    private function saidYes(string $phone, ?User $cra = null): string
    {
        $key = substr($phone, -10);
        $text = RestockReminder::create(['phone_key' => $key, 'phone_number' => $phone, 'customer_name' => 'Benjamin Tolentino', 'products' => 'Pterygium',
            'customer_type' => 'repeat', 'run_out_on' => '2026-12-08', 'remind_on' => '2026-12-03', 'kind' => RestockReminder::REMINDER, 'follow_up_number' => 0,
            'user_id' => ($cra ?? $this->regina)->id, 'status' => RestockReminder::SENT, 'sent_at' => now()->subDay(), 'message' => 'Hi Benjamin!']);
        SmsReply::create(['user_id' => ($cra ?? $this->regina)->id, 'restock_reminder_id' => $text->id, 'phone_key' => $key, 'phone_number' => $phone,
            'body' => 'YES po', 'kind' => SmsReply::YES, 'received_at' => now()->subHour()]);

        return $key;
    }

    /**
     * Pancake: the customer's last order (2 × Pterygium at ₱895, with the address's location ids), creating an order, and
     * reading it back as saved.
     */
    private function fakePancake(): void
    {
        Http::fake(function (Request $request) {
            if ($request->method() === 'POST' && str_contains($request->url(), '/create_note')) {
                $this->notes[] = ['url' => $request->url(), 'data' => $request->data()];

                return Http::response(['success' => true]);
            }
            if ($request->method() === 'POST') {
                $this->created[] = $request->data();

                return Http::response(['success' => true, 'data' => ['id' => 'new-1']]);
            }
            if (str_contains($request->url(), '/orders/new-1')) {
                $order = end($this->created);

                return Http::response(['success' => true, 'data' => ['id' => 'new-1', 'system_id' => 50001, 'assigning_seller' => ['id' => self::SELLER],
                    'conversation_id' => $order['conversation_id'] ?? null,
                    'tags' => array_map(fn (int $id) => ['id' => $id], $order['tags'] ?? []), 'total_price' => 1790]]);
            }
            if (str_contains($request->url(), 'search=')) {
                return Http::response(['success' => true, 'data' => [[
                    'id' => 'old-1', 'inserted_at' => '2026-06-21T02:00:00', 'status' => 3, 'total_price' => 1790, 'cod' => 1840,
                    'page' => ['name' => 'Pterygium Care'], 'tags' => [['id' => 389, 'name' => 'PTERYGIUM']],
                    'status_history' => [['status' => 0, 'updated_at' => '2026-06-21T02:00:00'], ['status' => 2, 'updated_at' => '2026-06-22T08:04:13'], ['status' => 3, 'updated_at' => '2026-06-25T06:12:12']],
                    'partner' => ['partner_name' => 'J&T Phi', 'extend_code' => 'JT0028153735496', 'partner_status' => 'delivered', 'count_of_delivery' => 1,
                        'picked_up_at' => '2026-06-22T08:04:13', 'printed_form' => 'https://content.pancake.vn/waybill.pdf'],
                    'customer' => ['id' => 'shop-cust-5', 'customer_id' => 'cust-77', 'notes' => [
                        ['message' => 'Prefers delivery after 5 PM', 'created_at' => 1782000000000, 'created_by' => ['fb_name' => 'Kim Gan'], 'removed_at' => null],
                        ['message' => 'Old removed note', 'created_at' => 1781000000000, 'created_by' => ['fb_name' => 'Kim Gan'], 'removed_at' => 1781500000000],
                    ]], 'bill_full_name' => 'Benjamin T.', 'bill_phone_number' => '09170000102',
                    'page_id' => 'page-9', 'warehouse_id' => 'wh-1', 'shipping_fee' => 50, 'conversation_id' => $this->chatId, 'post_id' => 'page-9_post-3',
                    'shipping_address' => ['address' => 'Blk 4 Lot 12 Sampaguita St.', 'province_id' => '63_196', 'district_id' => '63_1966640', 'commune_id' => '63_19666405469',
                        'commnue_name' => 'Fe', 'district_name' => 'Jamindan', 'province_name' => 'Capiz'],
                    'items' => [['product_id' => 'prod-1', 'variation_id' => 'var-1', 'quantity' => 2, 'discount_each_product' => 0, 'variation_info' => ['name' => 'Pterygium', 'display_id' => '2 Pterygium Drops', 'retail_price' => 895]]],
                ]]]);
            }

            if (str_contains($request->url(), '/products/variations')) {
                return Http::response(['data' => [
                    ['id' => 'var-3', 'product_id' => 'prod-1', 'display_id' => '3 Pterygium Drops', 'retail_price' => 999, 'product' => ['name' => 'Pterygium']],
                    ['id' => 'var-mix', 'product_id' => 'prod-1', 'display_id' => '2 Pterygium + 1 Haplunas Balm', 'retail_price' => 500, 'product' => ['name' => 'Pterygium']],
                    ['id' => 'var-1', 'product_id' => 'prod-1', 'display_id' => '2 Pterygium Drops', 'retail_price' => 799, 'product' => ['name' => 'Pterygium']],
                    ['id' => 'var-a2', 'product_id' => 'prod-2', 'display_id' => '2 AudiCure', 'retail_price' => 819, 'product' => ['name' => 'AudiCure']],
                ], 'total_pages' => 1]);
            }

            return Http::response(['data' => [], 'total_pages' => 1]);
        });
    }

    /**
     * @return array<string, mixed> the order form as the page fills it in
     */
    private function form(array $changes = []): array
    {
        return array_replace([
            'bill_full_name' => 'Benjamin Tolentino', 'bill_phone_number' => '09170000102', 'address' => 'Blk 4 Lot 12 Sampaguita St.',
            'original_address' => 'Blk 4 Lot 12 Sampaguita St.', 'province_id' => '63_196', 'district_id' => '63_1966640', 'commune_id' => '63_19666405469',
            'location' => 'Fe, Jamindan, Capiz', 'page_id' => 'page-9', 'warehouse_id' => 'wh-1', 'shipping_fee' => 50, 'last_order' => 'Jun 21, 2026', 'crd_tag' => 'segmentation',
            'items' => [['variation_id' => 'var-1', 'product_id' => 'prod-1', 'name' => 'Pterygium', 'quantity' => 2, 'price' => 895]],
        ], $changes);
    }

    public function test_a_yes_not_interested_on_the_call_leaves_ready_to_order_with_the_reason_and_one_follow_up_when_they_still_have_stock(): void
    {
        $key = $this->saidYes('09171234567');

        $this->actingAs($this->regina)->post(route('sms-reminders.ready.not-interested', $key), ['reason' => 'has_stock', 'follow_up_on' => '2026-12-25'])
            ->assertRedirect(route('sms-reminders.ready.index'))->assertSessionHas('status', 'Benjamin Tolentino is off Ready to order: May stock pa. Follow-up on Dec 25.');

        $this->assertNotNull(SmsReply::sole()->handled_at);
        $reason = SmsDeclineReason::sole();
        $this->assertSame(['has_stock', SmsDeclineReason::CALL, $this->regina->id], [$reason->category, $reason->source, $reason->user_id]);
        $followUp = RestockReminder::where('kind', RestockReminder::FOLLOW_UP)->sole();
        $this->assertSame(['2026-12-25', RestockReminder::PENDING, $this->regina->id], [$followUp->remind_on->toDateString(), $followUp->status, $followUp->scheduled_by]);
        $this->get(route('sms-reminders.ready.index'))->assertOk()->assertSee('Nobody is waiting for their order.');
        $this->get(route('sms-reminders.conversations.index', ['group' => 'not_interested']))->assertOk()->assertSee('Benjamin Tolentino');
    }

    public function test_not_interested_needs_a_note_for_other_and_only_the_customers_cra_may_mark_it(): void
    {
        $key = $this->saidYes('09171234567');

        $this->actingAs($this->lhea)->post(route('sms-reminders.ready.not-interested', $key), ['reason' => 'price'])->assertForbidden();
        $this->actingAs($this->regina)->post(route('sms-reminders.ready.not-interested', $key), ['reason' => 'other'])
            ->assertSessionHasErrors(['note' => 'The reason field is required when reason is other.']);

        $this->assertNull(SmsReply::sole()->handled_at);
        $this->assertSame(0, SmsDeclineReason::count());
    }

    public function test_a_yes_turns_overdue_an_hour_into_the_cras_shift(): void
    {
        $this->regina->update(['shift_start' => '06:00', 'shift_end' => '15:00']);
        $this->saidYes('09171234567');
        SmsReply::query()->update(['received_at' => now()]);

        $this->actingAs($this->regina)->get(route('sms-reminders.ready.index'))->assertOk()->assertDontSee('· Overdue');

        $this->travel(1)->hours();
        $this->get(route('sms-reminders.ready.index'))->assertOk()->assertSee('1 h · Overdue');
    }

    public function test_a_reply_the_app_missed_is_marked_ready_to_order_by_the_cra(): void
    {
        $key = $this->saidYes('09170000102');
        SmsReply::where('phone_key', $key)->update(['body' => 'yes po tama po, pasensiya na po kauwi lang po galing work', 'kind' => SmsReply::OTHER,
            'handled_at' => now(), 'handled_by' => $this->regina->id]);
        $this->actingAs($this->regina)->get(route('sms-reminders.ready.index'))->assertViewHas('threads', fn ($threads) => $threads->isEmpty());
        $this->actingAs($this->regina)->get(route('sms-reminders.conversations.index', ['phone' => $key, 'show' => 'all']))->assertSee('Mark ready to order');

        $followUp = RestockReminder::create(['phone_key' => $key, 'phone_number' => '09170000102', 'customer_name' => 'Benjamin Tolentino', 'products' => 'Pterygium',
            'customer_type' => 'repeat', 'run_out_on' => '2026-12-08', 'remind_on' => '2026-12-10', 'kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1,
            'user_id' => $this->regina->id, 'status' => RestockReminder::PENDING]);
        $this->actingAs($this->lhea)->post(route('sms-reminders.conversations.ready', $key))->assertForbidden();
        $this->actingAs($this->regina)->post(route('sms-reminders.conversations.ready', $key))
            ->assertRedirect(route('sms-reminders.ready.index', ['phone' => $key]));

        $reply = SmsReply::where('phone_key', $key)->sole();
        $this->assertSame([SmsReply::YES, null, 'Marked ready to order by Regina · automatic follow-ups stopped'], [$reply->kind, $reply->handled_at, $reply->action]);
        // On Ready to order the CRA calls them: no automatic follow-up.
        $this->assertSame([RestockReminder::SKIPPED, 'Said yes (Ready to order)'], [$followUp->fresh()->status, $followUp->fresh()->error]);
        $this->actingAs($this->regina)->get(route('sms-reminders.ready.index'))->assertViewHas('threads', fn ($threads) => $threads->pluck('phone_key')->all() === [$key]);
        $this->actingAs($this->regina)->get(route('sms-reminders.conversations.index', ['phone' => $key, 'show' => 'all']))->assertDontSee('Mark ready to order');
    }

    public function test_marking_ready_a_customer_who_already_ordered_since_their_reply_keeps_them_off_the_list(): void
    {
        $key = $this->saidYes('09170000102');
        SmsReply::where('phone_key', $key)->update(['kind' => SmsReply::OTHER]);
        PancakeOrder::create(['pancake_order_id' => 'P-2', 'ordered_on' => '2026-12-04', 'ordered_at' => '2026-12-04 01:30:00', 'seller_name' => 'CRD REJ',
            'phone_key' => $key, 'status' => 0, 'total_price' => 895]);

        $this->actingAs($this->regina)->from(route('sms-reminders.conversations.index', ['phone' => $key]))
            ->post(route('sms-reminders.conversations.ready', $key))
            ->assertRedirect(route('sms-reminders.conversations.index', ['phone' => $key]))
            ->assertSessionHas('status', fn (string $status) => str_contains($status, 'already has a Pancake order'));
        $this->actingAs($this->regina)->get(route('sms-reminders.ready.index'))->assertViewHas('threads', fn ($threads) => $threads->isEmpty());
    }

    public function test_ready_to_order_lists_who_said_yes_and_has_not_ordered_since(): void
    {
        $this->saidYes('09170000102');
        $ordered = $this->saidYes('09170000103');
        PancakeOrder::create(['pancake_order_id' => 'P-2', 'ordered_on' => '2026-12-04', 'ordered_at' => '2026-12-04 01:30:00', 'seller_name' => 'CRD REJ',
            'phone_key' => $ordered, 'status' => 0, 'total_price' => 895]);

        $this->actingAs($this->regina)->get(route('sms-reminders.ready.index'))->assertOk()
            ->assertSee('Create order')
            ->assertViewHas('threads', fn ($threads) => $threads->pluck('phone_key')->all() === ['9170000102']);
    }

    public function test_show_earlier_messages_opens_the_whole_chat(): void
    {
        $key = $this->saidYes('09170000102');

        $this->actingAs($this->regina)->get(route('sms-reminders.ready.index', ['phone' => $key]))->assertOk()
            ->assertSee('Show earlier messages (1)')->assertDontSee('Hi Benjamin!');
        $this->get(route('sms-reminders.ready.index', ['phone' => $key, 'all' => 1]))->assertOk()
            ->assertDontSee('Show earlier messages')->assertSee('Hi Benjamin!');
    }

    public function test_a_cra_with_a_linked_phone_can_call_each_customer_and_from_the_order(): void
    {
        $first = $this->saidYes('09170000102');
        $second = $this->saidYes('09170000104');
        $callUrl = fn (string $key) => 'data-call-url="'.route('sms-reminders.conversations.call', $key).'"';

        $this->actingAs($this->regina)->get(route('sms-reminders.ready.index'))->assertOk()
            ->assertDontSee('data-call-url', false);

        $this->regina->forceFill(['call_webhook_url' => 'https://trigger.macrodroid.com/device-1/call'])->save();
        $this->get(route('sms-reminders.ready.index', ['phone' => $first]))->assertOk()
            ->assertSee($callUrl($first), false)
            ->assertSee($callUrl($second), false);
        $this->get(route('sms-reminders.ready.index', ['phone' => $second, 'order' => 1]))->assertOk()
            ->assertSee('Call Benjamin Tolentino from your phone', false)
            ->assertSee($callUrl($second), false);
    }

    public function test_information_shows_their_notes_and_orders_with_the_waybill(): void
    {
        $key = $this->saidYes('09170000102');

        $this->actingAs($this->regina)->get(route('sms-reminders.ready.index', ['phone' => $key]))->assertOk()
            ->assertSee('Prefers delivery after 5 PM')
            ->assertDontSee('Old removed note')
            ->assertSeeInOrder(['#old-1', 'Delivered', 'J&amp;T', 'JT0028153735496', 'View waybill'], false)
            ->assertSee('href="https://content.pancake.vn/waybill.pdf"', false)
            ->assertSee('Delivered · 1 attempt')
            ->assertSee('PTERYGIUM');
    }

    public function test_information_opens_again_from_the_cache_that_cannot_hold_objects(): void
    {
        config(['cache.stores.array.serialize' => true, 'cache.serializable_classes' => false]);
        Cache::forgetDriver('array');
        $key = $this->saidYes('09170000102');

        foreach ([1, 2] as $visit) {
            $this->actingAs($this->regina)->get(route('sms-reminders.ready.index', ['phone' => $key]))->assertOk()
                ->assertSee('Prefers delivery after 5 PM')
                ->assertSee('JT0028153735496');
        }
    }

    public function test_a_note_is_saved_to_the_customer_in_pancake_signed_by_the_cra(): void
    {
        $key = $this->saidYes('09170000102');

        $this->actingAs($this->lhea)->post(route('sms-reminders.ready.note', $key), ['message' => 'Not hers'])->assertForbidden();
        $this->actingAs($this->regina)->post(route('sms-reminders.ready.note', $key), ['message' => 'Call after lunch'])
            ->assertRedirect(route('sms-reminders.ready.index', ['phone' => $key]))
            ->assertSessionHas('status', 'Note saved to the customer in Pancake.');

        $this->assertCount(1, $this->notes);
        $this->assertStringContainsString('/customers/cust-77/create_note', $this->notes[0]['url']);
        $this->assertSame(['message' => 'Call after lunch — Regina (CRD)'], $this->notes[0]['data']);
    }

    public function test_create_order_sends_discount_free_shipping_and_the_waybill_note(): void
    {
        $key = $this->saidYes('09170000102');
        $this->regina->forceFill(['pancake_name' => 'CRD REJ'])->save();

        $this->actingAs($this->regina)->post(route('sms-reminders.ready.create', $key), $this->form(['free_shipping' => '1', 'discount' => 90, 'note_print' => 'Fragile']))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, $this->created[0]['shipping_fee']);
        $this->assertSame(90, $this->created[0]['total_discount']);
        $this->assertSame('Fragile', $this->created[0]['note_print']);
        $this->assertSame(1700, $this->created[0]['cod']);
    }

    public function test_create_order_opens_filled_in_from_their_last_pancake_order(): void
    {
        $key = $this->saidYes('09170000102');

        $this->actingAs($this->regina)->get(route('sms-reminders.ready.index', ['phone' => $key, 'order' => 1]))->assertOk()
            ->assertSee('from their order of Jun 21, 2026')
            ->assertSee('Blk 4 Lot 12 Sampaguita St.')
            ->assertSee('Fe, Jamindan, Capiz')
            ->assertViewHas('form', fn (array $form) => $form['items'] === [['product_id' => 'prod-1', 'variation_id' => 'var-1', 'name' => '2 Pterygium Drops', 'product' => 'Pterygium', 'quantity' => 2, 'price' => 895]]
                && $form['shipping_fee'] === 50 && $form['bill_full_name'] === 'Benjamin Tolentino');
        $this->assertSame([], $this->created);
    }

    public function test_the_product_list_shows_each_bundle_by_its_pancake_code_grouped_by_product_and_an_added_one_keeps_it(): void
    {
        $key = $this->saidYes('09170000102');

        $this->actingAs($this->regina)->get(route('sms-reminders.ready.index', ['phone' => $key, 'order' => 1]))->assertOk()
            ->assertSeeInOrder(['<optgroup label="AudiCure">', '2 AudiCure · ₱819', '<optgroup label="Pterygium">',
                '2 Pterygium Drops · ₱799', '3 Pterygium Drops · ₱999', '2 Pterygium + 1 Haplunas Balm · ₱500'], false);

        $this->post(route('sms-reminders.ready.draft', $key), $this->form(['items' => [['variation_id' => 'var-3', 'quantity' => 1]]]))->assertSessionHasNoErrors();

        $this->assertSame([['product_id' => 'prod-1', 'variation_id' => 'var-3', 'name' => '3 Pterygium Drops', 'quantity' => 1, 'price' => 999]], OrderDraft::sole()->data['items']);
    }

    public function test_save_draft_keeps_the_order_without_sending_it(): void
    {
        $key = $this->saidYes('09170000102');

        $this->actingAs($this->regina)->post(route('sms-reminders.ready.draft', $key), $this->form(['items' => [['variation_id' => 'var-1', 'product_id' => 'prod-1', 'name' => 'Pterygium', 'quantity' => 3, 'price' => 895]]]))
            ->assertRedirect()->assertSessionHas('status');

        $draft = OrderDraft::sole();
        $this->assertSame([3, null], [$draft->data['items'][0]['quantity'], $draft->created_in_pancake_at]);
        $this->assertSame([], $this->created);
        $this->get(route('sms-reminders.ready.index'))->assertSee('order draft saved');
    }

    public function test_create_makes_a_new_order_in_pancake_under_her_account_and_tag_and_marks_them_reordered(): void
    {
        $key = $this->saidYes('09170000102');
        $waiting = RestockReminder::create(['phone_key' => $key, 'phone_number' => '09170000102', 'customer_name' => 'Benjamin Tolentino', 'products' => 'Pterygium',
            'customer_type' => 'repeat', 'run_out_on' => '2026-12-08', 'remind_on' => '2026-12-10', 'kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1,
            'user_id' => $this->regina->id, 'status' => RestockReminder::PENDING]);

        $this->actingAs($this->regina)->post(route('sms-reminders.ready.create', $key), $this->form())
            ->assertRedirect()->assertSessionHas('status', 'Order #50001 created in Pancake (New). Benjamin Tolentino is marked reordered.');

        $order = $this->created[0];
        $this->assertSame([0, self::SELLER, [768, 398], 'page-9', 'wh-1', 50, 1840], [$order['status'], $order['assigning_seller_id'], $order['tags'], $order['page_id'], $order['warehouse_id'], $order['shipping_fee'], $order['cod']]);
        $this->assertSame(['63_196', '63_1966640', '63_19666405469'], [$order['shipping_address']['province_id'], $order['shipping_address']['district_id'], $order['shipping_address']['commune_id']]);
        $this->assertSame([['product_id' => 'prod-1', 'variation_id' => 'var-1', 'quantity' => 2, 'assigning_seller_id' => self::SELLER, 'variation_info' => ['retail_price' => 895]]], $order['items']);
        $this->assertSame([-1, 'page-9', 'page-9_conv-1', 'page-9_post-3', 'shop-cust-5'],
            [$order['order_sources'], $order['account'], $order['conversation_id'], $order['post_id'], $order['customer_id']]);
        $this->assertSame('50001', OrderDraft::sole()->pancake_order_id);
        $this->assertSame(RestockReminder::SKIPPED, $waiting->fresh()->status);
        $this->assertNotNull(SmsReply::sole()->handled_at);
        $this->get(route('sms-reminders.ready.index'))->assertViewHas('threads', fn ($threads) => $threads->isEmpty());
    }

    public function test_create_sends_crd_broadcast_when_picked(): void
    {
        $key = $this->saidYes('09170000102');

        $this->actingAs($this->regina)->post(route('sms-reminders.ready.create', $key), $this->form(['crd_tag' => 'broadcast']))->assertSessionHasNoErrors();

        $this->assertSame([768, 397], $this->created[0]['tags']);
    }

    public function test_nothing_is_created_until_the_cra_picks_the_crd_tag_but_the_draft_is_kept(): void
    {
        $key = $this->saidYes('09170000102');

        $this->actingAs($this->regina)->get(route('sms-reminders.ready.index', ['phone' => $key, 'order' => 1]))->assertOk()->assertSee('Pick one before Create order');
        $this->post(route('sms-reminders.ready.create', $key), $this->form(['crd_tag' => null]))
            ->assertSessionHasErrors(['order' => 'Pick the CRD tag (Segmentation or Broadcast). Nothing was created.']);

        $this->assertSame([], $this->created);
        $this->assertNull(OrderDraft::sole()->created_in_pancake_at);
    }

    public function test_an_order_with_no_chat_on_its_page_is_still_created_with_a_warning(): void
    {
        $this->chatId = null;
        $key = $this->saidYes('09170000102');

        $this->actingAs($this->regina)->post(route('sms-reminders.ready.create', $key), $this->form())
            ->assertSessionHas('status', fn (string $status) => str_contains($status, 'Check it in Pancake: it isn\'t linked to a chat'));

        $this->assertArrayNotHasKey('conversation_id', $this->created[0]);
        $this->assertArrayNotHasKey('order_sources', $this->created[0]);
    }

    public function test_an_edited_address_is_sent_without_the_old_location_for_pancake_to_read(): void
    {
        $key = $this->saidYes('09170000102');

        $this->actingAs($this->regina)->post(route('sms-reminders.ready.create', $key), $this->form(['address' => '22 Rizal Ave., Brgy. Poblacion, Roxas City, Capiz']));

        $this->assertSame(['address' => '22 Rizal Ave., Brgy. Poblacion, Roxas City, Capiz', 'country_code' => '63'],
            array_intersect_key($this->created[0]['shipping_address'], array_flip(['address', 'country_code', 'province_id', 'district_id', 'commune_id'])));
    }

    public function test_nothing_is_created_for_a_cra_with_no_pancake_seller_on_record(): void
    {
        $key = $this->saidYes('09170000102', $this->lhea);

        $this->actingAs($this->lhea)->post(route('sms-reminders.ready.create', $key), $this->form())
            ->assertSessionHasErrors(['order' => 'Lhea has no Pancake seller account on record (Pancake name "CRD Lhei"). Nothing was created.']);

        $this->assertSame([], $this->created);
        $this->assertNull(OrderDraft::sole()->created_in_pancake_at);
    }

    public function test_a_cra_cannot_order_for_another_cras_customer(): void
    {
        $key = $this->saidYes('09170000102');

        $this->actingAs($this->lhea)->post(route('sms-reminders.ready.create', $key), $this->form())->assertForbidden();
        $this->actingAs($this->lhea)->post(route('sms-reminders.ready.draft', $key), $this->form())->assertForbidden();

        $this->assertSame([], $this->created);
        $this->assertSame(0, OrderDraft::count());
    }
}
