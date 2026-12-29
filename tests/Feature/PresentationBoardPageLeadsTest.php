<?php

namespace Tests\Feature;

use App\Models\ExclusiveListLead;
use App\Models\ExclusivePageLead;
use App\Models\Lead;
use App\Models\OrderDraft;
use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SmsReply;
use App\Models\User;
use App\Services\PresentationBoard;
use App\Services\PresentationBoardPageLeads;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PresentationBoardPageLeadsTest extends TestCase
{
    use RefreshDatabase;

    private const PAGE = '111';

    private const OTHER_PAGE = '222';

    private User $supervisor;

    private User $regina;

    private User $lhea;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-28 10:00', 'Asia/Manila'));
        config(['exclusive_leads.page_leads.pages' => [self::PAGE => 'Clear Eye Sight', self::OTHER_PAGE => 'Clear Sight Eye Relief PH']]);
        $craRole = Role::firstWhere('slug', Role::CRA)->id;
        $this->supervisor = User::create(['email' => 'sup@example.com', 'role_id' => Role::firstWhere('slug', Role::CRA_SUPERVISOR)->id, 'is_active' => true]);
        $this->regina = User::create(['email' => 'regina@example.com', 'display_name' => 'Regina', 'pancake_name' => 'CRD REJ', 'role_id' => $craRole, 'is_active' => true]);
        $this->lhea = User::create(['email' => 'lhea@example.com', 'display_name' => 'Lhea', 'pancake_name' => 'CRD LHEI', 'role_id' => $craRole, 'is_active' => true]);
        Setting::put('customers.crd_accounts', json_encode(['CRD REJ', 'CRD LHEI']));
    }

    /**
     * A lead of $page set aside for $cra on Dec 3.
     */
    private function pageLead(string $phone, User $cra, string $page = self::PAGE): Lead
    {
        $lead = Lead::create(['order_id' => 'L'.++$this->seq, 'customer_name' => 'Juan', 'phone_number' => '0'.$phone, 'product_name' => 'Clear Sight',
            'qty' => 1, 'delivered_date' => $page === self::PAGE ? '2025-04-10' : '2025-09-10', 'consumption_days' => 30, 'est_out_of_stock_date' => '2025-05-10',
            'lead_type' => Lead::TYPE_FSD, 'listed_on' => '2025-05-10']);
        $split = ExclusivePageLead::create(['lead_id' => $lead->id, 'user_id' => $cra->id, 'page_id' => $page]);
        $split->forceFill(['created_at' => CarbonImmutable::parse('2026-12-03 01:00', 'Asia/Manila')->utc()])->save();

        return $lead;
    }

    private function text(string $phone, string $at): RestockReminder
    {
        $sentAt = CarbonImmutable::parse($at, 'Asia/Manila');

        return RestockReminder::create(['phone_key' => $phone, 'phone_number' => '0'.$phone, 'customer_name' => 'Juan', 'products' => 'Clear Sight', 'customer_type' => 'Exclusive',
            'run_out_on' => $sentAt->toDateString(), 'remind_on' => $sentAt->toDateString(), 'user_id' => $this->regina->id, 'status' => RestockReminder::SENT,
            'kind' => RestockReminder::REMINDER, 'follow_up_number' => 0, 'sent_at' => $sentAt->utc()]);
    }

    private function order(string $phone, string $at, float $amount, string $seller, int $status = 3): PancakeOrder
    {
        $orderedAt = CarbonImmutable::parse($at, 'Asia/Manila');

        return PancakeOrder::create(['pancake_order_id' => 'P'.++$this->seq, 'phone_key' => $phone, 'phone_number' => '0'.$phone, 'customer_name' => 'Juan', 'seller_name' => $seller,
            'ordered_at' => $orderedAt->utc(), 'ordered_on' => $orderedAt->toDateString(), 'status' => $status, 'status_name' => 'delivered', 'items_total' => $amount, 'total_price' => $amount,
            'items' => [['name' => 'Clear Sight', 'quantity' => 1]]]);
    }

    public function test_each_lead_is_followed_from_set_aside_to_bought_again(): void
    {
        // Listed and texted after the split, replied, then bought through a CRA: made on the site, so confirmed from the text.
        $sold = $this->pageLead('9170000001', $this->regina);
        ExclusiveListLead::create(['user_id' => $this->regina->id, 'list_date' => '2026-11-04', 'lead_id' => $sold->id, 'source' => 'page']);
        $text = $this->text('9170000001', '2026-12-05 09:00');
        SmsReply::create(['user_id' => $this->regina->id, 'restock_reminder_id' => $text->id, 'phone_key' => '9170000001', 'phone_number' => '09170000001',
            'body' => 'Yes', 'kind' => SmsReply::YES, 'received_at' => CarbonImmutable::parse('2026-12-05 10:00', 'Asia/Manila')->utc()]);
        $made = $this->order('9170000001', '2026-12-06 09:00', 1000, 'CRD REJ');
        OrderDraft::create(['pancake_order_id' => $made->pancake_order_id, 'phone_key' => '9170000001', 'user_id' => $this->regina->id, 'data' => []]);
        // Catered on her list without a text.
        $catered = $this->pageLead('9170000002', $this->regina);
        $catered->forceFill(['processed_at' => now()])->save();
        ExclusiveListLead::create(['user_id' => $this->regina->id, 'list_date' => '2026-11-04', 'lead_id' => $catered->id, 'source' => 'page']);
        // Texted only before the split, bought from another seller, and a canceled CRA order: not reached, bought on their own.
        $this->pageLead('9170000003', $this->regina);
        $this->text('9170000003', '2026-11-20 09:00');
        $this->order('9170000003', '2026-12-10 09:00', 800, 'KIM GAN');
        $this->order('9170000003', '2026-12-11 09:00', 800, 'CRD REJ', PancakeOrder::CANCELED);
        // Bought before the split: not counted.
        $this->pageLead('9170000004', $this->lhea, self::OTHER_PAGE);
        $this->order('9170000004', '2026-11-01 09:00', 500, 'CRD LHEI');

        $built = app(PresentationBoardPageLeads::class)->build();

        $page = collect($built['pages'])->firstWhere('id', self::PAGE);
        $this->assertSame(['set_aside' => 3, 'listed' => 2, 'reached' => 2, 'replied' => 1, 'via_cra' => 1, 'via_cra_sales' => 1000.0, 'from_texts' => 1, 'from_texts_sales' => 1000.0, 'own' => 1, 'untouched' => 1],
            array_intersect_key($page, $built['totals']));
        $this->assertSame(['2025-04-10', '2025-04-10', '2026-12-03'], [$page['from'], $page['to'], $page['split_on']]);
        $this->assertSame(['set_aside' => 4, 'listed' => 2, 'reached' => 2, 'via_cra' => 1, 'own' => 1, 'untouched' => 2],
            array_intersect_key($built['totals'], array_flip(['set_aside', 'listed', 'reached', 'via_cra', 'own', 'untouched'])));
        $this->assertSame([['Regina', 3, 2], ['Lhea', 1, 0]], array_map(fn (array $cra) => [$cra['name'], $cra['set_aside'], $cra['reached']], $built['cras']));
    }

    public function test_buddy_split_leads_and_pages_no_longer_set_up_are_left_out(): void
    {
        $this->pageLead('9170000001', $this->regina);
        $this->pageLead('9170000002', $this->regina, 'buddy:FRANCIS GONZALES');
        $this->pageLead('9170000003', $this->regina, '999');

        $built = app(PresentationBoardPageLeads::class)->build();

        $this->assertSame([self::PAGE], array_column($built['pages'], 'id'));
        $this->assertSame(1, $built['totals']['set_aside']);
    }

    public function test_the_board_lists_the_pages_after_the_refresh(): void
    {
        $listed = $this->pageLead('9170000001', $this->regina);
        ExclusiveListLead::create(['user_id' => $this->regina->id, 'list_date' => '2026-11-04', 'lead_id' => $listed->id, 'source' => 'page']);
        $this->pageLead('9170000002', $this->lhea, self::OTHER_PAGE);
        app(PresentationBoard::class)->refresh();

        $this->actingAs($this->supervisor)->get(route('presentation-board.index'))->assertOk()->assertDontSee('Leads from unpublished pages');
        $this->artisan('presentation-board:refresh-texting')->assertSuccessful();

        $this->get(route('presentation-board.index'))->assertOk()
            ->assertSee('Leads from unpublished pages')
            ->assertSeeInOrder(['Clear Eye Sight', 'Clear Sight Eye Relief PH', 'Waiting its turn: newer leads go first']);
    }
}
