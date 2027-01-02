<?php

namespace Tests\Feature;

use App\Models\PancakeInboxChat;
use App\Models\PancakeOrder;
use App\Models\PancakePage;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pancake Chats → Inbox: the list keeps only chats with a phone number that has a delivered order, syncs once for
 * everyone at most every 25 seconds, and reads a chat's messages from Pancake when it is opened.
 */
class PancakeInboxTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private PancakePage $page;

    /** @var list<array<string, mixed>> query strings sent to Pancake's conversations endpoint */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2027-01-02 10:00', 'Asia/Manila'));
        config(['services.pancake.chat_url' => 'https://pages.test/api']);
        $this->supervisor = $this->user('Joanne', Role::CRA_SUPERVISOR);
        $this->page = PancakePage::create(['name' => 'Clear Sight', 'page_id' => '111', 'access_token' => 'token-111', 'is_active' => true]);
        PancakeOrder::create(['pancake_order_id' => '1400001', 'ordered_on' => '2026-11-01', 'phone_key' => '9171112222', 'status' => PancakeOrder::DELIVERED, 'total_price' => 999]);
        PancakeOrder::create(['pancake_order_id' => '1400002', 'ordered_on' => '2026-11-01', 'phone_key' => '9173334444', 'status' => PancakeOrder::CANCELED, 'total_price' => 999]);
    }

    private function user(string $name, string $role): User
    {
        return User::create(['email' => strtolower($name).'@example.com', 'display_name' => $name, 'role_id' => Role::firstWhere('slug', $role)->id, 'is_active' => true]);
    }

    private function fakeConversations(): void
    {
        Http::fake(function (Request $request) {
            if (str_contains($request->url(), '/pages/222/')) {
                return Http::response(['success' => false, 'error_code' => 105, 'message' => 'access_token renewed please use new access_token']);
            }

            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $this->asked[] = $query;

            return Http::response(['success' => true, 'conversations' => [
                $this->conversation('c-delivered', 'Maria Santos', ['09171112222'], 'Magkano po?', seen: false),
                $this->conversation('c-canceled', 'Pedro Cruz', ['09173334444'], 'Hello'),
                $this->conversation('c-no-phone', 'Ana Reyes', [], 'Hi'),
            ]]);
        });
    }

    /**
     * @param  list<string>  $phones
     * @return array<string, mixed>
     */
    private function conversation(string $id, string $name, array $phones, string $snippet, bool $seen = true): array
    {
        return [
            'id' => $id, 'from' => ['id' => "psid-{$id}", 'name' => $name], 'snippet' => $snippet, 'seen' => $seen,
            'updated_at' => '2027-01-02T01:55:00', 'has_phone' => $phones !== [],
            'recent_phone_numbers' => array_map(fn (string $phone) => ['phone_number' => $phone], $phones),
            'last_sent_by' => ['id' => "psid-{$id}", 'name' => $name], 'tags' => [['id' => 3, 'text' => 'order']],
        ];
    }

    public function test_only_people_with_the_permission_open_the_inbox(): void
    {
        $this->actingAs($this->user('Regina', Role::CRA))->get(route('pancake-chats.index'))->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('pancake-chats.index'))->assertOk()->assertSee('Pancake Chats');
    }

    public function test_sync_keeps_only_chats_with_a_phone_number_that_has_a_delivered_order(): void
    {
        PancakePage::create(['name' => 'Old Token Page', 'page_id' => '222', 'access_token' => 'old', 'is_active' => true]);
        $this->fakeConversations();

        $this->actingAs($this->supervisor)->postJson(route('pancake-chats.sync'))
            ->assertOk()->assertJson(['ran' => true, 'saved' => 1, 'failed' => ['Old Token Page']]);

        $saved = PancakeInboxChat::sole();
        $this->assertSame(['c-delivered', '9171112222', 'Maria Santos', false, true, ['ORDER']],
            [$saved->conversation_id, $saved->phone_key, $saved->customer_name, $saved->seen, $saved->last_from_customer, $saved->tags]);
        $this->assertSame('2027-01-02 01:55:00', $saved->last_message_at->toDateTimeString());
        // Only the fields the inbox needs, and the first sync looks back a day.
        $this->assertStringContainsString('recent_phone_numbers', $this->asked[0]['fields']);
        $this->assertSame(now()->getTimestamp() - 24 * 3600, (int) $this->asked[0]['since']);

        $this->actingAs($this->supervisor)->get(route('pancake-chats.rows'))
            ->assertOk()->assertSee('Maria Santos')->assertSee('Magkano po?')->assertDontSee('Pedro Cruz')->assertDontSee('Ana Reyes');
    }

    public function test_a_second_sync_within_25_seconds_skips_pancake_and_later_syncs_read_only_changes(): void
    {
        $this->fakeConversations();
        $first = now()->getTimestamp();

        $this->actingAs($this->supervisor)->postJson(route('pancake-chats.sync'))->assertJson(['ran' => true]);
        $this->actingAs($this->supervisor)->postJson(route('pancake-chats.sync'))->assertJson(['ran' => false]);
        $this->assertCount(1, $this->asked);

        $this->travel(30)->seconds();
        $this->actingAs($this->supervisor)->postJson(route('pancake-chats.sync'))->assertJson(['ran' => true]);
        $this->assertSame($first - 60, (int) $this->asked[1]['since']);
        $this->assertSame(1, PancakeInboxChat::count());
    }

    public function test_opening_a_chat_reads_its_latest_messages_from_pancake(): void
    {
        $conversation = PancakeInboxChat::factory()->create(['page_id' => '111', 'conversation_id' => 'c-1', 'customer_name' => 'Maria Santos', 'phone_key' => '9171112222']);
        Http::fake(['pages.test/api/pages/111/conversations/c-1/messages*' => Http::response(['success' => true, 'messages' => [
            ['id' => 'm2', 'message' => '<div>Opo, 0917 111 2222</div>', 'inserted_at' => '2027-01-02T01:56:00', 'from' => ['id' => '111', 'admin_name' => 'Regina'], 'attachments' => []],
            ['id' => 'm1', 'original_message' => 'Magkano po?', 'inserted_at' => '2027-01-02T01:55:00', 'from' => ['id' => 'psid-1'], 'attachments' => [['type' => 'photo', 'url' => 'https://cdn.test/a.jpg']]],
        ]])]);

        $this->actingAs($this->supervisor)->get(route('pancake-chats.chat', $conversation))
            ->assertOk()
            ->assertSeeInOrder(['Magkano po?', 'Opo,', '0917 111 2222'])
            ->assertSee('https://cdn.test/a.jpg')
            ->assertSee('Regina')
            ->assertSee('Reply in Pancake');
    }

    public function test_unread_and_customer_wrote_last_filters(): void
    {
        PancakeInboxChat::factory()->create(['page_id' => '111', 'customer_name' => 'Unread Customer', 'seen' => false, 'last_from_customer' => true]);
        PancakeInboxChat::factory()->create(['page_id' => '111', 'customer_name' => 'Broadcast Only', 'seen' => false, 'last_from_customer' => false]);
        PancakeInboxChat::factory()->read()->create(['page_id' => '111', 'customer_name' => 'Read Customer', 'last_from_customer' => true]);

        $this->actingAs($this->supervisor)->get(route('pancake-chats.rows', ['unread' => 1]))
            ->assertSee('Unread Customer')->assertSee('Broadcast Only')->assertDontSee('Read Customer')->assertViewHas('unread', 2);
        $this->actingAs($this->supervisor)->get(route('pancake-chats.rows', ['customer' => 1]))
            ->assertSee('Unread Customer')->assertSee('Read Customer')->assertDontSee('Broadcast Only');
    }

    public function test_unread_chats_come_first(): void
    {
        PancakeInboxChat::factory()->read()->create(['page_id' => '111', 'customer_name' => 'Newest Read', 'last_message_at' => now()->subMinute()]);
        PancakeInboxChat::factory()->create(['page_id' => '111', 'customer_name' => 'Older Unread', 'seen' => false, 'last_message_at' => now()->subHour()]);

        $this->actingAs($this->supervisor)->get(route('pancake-chats.rows'))
            ->assertSeeInOrder(['Unread · 1', 'Older Unread', 'Read', 'Newest Read']);
    }

    public function test_the_workspace_chooser_is_for_people_who_can_open_pancake_chats(): void
    {
        $this->actingAs($this->user('Regina', Role::CRA))->get(route('workspace'))->assertForbidden();
        $this->actingAs($this->supervisor)->get(route('workspace'))
            ->assertOk()->assertSee('Where do you want to work?')->assertSee(route('pancake-chats.index'))->assertSee(route('home'));
    }
}
