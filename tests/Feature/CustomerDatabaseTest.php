<?php

namespace Tests\Feature;

use App\Models\CustomerAccount;
use App\Models\CustomerHistory;
use App\Models\CustomerLink;
use App\Models\LogisticsOrder;
use App\Models\PancakeOrder;
use App\Models\Product;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\BuyerTypes;
use App\Services\CustomerDatabase;
use App\Services\LogisticsRetention;
use App\Services\PancakeSync;
use App\Support\CustomerPrivacy;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class CustomerDatabaseTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-10-09 18:00', 'Asia/Manila'));
        // These tests read customers' names and numbers; hiding them is tested on its own.
        Setting::put(CustomerPrivacy::SHOWN_TO_ALL_KEY, '1');
        $this->owner = User::create(['email' => 'kristinelabayan1231@gmail.com', 'role_id' => Role::superAdmin()->id, 'is_active' => true]);
        User::create(['email' => 'anna@gmail.com', 'role_id' => Role::where('slug', Role::CRA)->value('id'), 'is_active' => true, 'pancake_name' => 'Anna Cruz']);
        Product::create(['name' => 'Canpro', 'srp' => 499]);
    }

    /**
     * Ana: FSD order in September, then a CRD-delivered order today (her first by a CRA).
     * Ben: CRD-delivered in September, then today an order sold by CRA Anna Cruz, plus one waiting.
     * Cara: FSD only, today, not in Pancake. Dan: one CRD-delivered order in September.
     * Eve: yesterday, an FSD-listed order sold by a past CRA's CRD account (not a user here).
     */
    private function customers(): void
    {
        $this->delivered('A1', 'fsd', 'Ana Cruz', '09171111111', '2026-09-02', pos: [1000, 3, 'FSD AGENT', [['name' => 'Ginseng Serum', 'qty' => 1]]]);
        $this->delivered('A2', 'crd', 'Ana Cruz', '09171111111', '2026-10-09', pos: [1500, 3, 'SOMEONE ELSE', [['name' => 'CANPRO 60s', 'qty' => 2]]]);
        $this->delivered('B1', 'crd', 'Ben Reyes', '9172222222', '2026-09-10', pos: [800, 3, null, []]);
        $this->delivered('B2', 'fsd', 'Ben Reyes', '9172222222', '2026-10-09', pos: [900, 16, 'ANNA CRUZ', [['name' => 'Canpro', 'qty' => 30]]]);
        PancakeOrder::create(['pancake_order_id' => 'B3', 'ordered_on' => '2026-10-09', 'phone_key' => '9172222222', 'status' => 9, 'total_price' => 500, 'seller_name' => 'ANNA CRUZ']);
        $this->delivered('C1', 'fsd', 'Cara Diaz', '9173333333', '2026-10-09');
        $this->delivered('D1', 'crd', 'Dan Lim', '9174444444', '2026-09-15');
        $this->delivered('E1', 'fsd', 'Eve Santos', '9175555555', '2026-10-08', pos: [700, 3, 'CRD JULY DE LOS SANTOS', []]);
    }

    /**
     * @param  array{0: float, 1: int, 2: ?string, 3: list<array{name: string, qty: int}>}|null  $pos  total, status, seller, items
     */
    private function delivered(string $id, string $team, string $name, string $phone, string $date, ?array $pos = null): void
    {
        $key = substr(preg_replace('/\D/', '', $phone), -10);
        LogisticsOrder::remember([['order_id' => $id, 'team' => $team, 'customer_name' => $name, 'phone_number' => $phone,
            'product' => 'Canpro', 'qty' => null, 'delivered_date' => $date]]);

        if ($pos) {
            PancakeOrder::create(['pancake_order_id' => $id, 'ordered_on' => CarbonImmutable::parse($date)->subDays(3), 'phone_key' => $key,
                'total_price' => $pos[0], 'status' => $pos[1], 'seller_name' => $pos[2], 'items' => $pos[3]]);
        }
    }

    public function test_a_view_not_ready_is_prepared_in_the_background_and_then_opens(): void
    {
        config(['customers.prepare_in_background' => true]);
        Process::fake();

        try {
            $this->actingAs($this->owner)->get('/customers?period=month')->assertOk()->assertSee('Preparing this view');
            Process::assertRan(fn ($process) => str_contains($process->command, 'customers:prepare-view')
                && str_contains($process->command, "'/customers?period=month'") && str_contains($process->command, "'{$this->owner->id}'"));

            // The background run opens the page as the same user, which fills the cache.
            $this->artisan('customers:prepare-view', ['path' => '/customers?period=month', 'user' => $this->owner->id])->assertSuccessful();

            CustomerDatabase::$preparing = false;
            $this->actingAs($this->owner)->get('/customers?period=month')->assertOk()->assertDontSee('Preparing this view')->assertSee('Customer Database');
        } finally {
            CustomerDatabase::$inBackground = false;
            CustomerDatabase::$preparing = false;
        }
    }

    public function test_order_history_hides_product_qty_unless_a_super_admin_turns_it_on_for_the_user(): void
    {
        $this->customers();
        $cra = User::firstWhere('email', 'anna@gmail.com');
        $cra->role->update(['permissions' => ['customers.view']]);

        $this->actingAs($cra)->get(route('customers.show', '9171111111'))->assertOk()
            ->assertSee('CANPRO 60s')->assertDontSee('2 × CANPRO 60s');

        // Only Super Admins open Settings → Product Qty.
        $this->actingAs($cra)->get(route('settings.product-qty.index'))->assertForbidden();
        $this->actingAs($cra)->patch(route('settings.product-qty.update', $cra), ['show_product_qty' => 1])->assertForbidden();

        $this->actingAs($this->owner)->get(route('settings.product-qty.index'))->assertOk()->assertSee('anna@gmail.com');
        $this->actingAs($this->owner)->patch(route('settings.product-qty.update', $cra), ['show_product_qty' => 1])->assertRedirect();

        $this->actingAs($cra->fresh())->get(route('customers.show', '9171111111'))->assertSee('2 × CANPRO 60s');
        $this->actingAs($this->owner)->get(route('customers.show', '9171111111'))->assertDontSee('2 × CANPRO 60s');
    }

    public function test_customers_with_the_same_name_can_be_merged_into_one_row_and_separated_again(): void
    {
        // Rose Ramirez on two numbers: CRD-delivered on each, so together she is a Repeat Customer.
        $this->delivered('R1', 'crd', 'Rose Ramirez', '09543081031', '2026-09-20', pos: [1000, 3, null, []]);
        $this->delivered('R2', 'crd', 'Rose Ramirez', '09453173793', '2026-10-09', pos: [500, 3, null, []]);
        // A generic name is never suggested.
        $this->delivered('F1', 'fsd', 'Facebook User', '9170000001', '2026-10-09');
        $this->delivered('F2', 'fsd', 'Facebook User', '9170000002', '2026-10-09');

        $this->actingAs($this->owner)->get(route('customers.index'))->assertOk()
            ->assertViewHas('counts', fn ($counts) => $counts['all'] === 4)
            ->assertSeeInOrder(['Rose Ramirez', 'Possible match', '09543081031', 'Rose Ramirez', 'Possible match', '09453173793'])
            ->assertViewHas('customers', fn ($page) => collect($page->items())->where('customer_name', 'Facebook User')->sum('possible_matches') === 0);

        $this->actingAs($this->owner)->get(route('customers.show', '9543081031'))->assertOk()
            ->assertSeeInOrder(['Possibly the same customer', '09453173793', '1 delivery', 'Same customer']);

        // Show → Possible match lists only the two Roses (not the generic names).
        $this->actingAs($this->owner)->get(route('customers.index', ['segment' => 'possible_match']))->assertOk()
            ->assertSee('Possible match')
            ->assertViewHas('customers', fn ($page) => $page->total() === 2 && collect($page->items())->pluck('customer_name')->unique()->all() === ['Rose Ramirez']);

        // Only users allowed to merge can.
        $cra = User::firstWhere('email', 'anna@gmail.com');
        $cra->role->update(['permissions' => ['customers.view']]);
        $this->actingAs($cra)->post(route('customers.merge', '9543081031'), ['other' => '9453173793'])->assertForbidden();

        $this->actingAs($this->owner)->from(route('customers.index'))->post(route('customers.merge', '9543081031'), ['other' => '9453173793'])
            ->assertRedirect(route('customers.index'));

        // One row, both numbers, orders combined: 2 deliveries, ₱1,500, two CRA-handled orders → Repeat Customer.
        $this->actingAs($this->owner)->get(route('customers.index'))
            ->assertViewHas('counts', fn ($counts) => $counts['all'] === 3 && $counts['repeat'] === 1)
            ->assertSeeInOrder(['Rose Ramirez', 'Repeat Customer', '09543081031 / 09453173793', '2', '₱1,500.00'])
            ->assertViewHas('customers', fn ($page) => collect($page->items())->sum('possible_matches') === 0);
        // Merged: nobody left with a possible match.
        $this->actingAs($this->owner)->get(route('customers.index', ['segment' => 'possible_match']))
            ->assertViewHas('customers', fn ($page) => $page->total() === 0);
        // Found by either number, still whole; the second number opens the same customer.
        $this->actingAs($this->owner)->get(route('customers.index', ['search' => '0945317']))
            ->assertSee('09543081031 / 09453173793')->assertSee('₱1,500.00');
        $this->actingAs($this->owner)->get(route('customers.show', '9453173793'))->assertOk()
            ->assertSeeInOrder(['Rose Ramirez', '09543081031 / 09453173793', 'Contact numbers', '09543081031', 'main', '09453173793', 'Separate']);

        $this->actingAs($this->owner)->from(route('customers.index'))->delete(route('customers.separate', '9453173793'))
            ->assertRedirect(route('customers.index'));
        $this->actingAs($this->owner)->get(route('customers.index'))
            ->assertViewHas('counts', fn ($counts) => $counts['all'] === 4)
            ->assertSeeInOrder(['Rose Ramirez', 'Possible match', '09543081031', 'Rose Ramirez', 'Possible match', '09453173793']);
    }

    public function test_a_user_without_the_permission_is_refused(): void
    {
        $user = User::create(['email' => 'u@gmail.com', 'role_id' => Role::defaultUser()->id, 'is_active' => true]);

        $this->actingAs($user)->get(route('customers.index'))->assertForbidden();
        $this->actingAs($user)->get(route('customers.show', '9171111111'))->assertForbidden();
    }

    public function test_reading_logistics_saves_every_fsd_and_crd_delivered_order(): void
    {
        config(['services.shecom.key' => 'test-key']);
        Http::fake(['*retention-stockout*' => Http::response([
            'stock_outs' => [['order_id' => '1', 'customer_name' => 'Ana', 'phone_number' => '9171111111', 'product_name' => 'Canpro', 'qty' => 2, 'delivered_date' => '2026-10-01']],
            'repeat_detail' => [
                ['order_id' => '1', 'customer_name' => 'Ana', 'phone_number' => '9171111111', 'product' => 'Canpro', 'delivered_date' => '2026-10-01'],
                ['order_id' => '2', 'customer_name' => 'Ben', 'phone_number' => '09172222222', 'product' => 'Sinuxyl', 'delivered_date' => '2026-10-02'],
            ],
            'retention_detail' => [
                ['order_id' => '3', 'customer_name' => 'Cara', 'phone_number' => '+63 917 333 3333', 'product' => 'Pterygium', 'delivered_date' => '2026-10-03'],
                // Before customers.delivered_from (Jan 1): not kept.
                ['order_id' => '4', 'customer_name' => 'Dan', 'phone_number' => '9174444444', 'product' => 'Pterygium', 'delivered_date' => '2025-12-31'],
            ],
        ])]);

        app(LogisticsRetention::class)->refresh();

        $this->assertSame(
            [['1', 'crd', 2, '9171111111'], ['2', 'crd', null, '9172222222'], ['3', 'fsd', null, '9173333333']],
            LogisticsOrder::orderBy('order_id')->get()->map(fn ($o) => [$o->order_id, $o->team, $o->qty, $o->phone_key])->all(),
        );
    }

    public function test_list_shows_purchases_and_total_spent_with_crd_lead_counts_over_all_time(): void
    {
        $this->customers();

        $this->actingAs($this->owner)->get(route('customers.index'))
            ->assertOk()
            // Sorted by total spent, CRA-handled orders only: Ben ₱1,700, Ana ₱1,500 (her ₱1,000 FSD agent order doesn't count).
            ->assertSeeInOrder(['Ben Reyes', 'Repeat Customer', '₱1,700.00', 'Ana Cruz', 'Retained', '09171111111', '₱1,500.00'])
            ->assertSee('Cara Diaz')->assertSee('Dan Lim')
            ->assertViewHas('counts', ['all' => 5, 'crd' => 4, 'retained' => 3, 'repeat' => 1]);
    }

    public function test_buyer_type_comes_from_the_latest_tagged_order_of_any_of_the_customers_numbers(): void
    {
        [$reseller, $personal] = [config('customers.buyer_type_tags.reseller'), config('customers.buyer_type_tags.personal')];
        $tag = fn (string $order, string $key, string $day, array $tags) => PancakeOrder::create(['pancake_order_id' => $order, 'ordered_on' => $day, 'phone_key' => $key, 'tags' => $tags]);

        // Rose on two merged numbers: personal use first, then an order with both tags, which counts as reseller.
        CustomerLink::create(['phone_key' => '9452222222', 'primary_phone_key' => '9451111111']);
        $tag('R1', '9451111111', '2026-09-01', [$personal]);
        $tag('R2', '9452222222', '2026-10-01', [$personal, $reseller]);
        // Sam was a reseller, then bought for himself.
        $tag('S1', '9453333333', '2026-09-01', [$reseller]);
        $tag('S2', '9453333333', '2026-10-01', [$personal, 397]);
        $tag('S3', '9453333333', '2026-10-05', [397]);
        // Set by hand before the tags: kept until an order is tagged, which then wins.
        CustomerAccount::create(['phone_key' => '9454444444', 'buyer_type' => BuyerTypes::RESELLER]);
        CustomerAccount::create(['phone_key' => '9455555555', 'buyer_type' => BuyerTypes::RESELLER]);
        $tag('T1', '9455555555', '2026-10-01', [$personal]);

        $this->assertSame(
            ['9451111111' => 'reseller', '9452222222' => 'reseller', '9453333333' => 'personal', '9454444444' => 'reseller', '9455555555' => 'personal'],
            app(BuyerTypes::class)->forNumbers(['9451111111', '9452222222', '9453333333', '9454444444', '9455555555', '9456666666']),
        );
    }

    public function test_the_list_shows_and_filters_by_buyer_type(): void
    {
        $this->customers();
        // Ben: personal use in September, reseller today. Ana: personal use. Dan: set to reseller by hand. Cara and Eve: untagged.
        PancakeOrder::firstWhere('pancake_order_id', 'B1')->update(['tags' => [config('customers.buyer_type_tags.personal')]]);
        PancakeOrder::firstWhere('pancake_order_id', 'B2')->update(['tags' => [config('customers.buyer_type_tags.reseller')]]);
        PancakeOrder::firstWhere('pancake_order_id', 'A2')->update(['tags' => [config('customers.buyer_type_tags.personal')]]);
        CustomerAccount::create(['phone_key' => '9174444444', 'buyer_type' => BuyerTypes::RESELLER]);
        $names = fn (string $buyer) => collect($this->actingAs($this->owner)->get(route('customers.index', ['buyer' => $buyer]))->assertOk()
            ->viewData('customers')->items())->pluck('customer_name')->sort()->values()->all();

        $this->actingAs($this->owner)->get(route('customers.index'))->assertOk()
            ->assertViewHas('buyerTypes', ['9172222222' => 'reseller', '9171111111' => 'personal', '9174444444' => 'reseller'])
            ->assertSeeInOrder(['Ben Reyes', 'RESELLER', 'Ana Cruz', 'PERSONAL USE']);

        $this->assertSame(['Ben Reyes', 'Dan Lim'], $names('reseller'));
        $this->assertSame(['Ana Cruz'], $names('personal'));
        $this->assertSame(['Cara Diaz', 'Eve Santos'], $names('none'));
        $this->actingAs($this->owner)->get(route('customers.index', ['buyer' => 'none']))->assertViewHas('customers', fn ($page) => $page->total() === 2);
        $this->actingAs($this->owner)->get(route('customers.index', ['buyer' => 'wholesale']))->assertSessionHasErrors('buyer');
    }

    public function test_pages_and_counts_are_kept_for_a_few_minutes_and_cleared_by_an_account_change(): void
    {
        // Serialize like the real (database) cache, which doesn't unserialize objects.
        config(['cache.stores.array.serialize' => true]);
        Cache::forgetDriver('array');
        $this->customers();
        foreach ([1, 2] as $visit) {
            $this->actingAs($this->owner)->get(route('customers.index', ['segment' => 'repeat']))->assertOk()
                ->assertViewHas('customers', fn ($page) => $page->total() === 1 && $page->first()->customer_name === 'Ben Reyes');
        }

        // A new delivery doesn't show until the cache lapses or is cleared.
        $this->delivered('F1', 'crd', 'Fay Cruz', '9176666666', '2026-10-09');
        $this->actingAs($this->owner)->get(route('customers.index'))->assertViewHas('counts', fn ($counts) => $counts['all'] === 5);

        $this->actingAs($this->owner)->put(route('settings.pancake-accounts.update'), ['accounts' => config('customers.crd_accounts')]);
        $this->actingAs($this->owner)->get(route('customers.index'))
            ->assertViewHas('counts', fn ($counts) => $counts['all'] === 6)
            ->assertViewHas('customers', fn ($page) => $page->total() === 6);
    }

    public function test_today_retained_is_a_first_cra_order_and_repeat_has_an_earlier_one(): void
    {
        $this->customers();

        $response = $this->actingAs($this->owner)->get(route('customers.index', ['period' => 'today']));
        $response->assertViewHas('counts', ['all' => 3, 'crd' => 2, 'retained' => 1, 'repeat' => 1]);

        $this->actingAs($this->owner)->get(route('customers.index', ['period' => 'today', 'segment' => 'retained']))
            ->assertSee('Ana Cruz')->assertDontSee('Ben Reyes')->assertDontSee('Dan Lim');
        $this->actingAs($this->owner)->get(route('customers.index', ['period' => 'today', 'segment' => 'repeat']))
            ->assertSee('Ben Reyes')->assertDontSee('Ana Cruz');
        $this->actingAs($this->owner)->get(route('customers.index', ['period' => 'today', 'segment' => 'fsd']))
            ->assertSee('Cara Diaz')->assertDontSee('Ana Cruz')->assertDontSee('Ben Reyes');
    }

    public function test_search_finds_a_customer_by_any_number_format_and_keeps_their_full_totals(): void
    {
        $this->customers();

        $this->actingAs($this->owner)->get(route('customers.index', ['search' => '+63 917 222']))
            ->assertSee('Ben Reyes')->assertSee('₱1,700.00')->assertDontSee('Ana Cruz');

        // Names match whatever the case.
        $this->actingAs($this->owner)->get(route('customers.index', ['search' => 'eve sant']))
            ->assertSee('Eve Santos')->assertDontSee('Ben Reyes');
    }

    public function test_profile_breaks_orders_down_by_status_and_marks_reached_cltv(): void
    {
        $this->customers();

        $this->actingAs($this->owner)->get(route('customers.show', '9172222222'))
            ->assertOk()
            ->assertSeeInOrder(['Ben Reyes', 'Repeat Customer'])
            ->assertSeeInOrder(['Waiting for pickup', '1', '₱500.00', 'Delivered', '1', '₱800.00', 'Payment collected', '1', '₱900.00'])
            // Spend is the order amount, not qty × SRP: "30 × Canpro" for ₱900 is ₱900 toward the ₱14,970 CLTV (₱499 × 30).
            ->assertSeeInOrder(['Canpro', '30', '₱900.00', '₱14,970.00', '₱14,070.00 to go'])
            ->assertDontSee('Reached CLTV');

        // A mixed order is split by qty: ₱28,140 for 2 Canpro + 2 Serum gives Canpro ₱14,070, reaching ₱14,970 in all.
        $this->delivered('B4', 'crd', 'Ben Reyes', '9172222222', '2026-10-09', pos: [28140, 3, null, [['name' => 'Canpro', 'qty' => 2], ['name' => 'Ginseng Serum', 'qty' => 2]]]);
        $this->actingAs($this->owner)->get(route('customers.show', '9172222222'))
            ->assertSeeInOrder(['Ben Reyes', 'VIP', 'Canpro', 'Product CLTV per product', 'Canpro', '32', '₱14,970.00', '₱14,970.00', 'Reached CLTV'])
            // A ₱20,000+ order is highlighted and bold; the others aren't.
            ->assertSeeInOrder(['bg-[#fff4d6] font-semibold', 'B4', 'font-bold text-[#6e5214]', '₱28,140.00'], false)
            ->assertSeeInOrder(['B2', '<td class="py-2 pr-3 pl-3 text-right tabular-nums">₱900.00'], false);

        $this->actingAs($this->owner)->get(route('customers.show', '9171111111'))
            ->assertSeeInOrder(['Canpro', '2', '₱1,500.00', '₱14,970.00', '₱13,470.00 to go'])
            ->assertDontSee('Reached CLTV')->assertDontSee('>VIP<', false);
    }

    public function test_profile_counts_logistics_orders_missing_from_pancake_as_delivered_without_amount(): void
    {
        $this->customers();

        $this->actingAs($this->owner)->get(route('customers.show', '9173333333'))
            ->assertOk()
            ->assertSeeInOrder(['Cara Diaz', 'FSD only', 'Delivered', '1 not in Pancake yet']);

        $this->actingAs($this->owner)->get(route('customers.show', '9999999999'))->assertNotFound();
    }

    public function test_pos_orders_are_saved_with_their_items(): void
    {
        config(['services.pancake.key' => 'pos-key', 'services.pancake.shop_id' => '1']);
        Http::fake(['*' => Http::response(['success' => true, 'total_pages' => 1, 'data' => [[
            'display_id' => 501, 'inserted_at' => '2026-10-08T02:00:00', 'status' => 3, 'total_price' => 998, 'bill_phone_number' => '09171111111',
            'items' => [['quantity' => 2, 'variation_info' => ['name' => 'CANPRO 60s', 'retail_price' => 499, 'images' => ['…']]]],
        ]]])]);

        $this->assertSame(1, app(PancakeSync::class)->syncOrders(CarbonImmutable::parse('2026-10-08')));
        // The item's price is kept; the rest of the product record (images…) isn't.
        $this->assertSame([['name' => 'CANPRO 60s', 'qty' => 2, 'price' => 499]], PancakeOrder::firstWhere('pancake_order_id', '501')->items);
    }

    public function test_date_range_counts_crd_accounts_from_the_list_as_handled_by_a_cra(): void
    {
        $this->customers();

        // Oct 8 only: Eve, whose order was sold by a past CRA's CRD account.
        $this->actingAs($this->owner)->get(route('customers.index', ['from' => '2026-10-08', 'to' => '2026-10-08']))
            ->assertOk()
            ->assertSee('Oct 8, 2026')
            ->assertSeeInOrder(['Eve Santos', 'Retained'])
            ->assertDontSee('Ana Cruz')
            ->assertViewHas('counts', ['all' => 1, 'crd' => 1, 'retained' => 1, 'repeat' => 0]);

        $this->actingAs($this->owner)->get(route('customers.index', ['from' => '2026-10-09', 'to' => '2026-10-08']))
            ->assertSessionHasErrors(['to' => 'The "to" date must be on or after the "from" date.']);
    }

    public function test_opening_a_customer_fetches_delivered_orders_pancake_has_not_backfilled(): void
    {
        config(['services.pancake.key' => 'pos-key', 'services.pancake.shop_id' => '1']);
        Http::fake(fn (Request $request) => Http::response(['success' => true, 'total_pages' => 1, 'data' => str_contains($request->url(), 'search=C1&')
            ? [['display_id' => 'C1', 'inserted_at' => '2026-10-06T02:00:00', 'status' => 3, 'total_price' => 650, 'bill_phone_number' => '9173333333',
                'items' => [['quantity' => 1, 'variation_info' => ['name' => 'Canpro']]]]]
            : []]));
        $this->customers();

        $this->actingAs($this->owner)->get(route('customers.show', '9173333333'))
            ->assertOk()
            ->assertSeeInOrder(['Delivered', '₱650.00'])
            ->assertDontSee('not in Pancake yet');
    }

    public function test_a_failed_history_lookup_waits_while_the_others_are_saved(): void
    {
        config(['services.pancake.key' => 'pos-key', 'services.pancake.shop_id' => '1']);
        Http::fake(fn (Request $request) => str_contains($request->url(), 'search=9174444444&')
            ? Http::response('Too many requests', 429)
            : Http::response(['success' => true, 'total_pages' => 1, 'data' => []]));
        $this->customers();

        // Dan's lookup fails: the other three are saved, and Dan waits instead of being retried first every run.
        $this->artisan('customers:check-history')->expectsOutputToContain('3 of 4 CRD customers done')->assertSuccessful();
        $this->artisan('customers:check-history')->expectsOutputToContain('to check right now')->assertSuccessful();

        $this->travel(7)->hours();
        $this->artisan('customers:check-history')->expectsOutputToContain('Checked 0 of 1 customers')->assertSuccessful();
    }

    public function test_crd_orders_before_the_first_day_found_in_pancake_make_a_customer_repeat(): void
    {
        config(['services.pancake.key' => 'pos-key', 'services.pancake.shop_id' => '1']);
        $order = fn (string $at, int $status, string $seller, string $phone = '09174444444') => [
            'display_id' => uniqid(), 'inserted_at' => $at, 'status' => $status, 'bill_phone_number' => $phone, 'assigning_seller' => ['name' => $seller],
        ];
        Http::fake(fn (Request $request) => Http::response(['success' => true, 'total_pages' => 1, 'data' => str_contains($request->url(), 'search=9174444444&') ? [
            $order('2025-11-24T03:48:41', 3, 'CRD Rej Vergara'),        // counts: delivered, CRD account, before Jan 1
            $order('2025-12-01T03:00:00', 6, 'CRD Rej Vergara'),        // canceled
            $order('2025-10-01T03:00:00', 3, 'Angel Mirador'),          // not a CRA
            $order('2026-02-01T03:00:00', 3, 'CRD Lhei'),               // not before Jan 1
            $order('2025-09-01T03:00:00', 3, 'CRD Lhei', '09990000000'), // another customer (number in a note)
        ] : []]));
        $this->customers();

        // Dan has one CRA-handled delivery this year: Retained until his history is checked.
        $this->actingAs($this->owner)->get(route('customers.index'))
            ->assertViewHas('counts', ['all' => 5, 'crd' => 4, 'retained' => 3, 'repeat' => 1])
            ->assertSee('0 of 4');

        $this->artisan('customers:check-history')->expectsOutputToContain('4 of 4 CRD customers done')->assertSuccessful();
        $this->artisan('customers:check-history')->expectsOutputToContain('to check right now')->assertSuccessful();
        Cache::flush();
        // Each earlier CRA order is kept with when, amount and seller (for the High AOV first-reorder rule).
        $this->assertSame([['at' => '2025-11-24 03:48:41', 'amount' => 0, 'seller' => 'CRD REJ VERGARA']],
            CustomerHistory::firstWhere('phone_key', '9174444444')->prior_cra_sales);

        // A history saved before those were kept is looked up again.
        CustomerHistory::where('phone_key', '9174444444')->update(['prior_cra_sales' => null]);
        $this->artisan('customers:check-history')->expectsOutputToContain('Checked 1 of 1 customers')->assertSuccessful();

        $this->actingAs($this->owner)->get(route('customers.index'))
            ->assertViewHas('counts', ['all' => 5, 'crd' => 4, 'retained' => 2, 'repeat' => 2])
            ->assertDontSee('Checking CRD customers');
        $this->actingAs($this->owner)->get(route('customers.show', '9174444444'))
            ->assertSeeInOrder(['Dan Lim', 'Repeat Customer', 'CRD customer since Nov 24, 2025', 'Before Jan 1, 2026:', '1 CRA-handled order', 'last Nov 24, 2025']);
        // Without earlier CRA orders it's their first CRA-handled delivery; an FSD-only customer isn't one yet.
        $this->get(route('customers.show', '9172222222'))->assertSee('CRD customer since Sep 7, 2026');
        $this->get(route('customers.show', '9173333333'))->assertSee('Not a CRD customer yet');
    }

    public function test_the_warm_up_saves_the_default_customers_tab_so_it_opens_from_the_cache(): void
    {
        $this->delivered('W1', 'crd', 'Wena Cruz', '9170000003', '2026-10-01', pos: [1500, 3, null, []]);

        $this->artisan('customers:warm-cache')->expectsOutputToContain('cache ready')->assertSuccessful();

        // A delivery recorded after the warm-up shows once the cache is worked out again, not before.
        $this->delivered('W2', 'crd', 'Xavi Lim', '9170000004', '2026-10-02', pos: [800, 3, null, []]);
        $this->actingAs($this->owner)->get(route('customers.index'))->assertOk()
            ->assertViewHas('counts', fn ($counts) => $counts['all'] === 1)
            ->assertSee('Wena Cruz')->assertDontSee('Xavi Lim');

        // The Possible match page is ready too: a second Wena after the warm-up waits for the next one.
        $this->delivered('W3', 'crd', 'Wena Cruz', '9170000005', '2026-10-03', pos: [900, 3, null, []]);
        $this->get(route('customers.index', ['segment' => 'possible_match']))->assertViewHas('customers', fn ($page) => $page->total() === 0);

        $this->artisan('customers:warm-cache')->assertSuccessful();
        $this->get(route('customers.index'))->assertViewHas('counts', fn ($counts) => $counts['all'] === 3)->assertSee('Xavi Lim');
        $this->get(route('customers.index', ['segment' => 'possible_match', 'search' => '']))->assertViewHas('customers', fn ($page) => $page->total() === 2);
    }

    public function test_the_warm_up_skips_working_it_out_again_until_an_order_changes(): void
    {
        $this->delivered('W1', 'crd', 'Wena Cruz', '9170000003', '2026-10-01', pos: [1500, 3, null, []]);
        $this->artisan('customers:warm-cache')->expectsOutputToContain('cache ready')->assertSuccessful();

        $this->travel(2)->minutes();
        $this->artisan('customers:warm-cache')->expectsOutputToContain('nothing changed')->assertSuccessful();

        // A changed Pancake order (its status) is worked out at the next run, as before.
        $this->travel(2)->minutes();
        PancakeOrder::firstWhere('pancake_order_id', 'W1')->update(['status' => 4]);
        $this->artisan('customers:warm-cache')->expectsOutputToContain('cache ready')->assertSuccessful();
        $this->actingAs($this->owner)->get(route('customers.index'))->assertOk()->assertViewHas('counts', fn ($counts) => $counts['all'] === 1);
    }

    public function test_the_warm_up_works_it_out_again_after_six_minutes_even_with_nothing_changed(): void
    {
        $this->delivered('W1', 'crd', 'Wena Cruz', '9170000003', '2026-10-01', pos: [1500, 3, null, []]);
        $this->artisan('customers:warm-cache')->expectsOutputToContain('cache ready')->assertSuccessful();

        $this->travel(6)->minutes();

        $this->artisan('customers:warm-cache')->expectsOutputToContain('cache ready')->assertSuccessful();
    }
}
