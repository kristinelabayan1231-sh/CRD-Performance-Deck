<?php

namespace Tests\Feature;

use App\Models\CallRecording;
use App\Models\CustomerClaim;
use App\Models\DeliveredOrder;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\Product;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\Setting;
use App\Models\SmsMessage;
use App\Models\SmsReply;
use App\Models\User;
use App\Services\RestockReminders;
use App\Support\SmsReplyReader;
use App\Support\SmsSettings;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SmsFollowUpsTest extends TestCase
{
    use RefreshDatabase;

    private User $anna;

    private User $mika;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // These cover the follow-ups (sms_reminders.follow_ups, off by default): SmsSimpleSendingTest covers sending without them.
        config(['sms_reminders.follow_ups' => true]);

        // Real date Fri, Nov 20: reminders for products running out on Fri, Nov 27.
        $this->travelTo(CarbonImmutable::parse('2026-11-20 08:00', 'Asia/Manila'));
        $this->anna = $this->cra('Anna', 'device-1');
        $this->mika = $this->cra('Mika', 'device-2');
        Product::create(['name' => 'Clear Sight 3.0', 'consumption_days' => 15]);
        Product::create(['name' => 'Sinuxyl', 'consumption_days' => 15]);
        Setting::put(SmsSettings::ENABLED, '1');
    }

    private function cra(string $name, string $device): User
    {
        $cra = User::create(['email' => strtolower($name).'@example.com', 'display_name' => $name, 'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true]);
        $cra->forceFill(['call_webhook_url' => "https://trigger.macrodroid.com/{$device}/call", 'sms_confirmed_at' => now(), 'sms_marked_ready_by' => $cra->id])->save();

        return $cra;
    }

    /**
     * 1 pc delivered on $on (15 days each) runs out $on + 14: Nov 13 → Nov 27.
     */
    private function delivered(string $phone, string $on = '2026-11-13', string $product = 'Clear Sight 3.0', ?User $cra = null): string
    {
        $this->seq++;
        DeliveredOrder::create(['order_id' => "ORD-{$this->seq}", 'customer_name' => 'Maria Santos', 'phone_number' => $phone,
            'product_raw' => $product, 'qty' => 1, 'delivered_date' => $on, 'source' => DeliveredOrder::SOURCE_SHECOM]);
        $phoneKey = substr(preg_replace('/\D+/', '', $phone), -10);
        if ($cra) {
            CustomerClaim::firstOrCreate(['phone_key' => $phoneKey], ['user_id' => $cra->id, 'claimed_at' => now()]);
            $this->listLead($phone, $on, $product, 1, $cra);
        }

        return $phoneKey;
    }

    /**
     * A lead for the delivery on $cra's tracker list on its reminder day (run-out − 7, the lead day while no Working Date
     * gap is set), as the tracker would list it; products not on Product Consumption get no lead.
     */
    private function listLead(string $phone, string $deliveredOn, string $product, int $qty, User $cra): void
    {
        $catalogProduct = Product::where('is_tsd', false)->get()->first(fn (Product $item) => str_contains(strtolower($product), strtolower($item->name)) || strtolower((string) $item->keywords) === strtolower($product));
        if (! $catalogProduct?->consumption_days) {
            return;
        }
        $runOut = CarbonImmutable::parse($deliveredOn)->addDays($qty * $catalogProduct->consumption_days - 1);
        Lead::create([
            'order_id' => 'L-'.$this->seq, 'customer_name' => 'Maria Santos '.$this->seq, 'phone_number' => $phone, 'product_name' => $catalogProduct->name,
            'qty' => $qty, 'delivered_date' => $deliveredOn, 'consumption_days' => $catalogProduct->consumption_days,
            'est_out_of_stock_date' => $runOut->toDateString(), 'listed_on' => $runOut->subDays(7)->toDateString(),
            'lead_type' => Lead::TYPE_CRD, 'assigned_to' => $cra->id,
        ]);
    }

    /** Mark the customer's text of $day as sent at 10 AM that day. */
    private function sent(string $phoneKey, string $day): RestockReminder
    {
        $text = RestockReminder::where('phone_key', $phoneKey)->whereDate('remind_on', $day)->firstOrFail();
        $text->update(['status' => RestockReminder::SENT, 'sent_at' => CarbonImmutable::parse($day.' 10:00', 'Asia/Manila')->utc(), 'message' => 'Hi Maria!']);

        return $text;
    }

    public function test_a_lead_is_texted_once_even_when_it_is_listed_again(): void
    {
        $phoneKey = $this->delivered('09170000001', cra: $this->anna);
        $this->artisan('reminders:build');

        $text = RestockReminder::firstWhere('phone_key', $phoneKey);
        $this->assertStringContainsString('Malapit na maubos ang Clear Sight 3.0 mo (~27 Nov)', app(RestockReminders::class)->messageFor($text));
        $this->actingAs($this->anna)->get(route('sms-reminders.index'))->assertOk()->assertSee('Out of stock Nov 27');

        // The backlog fill moves the untouched lead to a later lead day: already texted, so no second text.
        $this->sent($phoneKey, '2026-11-20');
        Lead::whereKey($text->lead_ids)->update(['listed_on' => '2026-11-22']);
        $this->travelTo(CarbonImmutable::parse('2026-11-22 08:00', 'Asia/Manila'));
        $this->artisan('reminders:build');
        $second = RestockReminder::where('phone_key', $phoneKey)->whereDate('remind_on', '2026-11-22')->sole();
        $this->assertSame([RestockReminder::SKIPPED, 'Already texted on Nov 20'], [$second->status, $second->error]);
    }

    public function test_at_9_pm_a_customer_who_has_not_reordered_gets_follow_ups_on_day_3_7_and_14_up_to_3(): void
    {
        $waiting = $this->delivered('09170000001', cra: $this->anna);
        $reordered = $this->delivered('09170000002', cra: $this->anna);
        $this->artisan('reminders:build');
        $this->sent($waiting, '2026-11-20');
        $this->sent($reordered, '2026-11-20');
        PancakeOrder::create(['pancake_order_id' => 'P1', 'ordered_on' => '2026-11-20', 'phone_key' => $reordered, 'items' => [['name' => 'Clear Sight 3.0', 'qty' => 1]]]);

        $this->travelTo(CarbonImmutable::parse('2026-11-20 21:00', 'Asia/Manila'));
        $this->artisan('reminders:follow-up')->assertSuccessful();

        $followUp = RestockReminder::where('phone_key', $waiting)->where('kind', RestockReminder::FOLLOW_UP)->sole();
        $this->assertSame(['2026-11-23', 1, RestockReminder::PENDING], [$followUp->remind_on->toDateString(), $followUp->follow_up_number, $followUp->status]);
        $this->assertFalse(RestockReminder::where('phone_key', $reordered)->where('kind', RestockReminder::FOLLOW_UP)->exists());

        // It uses the follow-up text and shows in Today's texts on its day.
        $this->assertStringContainsString('kumusta po ang Clear Sight 3.0 mo', app(RestockReminders::class)->messageFor($followUp));
        $this->travelTo(CarbonImmutable::parse('2026-11-23 08:00', 'Asia/Manila'));
        $this->actingAs($this->anna)->get(route('sms-reminders.index', ['status' => 'follow']))->assertOk()->assertSee('Follow-up 1 of 3');

        // Follow-up 1 sent on day 3: the 2nd goes on day 7 (4 days later).
        $followUp->update(['status' => RestockReminder::SENT, 'sent_at' => now()]);
        $this->travelTo(CarbonImmutable::parse('2026-11-23 21:00', 'Asia/Manila'));
        $this->artisan('reminders:follow-up');
        $second = RestockReminder::where('phone_key', $waiting)->where('follow_up_number', 2)->sole();
        $this->assertSame('2026-11-27', $second->remind_on->toDateString());
        $second->delete();

        // After the 3rd follow-up with no reorder: No response, no 4th.
        $followUp->update(['follow_up_number' => 3, 'status' => RestockReminder::SENT, 'sent_at' => now()]);
        $this->artisan('reminders:follow-up');
        $this->assertNotNull($followUp->fresh()->no_response_at);
        $this->assertSame(1, RestockReminder::where('phone_key', $waiting)->where('kind', RestockReminder::FOLLOW_UP)->count());
        $this->actingAs($this->anna)->get(route('sms-reminders.no-response'))->assertOk()->assertSee('Maria Santos')->assertSee('Call');
    }

    public function test_the_cra_chats_with_the_customer_and_sees_each_text_with_its_no_reorder_reason(): void
    {
        Http::fake(['trigger.macrodroid.com/*' => Http::response('ok')]);
        $this->travelTo(CarbonImmutable::parse('2026-11-20 12:30', 'Asia/Manila'));
        $phoneKey = $this->delivered('09170000001', cra: $this->anna);
        $this->artisan('reminders:build');
        $text = $this->sent($phoneKey, '2026-11-20');
        SmsReply::create(['user_id' => $this->anna->id, 'restock_reminder_id' => $text->id, 'phone_key' => $phoneKey, 'phone_number' => '09170000001',
            'body' => 'May stocks pa po', 'kind' => SmsReply::OTHER, 'received_at' => now()]);

        // Needs reply: the thread shows the text, the reply and the reminder with its reason.
        $this->actingAs($this->anna)->get(route('sms-reminders.conversations.index'))->assertOk()
            ->assertSeeInOrder(['Hi Maria!', 'May stocks pa po'])->assertSee('Reminder:')->assertSee('No reorder reason: May stocks pa po (their reply)')
            ->assertSee('1st follow-up:');
        $this->actingAs($this->mika)->get(route('sms-reminders.conversations.index', ['phone' => $phoneKey]))->assertOk()->assertDontSee('May stocks pa po');

        // Replying sends from Anna's phone, isn't counted in the daily limit and answers the reply.
        // A YES stays on Ready to order when the CRA texts them; only an order or Mark answered takes it off.
        $yes = SmsReply::create(['user_id' => $this->anna->id, 'restock_reminder_id' => $text->id, 'phone_key' => $phoneKey, 'phone_number' => '09170000001',
            'body' => 'Yes po', 'kind' => SmsReply::YES, 'received_at' => now()]);
        // From page 2 of the list it goes back to page 1, where the customer just texted now sits on top.
        $this->actingAs($this->anna)->from(route('sms-reminders.conversations.index', ['phone' => $phoneKey, 'page' => 2]))
            ->post(route('sms-reminders.conversations.text', $phoneKey), ['message' => 'Sige po, text lang kayo pag paubos na.'])
            ->assertSessionHasNoErrors()->assertRedirect(route('sms-reminders.conversations.index', ['phone' => $phoneKey]));
        Http::assertSent(fn (Request $request) => str_contains($request->url(), 'device-1/sms') && $request['message'] === 'Sige po, text lang kayo pag paubos na.');
        $this->assertSame(1, SmsMessage::count());
        // Only the reminder sent this morning counts toward the daily limit, not the typed reply.
        $this->assertSame(1, SmsSettings::sentToday($this->anna->id));
        $this->assertNotNull(SmsReply::first()->handled_at);
        $this->assertNull($yes->fresh()->handled_at);
        $this->actingAs($this->mika)->post(route('sms-reminders.conversations.text', $phoneKey), ['message' => 'Hi'])->assertForbidden();

        // The CRA's own reason replaces the reply's.
        $this->actingAs($this->anna)->patch(route('sms-reminders.conversations.reason', $text), ['reason' => 'may stocks pa, 2 bottles'])->assertRedirect();
        $this->actingAs($this->anna)->get(route('sms-reminders.conversations.index', ['phone' => $phoneKey, 'show' => 'all']))->assertSee('No reorder reason: may stocks pa, 2 bottles');
    }

    public function test_the_cra_schedules_moves_and_cancels_follow_ups_and_marking_reordered_stops_them(): void
    {
        $phoneKey = $this->delivered('09170000001', cra: $this->anna);
        $this->artisan('reminders:build');
        $this->sent($phoneKey, '2026-11-20');

        $this->actingAs($this->anna)->post(route('sms-reminders.follow-ups.store', $phoneKey), ['day' => '2026-11-23', 'note' => 'call after payday'])->assertSessionHasNoErrors();
        $followUp = RestockReminder::where('phone_key', $phoneKey)->where('kind', RestockReminder::FOLLOW_UP)->sole();
        $this->assertSame([$this->anna->id, 'call after payday'], [$followUp->scheduled_by, $followUp->note]);
        $this->actingAs($this->anna)->get(route('sms-reminders.follow-ups.index'))->assertOk()->assertSee('Scheduled by Anna')->assertSee('call after payday');
        $this->actingAs($this->mika)->post(route('sms-reminders.follow-ups.store', $phoneKey), ['day' => '2026-11-24'])->assertForbidden();

        $this->actingAs($this->anna)->patch(route('sms-reminders.follow-ups.update', $followUp), ['day' => '2026-11-25']);
        $this->assertSame('2026-11-25', $followUp->fresh()->remind_on->toDateString());

        // Marked reordered: the follow-up is cancelled and no more are added.
        $this->actingAs($this->anna)->post(route('sms-reminders.conversations.reordered', $phoneKey))->assertRedirect();
        $this->assertSame([RestockReminder::SKIPPED, 'Reordered'], [$followUp->fresh()->status, $followUp->fresh()->error]);
        $this->travelTo(CarbonImmutable::parse('2026-11-20 21:00', 'Asia/Manila'));
        $this->artisan('reminders:follow-up');
        $this->assertSame(1, RestockReminder::where('phone_key', $phoneKey)->where('kind', RestockReminder::FOLLOW_UP)->count());
    }

    /**
     * Replies the way customers write them (spellings and fillers varied) => what they mean.
     *
     * @return array<string, array{string, string}>
     */
    public static function replies(): array
    {
        return [
            'still has stock, meron' => ['Yes po mayron pa po', SmsReply::HAS_STOCK],
            'still has stock, may roon' => ['Salamat po may roon pa po ako', SmsReply::HAS_STOCK],
            'still has stock, my stock p' => ['My stock p ako..', SmsReply::HAS_STOCK],
            'still has stock, not half used' => ['Hnd pa nga nangalahati ung Isa maam', SmsReply::HAS_STOCK],
            'still has stock, not used yet' => ['D ko pa nga nagagamit', SmsReply::HAS_STOCK],
            'still has stock, a long way' => ['Hello maam medyo matagal pa po', SmsReply::HAS_STOCK],
            'still has stock, just started' => ['Ngayun plng genamit sa aking partner', SmsReply::HAS_STOCK],
            'still has stock, pass' => ['Pass lng muna may stocks pa Ako.', SmsReply::HAS_STOCK],
            'already ordered' => ['nakabili na po ako', SmsReply::ORDERED],
            'already delivered' => ['Mayroon n po aq nadelever n', SmsReply::ORDERED],
            'later, no money yet' => ['Good morning mam wala pa ang pera ko. Mag order talaga ako', SmsReply::LATER],
            'later, a day' => ['sa 15 na lang po', SmsReply::LATER],
            'not interested' => ['Hindi na ako oorder sa inyo', SmsReply::NOT_INTERESTED],
            'not interested, buys elsewhere' => ['MAY SUKI NA AKO KINUKUHAAN', SmsReply::NOT_INTERESTED],
            'wrong number' => ['Wrong number po', SmsReply::WRONG_NUMBER],
            'wants to order' => ['Oorder po ako', SmsReply::YES],
            'wants a call' => ['O patawag ako po', SmsReply::YES],
            'yes with fillers' => ['Opo sige po', SmsReply::YES],
            'stop in a sentence' => ['Stop txt po wala po akong sinabi', SmsReply::STOP],
            'stop, lower case' => ['stop', SmsReply::STOP],
            'stop after other words' => ['please stop', SmsReply::STOP],
            'stop after ok' => ['ok stop na po', SmsReply::STOP],
            'stop, paki' => ['Paki stop na po', SmsReply::STOP],
            'stopped taking it' => ['Nag stop na po ako uminom', SmsReply::OTHER],
            'nonstop is not stop' => ['Nonstop po ubo ko', SmsReply::OTHER],
            'asks the shop about stock' => ['May stock pa?', SmsReply::OTHER],
            'asks if there is still some' => ['Meron pa ba kayo ng 3+2 promo', SmsReply::OTHER],
            'price question' => ['Mam magkano 3 pcs', SmsReply::OTHER],
            'just ok' => ['Ok, po', SmsReply::OTHER],
            'orders a quantity' => ['1 bottle only', SmsReply::YES],
            'orders boxes' => ['2 box po', SmsReply::YES],
            'orders in tagalog' => ['isang bote lang po', SmsReply::YES],
            'has some left is not an order' => ['may 1 bottle pa ako', SmsReply::HAS_STOCK],
        ];
    }

    #[DataProvider('replies')]
    public function test_replies_are_read_the_way_customers_write_them(string $body, string $kind): void
    {
        $this->assertSame($kind, SmsReplyReader::kindOf($body));
    }

    public function test_the_day_to_text_again_is_the_customers_own_or_none_with_stock_and_7_for_later(): void
    {
        $friday = CarbonImmutable::parse('2026-11-20');
        $dayOf = fn (string $body) => SmsReplyReader::read($body, $friday)['follow_up_on']?->toDateString();

        $this->assertNull($dayOf('Meron pa po'));
        $this->assertSame('2026-11-27', $dayOf('Saka na lang po'));
        $this->assertSame('2026-12-15', $dayOf('sa 15 na lang po'));
        $this->assertSame('2026-11-30', $dayOf('Pag sahod na lang'));
        $this->assertSame('2026-11-21', $dayOf('Bukas na lang po'));
        $this->assertSame('2026-12-20', $dayOf('Meron pa, sa Dec 20 na lang'));
        $this->assertNull($dayOf('nakabili na po ako'));
        $this->assertSame('2026-11-27', $dayOf('wag muna ngayon may byahe ako'));
        $this->assertSame([SmsReply::HAS_STOCK, 3], array_values(array_intersect_key(SmsReplyReader::read('Wag npo may 3botle pa ako', $friday), ['kind' => 1, 'pieces_left' => 1])));
        $this->assertSame(SmsReply::NOT_INTERESTED, SmsReplyReader::kindOf('Wag na po'));
        $this->assertSame(SmsReply::LATER, SmsReplyReader::kindOf('Wag na muna po'));
    }

    public function test_a_reply_moves_or_stops_the_customers_automatic_follow_ups_and_shows_in_the_chat(): void
    {
        $token = $this->anna->issueRecordingToken();
        $hasStock = $this->delivered('09170000001', cra: $this->anna);
        $ordered = $this->delivered('09170000002', cra: $this->anna);
        $later = $this->delivered('09170000003', cra: $this->anna);
        $this->artisan('reminders:build');
        $this->sent($hasStock, '2026-11-20');
        $this->sent($ordered, '2026-11-20');
        $this->sent($later, '2026-11-20');

        // The one saying "later" replies before 9 PM: a follow-up is added on her day and the 9 PM check adds no other.
        $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00', 'Asia/Manila'));
        $this->withToken($token)->postJson(route('api.sms-replies.store'), ['number' => '09170000003', 'message' => 'sa 15 na lang po'])->assertCreated();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 21:00', 'Asia/Manila'));
        $this->artisan('reminders:follow-up');
        $this->assertSame(['2026-12-15'], RestockReminder::where('phone_key', $later)->followUpsToSend()->get()->map(fn ($text) => $text->remind_on->toDateString())->all());

        $this->travelTo(CarbonImmutable::parse('2026-11-21 10:00', 'Asia/Manila'));
        $this->withToken($token)->postJson(route('api.sms-replies.store'), ['number' => '09170000001', 'message' => 'Meron pa po ako'])->assertCreated();
        $this->withToken($token)->postJson(route('api.sms-replies.store'), ['number' => '09170000002', 'message' => 'Nakabili na po ako'])->assertCreated();

        // Still has stock with no day: the follow-up stays on day 3.
        $kept = RestockReminder::where('phone_key', $hasStock)->where('kind', RestockReminder::FOLLOW_UP)->sole();
        $this->assertSame(['2026-11-23', RestockReminder::PENDING], [$kept->remind_on->toDateString(), $kept->status]);
        $stopped = RestockReminder::where('phone_key', $ordered)->where('kind', RestockReminder::FOLLOW_UP)->sole();
        $this->assertSame([RestockReminder::SKIPPED, 'Said they already ordered'], [$stopped->status, $stopped->error]);
        $this->assertSame(['kind' => SmsReply::HAS_STOCK, 'action' => 'Follow-ups stay on schedule (Nov 23)'], SmsReply::where('phone_key', $hasStock)->sole()->only(['kind', 'action']));
        // Still waiting for the CRA's answer.
        $this->assertSame(3, SmsReply::needsAnswer()->count());

        $this->actingAs($this->anna)->get(route('sms-reminders.conversations.index', ['phone' => $hasStock]))->assertOk()
            ->assertSee('Still has stock')->assertSee('Read as Still has stock · Follow-ups stay on schedule (Nov 23)');
    }

    public function test_at_9_pm_no_follow_up_is_added_after_an_already_ordered_reply_or_a_call_with_the_cra(): void
    {
        $ordered = $this->delivered('09170000001', cra: $this->anna);
        $called = $this->delivered('09170000002', cra: $this->anna);
        $shortCall = $this->delivered('09170000003', cra: $this->anna);
        $this->artisan('reminders:build');
        foreach ([$ordered, $called, $shortCall] as $phoneKey) {
            $this->sent($phoneKey, '2026-11-20');
        }
        $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00', 'Asia/Manila'));
        $this->withToken($this->anna->issueRecordingToken())->postJson(route('api.sms-replies.store'), ['number' => '09170000001', 'message' => 'Hindi nakabili na ako'])->assertCreated();
        $call = fn (string $phoneKey, int $seconds) => CallRecording::create(['user_id' => $this->anna->id, 'phone_number' => '0'.$phoneKey, 'phone_key' => $phoneKey,
            'direction' => 'out', 'called_at' => CarbonImmutable::parse('2026-11-20 14:00', 'Asia/Manila')->utc(), 'duration_seconds' => $seconds,
            'drive_file_id' => 'f-'.$phoneKey, 'mime_type' => 'audio/mp4', 'size_bytes' => 1000]);
        $call($called, 10);
        // A call that didn't get through (a few seconds) doesn't count.
        $call($shortCall, 9);

        $this->travelTo(CarbonImmutable::parse('2026-11-20 21:00', 'Asia/Manila'));
        $this->assertSame(['follow_ups' => 1, 'no_response' => 0, 'stopped' => 2], app(RestockReminders::class)->scheduleFollowUps(CarbonImmutable::parse('2026-11-20')));

        $this->assertSame([$shortCall], RestockReminder::where('kind', RestockReminder::FOLLOW_UP)->pluck('phone_key')->all());
    }

    public function test_a_yes_stops_automatic_follow_ups_until_a_later_reply_brings_them_back(): void
    {
        $token = $this->anna->issueRecordingToken();
        $yesSameDay = $this->delivered('09170000001', cra: $this->anna);
        $yesNextDay = $this->delivered('09170000002', cra: $this->anna);
        $yesThenLater = $this->delivered('09170000003', cra: $this->anna);
        $this->artisan('reminders:build');
        foreach ([$yesSameDay, $yesNextDay, $yesThenLater] as $phoneKey) {
            $this->sent($phoneKey, '2026-11-20');
        }
        $reply = fn (string $number, string $message) => $this->withToken($token)->postJson(route('api.sms-replies.store'), ['number' => $number, 'message' => $message])->assertCreated();

        // A yes before 9 PM: on Ready to order, so the 9 PM check adds no follow-up.
        $this->travelTo(CarbonImmutable::parse('2026-11-20 15:00', 'Asia/Manila'));
        $reply('09170000001', 'Yes');
        $reply('09170000003', 'Yes po');
        $this->travelTo(CarbonImmutable::parse('2026-11-20 16:00', 'Asia/Manila'));
        $reply('09170000003', 'sa 15 na lang po');
        $this->travelTo(CarbonImmutable::parse('2026-11-20 21:00', 'Asia/Manila'));
        $this->artisan('reminders:follow-up');
        $this->assertFalse(RestockReminder::where('phone_key', $yesSameDay)->where('kind', RestockReminder::FOLLOW_UP)->exists());

        // A yes after the follow-up was added cancels it.
        $this->travelTo(CarbonImmutable::parse('2026-11-21 10:00', 'Asia/Manila'));
        $reply('09170000002', 'Yes');
        $cancelled = RestockReminder::where('phone_key', $yesNextDay)->where('kind', RestockReminder::FOLLOW_UP)->sole();
        $this->assertSame([RestockReminder::SKIPPED, 'Said yes (Ready to order)'], [$cancelled->status, $cancelled->error]);

        // "Later" after the yes: their follow-up on the day they named still goes out.
        $later = RestockReminder::where('phone_key', $yesThenLater)->followUpsToSend()->sole();
        $this->assertSame('2026-12-15', $later->remind_on->toDateString());
        $this->travelTo(CarbonImmutable::parse('2026-12-15 08:00', 'Asia/Manila'));
        $this->assertNull(app(RestockReminders::class)->reasonNotToSend($later));
    }

    public function test_right_before_sending_a_follow_up_is_skipped_after_a_yes(): void
    {
        $phoneKey = $this->delivered('09170000001', cra: $this->anna);
        $this->artisan('reminders:build');
        $this->sent($phoneKey, '2026-11-20');
        $this->travelTo(CarbonImmutable::parse('2026-11-20 21:00', 'Asia/Manila'));
        $this->artisan('reminders:follow-up');
        $followUp = RestockReminder::where('phone_key', $phoneKey)->where('kind', RestockReminder::FOLLOW_UP)->sole();

        // A yes saved without touching the follow-up (e.g. read later by the AI) is still caught before sending.
        SmsReply::create(['user_id' => $this->anna->id, 'restock_reminder_id' => RestockReminder::where('phone_key', $phoneKey)->where('kind', RestockReminder::REMINDER)->value('id'),
            'phone_key' => $phoneKey, 'phone_number' => '09170000001', 'body' => 'Yes', 'kind' => SmsReply::YES,
            'received_at' => CarbonImmutable::parse('2026-11-22 10:00', 'Asia/Manila')->utc()]);
        $this->travelTo(CarbonImmutable::parse('2026-11-27 08:00', 'Asia/Manila'));

        $this->assertSame('Said yes (Ready to order)', app(RestockReminders::class)->reasonNotToSend($followUp));
    }

    public function test_right_before_sending_a_text_is_skipped_when_the_customer_reordered_or_talked_to_the_cra(): void
    {
        $reordered = $this->delivered('09170000001', cra: $this->anna);
        $this->artisan('reminders:build');
        $this->sent($reordered, '2026-11-20');
        $this->travelTo(CarbonImmutable::parse('2026-11-20 21:00', 'Asia/Manila'));
        $this->artisan('reminders:follow-up');

        // Three days later: the follow-up is due, but the order the customer placed this morning came in with the orders sync.
        $this->travelTo(CarbonImmutable::parse('2026-11-23 07:00', 'Asia/Manila'));
        $called = $this->delivered('09170000002', '2026-11-16', cra: $this->anna);
        $this->artisan('reminders:build');
        PancakeOrder::create(['pancake_order_id' => 'P1', 'ordered_on' => '2026-11-23', 'phone_key' => $reordered, 'items' => [['name' => 'Clear Sight 3.0', 'qty' => 1]]]);
        CallRecording::create(['user_id' => $this->anna->id, 'phone_number' => '09170000002', 'phone_key' => $called, 'direction' => 'out',
            'called_at' => CarbonImmutable::parse('2026-11-23 09:00', 'Asia/Manila')->utc(), 'duration_seconds' => 45,
            'drive_file_id' => 'f-1', 'mime_type' => 'audio/mp4', 'size_bytes' => 1000]);
        RestockReminder::whereDate('remind_on', '2026-11-23')->update(['status' => RestockReminder::QUEUED, 'queued_at' => now()]);
        Http::preventStrayRequests();
        Http::fake(['trigger.macrodroid.com/*' => Http::response('ok')]);

        $this->travelTo(CarbonImmutable::parse('2026-11-23 10:00', 'Asia/Manila'));
        $this->artisan('reminders:send')->assertSuccessful();
        $this->travel(1)->minutes();
        $this->artisan('reminders:send')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame([RestockReminder::SKIPPED, 'Already reordered'], array_values(RestockReminder::where('phone_key', $reordered)->where('kind', RestockReminder::FOLLOW_UP)->sole()->only(['status', 'error'])));
        $this->assertSame([RestockReminder::SKIPPED, 'Talked on the phone Nov 23'], array_values(RestockReminder::where('phone_key', $called)->sole()->only(['status', 'error'])));
    }
}
