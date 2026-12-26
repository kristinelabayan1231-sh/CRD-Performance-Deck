<?php

namespace Tests\Feature;

use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\SmsMessage;
use App\Models\SmsReply;
use App\Models\User;
use App\Support\SmsTextsStrip;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SmsTextsStripTest extends TestCase
{
    use RefreshDatabase;

    private User $anna;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-15 14:00', 'Asia/Manila'));
        $this->anna = User::create(['email' => 'anna@example.com', 'display_name' => 'Anna', 'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true]);
        $this->anna->forceFill(['call_webhook_url' => 'https://trigger.macrodroid.com/device-1/call', 'sms_confirmed_at' => now(), 'exclusive_from' => '2026-12-01'])->save();
    }

    /**
     * A text of Anna's for a customer of its own, handed to her phone at $handedAt (Manila time).
     *
     * @param  array<string, mixed>  $extra
     */
    private function text(string $kind, int $followUp, string $status, ?string $handedAt, array $extra = []): RestockReminder
    {
        $this->seq++;
        $handed = $handedAt ? CarbonImmutable::parse($handedAt, 'Asia/Manila')->utc() : null;
        $number = str_pad((string) $this->seq, 2, '0', STR_PAD_LEFT);

        return RestockReminder::create([
            'phone_key' => '91700000'.$number, 'phone_number' => '091700000'.$number,
            'customer_name' => 'Customer '.$this->seq, 'products' => 'Clear Sight 3.0', 'run_out_on' => '2026-12-22', 'remind_on' => '2026-12-15',
            'user_id' => $this->anna->id, 'kind' => $kind, 'follow_up_number' => $followUp, 'customer_type' => 'first', 'status' => $status,
            'handed_at' => $handed, 'sent_at' => $status === RestockReminder::SENT ? $handed : null, ...$extra,
        ]);
    }

    private function reply(RestockReminder $text, string $at, string $body, string $kind = SmsReply::OTHER, bool $handled = false): void
    {
        SmsReply::create(['user_id' => $this->anna->id, 'restock_reminder_id' => $text->id, 'phone_key' => $text->phone_key, 'phone_number' => $text->phone_number,
            'body' => $body, 'kind' => $kind, 'received_at' => CarbonImmutable::parse($at, 'Asia/Manila')->utc(), 'handled_at' => $handled ? now() : null]);
    }

    public function test_the_day_counts_texts_sent_but_not_failed_by_kind_ai_replies_and_customers_who_replied(): void
    {
        $this->text(RestockReminder::REMINDER, 0, RestockReminder::SENT, '2026-12-15 09:10');
        $this->text(RestockReminder::REMINDER, 0, RestockReminder::SENT, '2026-12-15 09:20');
        $this->text(RestockReminder::FOLLOW_UP, 1, RestockReminder::SENT, '2026-12-15 10:00');
        $this->text(RestockReminder::FOLLOW_UP, 2, RestockReminder::SENT, '2026-12-15 10:05');
        $this->text(RestockReminder::FOLLOW_UP, 2, RestockReminder::SENT, '2026-12-15 10:06');
        $this->text(RestockReminder::REMINDER, 0, RestockReminder::FAILED, '2026-12-15 11:30');
        $this->text(RestockReminder::REMINDER, 0, RestockReminder::SENT, '2026-12-14 09:00');
        $replied = $this->text(RestockReminder::REMINDER, 0, RestockReminder::SENT, '2026-12-14 09:30');
        foreach (['2026-12-15 11:00', '2026-12-15 11:05', '2026-12-14 18:00'] as $at) {
            $this->reply($replied, $at, 'Meron pa po', SmsReply::HAS_STOCK, handled: true);
        }
        SmsMessage::create(['restock_reminder_id' => $replied->id, 'phone_user_id' => $this->anna->id, 'phone_number' => $replied->phone_number, 'body' => 'Okay po', 'sent_at' => now(), 'is_ai' => true]);
        SmsMessage::create(['restock_reminder_id' => $replied->id, 'phone_user_id' => $this->anna->id, 'phone_number' => $replied->phone_number, 'body' => 'Hi po', 'sent_at' => now(), 'is_ai' => false]);

        $today = SmsTextsStrip::figures($this->anna, CarbonImmutable::parse('2026-12-15', 'Asia/Manila'), true);
        $yesterday = SmsTextsStrip::figures($this->anna, CarbonImmutable::parse('2026-12-14', 'Asia/Manila'), false);

        $this->assertSame([5, 2, 3, [1 => 1, 2 => 2], 1, 1], [$today['sent'], $today['first'], $today['followUps'], $today['followUpsByNumber'], $today['ai'], $today['repliesIn']]);
        $this->assertSame([2, 2, 0, 0, 1], [$yesterday['sent'], $yesterday['first'], $yesterday['followUps'], $yesterday['ai'], $yesterday['repliesIn']]);
    }

    public function test_the_phone_is_not_confirming_from_the_first_text_that_failed_after_its_last_confirmed_one(): void
    {
        $this->text(RestockReminder::REMINDER, 0, RestockReminder::SENT, '2026-12-15 09:00');
        $this->text(RestockReminder::REMINDER, 0, RestockReminder::FAILED, '2026-12-15 08:30');
        $this->text(RestockReminder::REMINDER, 0, RestockReminder::FAILED, '2026-12-15 10:15');
        $this->text(RestockReminder::REMINDER, 0, RestockReminder::FAILED, '2026-12-15 10:40');

        $failing = SmsTextsStrip::figures($this->anna, CarbonImmutable::parse('2026-12-15', 'Asia/Manila'), true)['phone'];
        $this->text(RestockReminder::REMINDER, 0, RestockReminder::SENT, '2026-12-15 11:00');
        $confirmingAgain = SmsTextsStrip::figures($this->anna, CarbonImmutable::parse('2026-12-15', 'Asia/Manila'), true)['phone'];

        $this->assertSame(['failing', '10:15'], [$failing['state'], $failing['since']->format('H:i')]);
        $this->assertSame('ok', $confirmingAgain['state']);
    }

    public function test_the_texts_page_shows_only_the_kind_picked(): void
    {
        $this->text(RestockReminder::REMINDER, 0, RestockReminder::PENDING, null, ['customer_name' => 'First Text Fe']);
        $this->text(RestockReminder::FOLLOW_UP, 1, RestockReminder::PENDING, null, ['customer_name' => 'Follow Up Flor']);

        $response = $this->actingAs($this->anna)->get(route('sms-reminders.index', ['kind' => RestockReminder::FOLLOW_UP]));

        $response->assertSee('Follow Up Flor')->assertDontSee('First Text Fe')->assertSee('What went out today');
    }

    public function test_on_today_a_reply_still_waiting_from_an_earlier_day_shows_in_its_own_group_after_todays(): void
    {
        $old = $this->text(RestockReminder::REMINDER, 0, RestockReminder::SENT, '2026-12-13 09:00', ['customer_name' => 'Joy Pascual']);
        $new = $this->text(RestockReminder::REMINDER, 0, RestockReminder::SENT, '2026-12-15 09:00', ['customer_name' => 'Rhea Santos']);
        $this->reply($old, '2026-12-13 18:02', 'Pwede po COD?');
        $this->reply($new, '2026-12-15 13:00', 'Magkano po 3 box?');

        $response = $this->actingAs($this->anna)->get(route('sms-reminders.conversations.index'));

        $response->assertSeeInOrder(['Today · Tue, Dec 15', 'Rhea Santos', 'Still waiting from earlier days', 'Joy Pascual', 'Waiting since Dec 13, 6:02 PM']);
    }
}
