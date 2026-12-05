<?php

namespace Tests\Feature;

use App\Models\ExclusiveListLead;
use App\Models\Lead;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\SmsMessage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A text the system sent a customer caters their leads on the day's Exclusive Lead Tracker list, so they don't carry over.
 */
class TextedLeadsCateredTest extends TestCase
{
    use RefreshDatabase;

    private User $joanna;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-05 10:00', 'Asia/Manila'));
        $this->joanna = $this->cra('Joanna Rose', '2026-11-01');
    }

    private function cra(string $name, ?string $exclusiveFrom = null): User
    {
        return User::create([
            'email' => strtolower(strtok($name, ' ')).'@example.com', 'display_name' => $name,
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true, 'exclusive_from' => $exclusiveFrom,
        ]);
    }

    private function textTo(string $phoneKey, string $status, array $extra = []): RestockReminder
    {
        return RestockReminder::create([
            'phone_key' => $phoneKey, 'phone_number' => '+63'.$phoneKey, 'products' => 'Pterygium', 'customer_type' => 'new',
            'run_out_on' => '2026-12-05', 'remind_on' => '2026-12-05', 'user_id' => $this->joanna->id, 'status' => $status, ...$extra,
        ]);
    }

    private function lead(User $cra, string $phone, bool $onList = true, array $extra = []): Lead
    {
        $day = Lead::today()->toDateString();
        $lead = Lead::create([
            'order_id' => (string) (9000 + ++$this->seq), 'customer_name' => 'C'.$this->seq, 'phone_number' => $phone,
            'product_name' => 'Pterygium', 'qty' => 1, 'delivered_date' => '2026-06-01', 'consumption_days' => 30,
            'est_out_of_stock_date' => $day, 'listed_on' => $day, 'lead_type' => Lead::TYPE_FSD, 'assigned_to' => $cra->id, ...$extra,
        ]);

        if ($onList) {
            ExclusiveListLead::create(['user_id' => $cra->id, 'list_date' => $day, 'lead_id' => $lead->id, 'source' => 'fsa']);
        }

        return $lead;
    }

    public function test_the_phone_confirming_a_list_text_caters_the_leads_it_covered(): void
    {
        $token = $this->joanna->issueRecordingToken();
        $covered = $this->lead($this->joanna, '0917 111 2222');
        $otherCustomer = $this->lead($this->joanna, '09173334444');
        $text = $this->textTo('9171112222', RestockReminder::QUEUED, ['handed_at' => now(), 'lead_ids' => [$covered->id]]);

        $this->withToken($token)->postJson(route('api.sms-sent.store'), ['ref' => (string) $text->id])->assertOk();

        $this->assertSame(RestockReminder::SENT, $text->fresh()->status);
        $this->assertTrue($covered->fresh()->isProcessed());
        $this->assertFalse($otherCustomer->fresh()->isProcessed());
    }

    public function test_a_hand_typed_text_caters_the_customers_open_exclusive_leads_only(): void
    {
        $regina = $this->cra('Regina');
        $open = $this->lead($this->joanna, '639185551234');
        $worked = $this->lead($this->joanna, '09185551234', extra: ['status' => 'Answered']);
        $notOnList = $this->lead($this->joanna, '09185551234', onList: false);
        $segmentation = $this->lead($regina, '09185551234', onList: false);

        $followUp = $this->textTo('9185551234', RestockReminder::SENT, ['kind' => RestockReminder::FOLLOW_UP, 'follow_up_number' => 1]);
        SmsMessage::create(['restock_reminder_id' => $followUp->id, 'phone_user_id' => $this->joanna->id, 'phone_number' => '0918 555 1234', 'body' => 'Hi', 'sent_at' => now()]);

        $this->assertNotNull($open->fresh()->processed_at);
        // What a CRA set stays, and leads off the day's exclusive list aren't touched.
        $this->assertNull($worked->fresh()->processed_at);
        $this->assertSame('Answered', $worked->fresh()->status);
        $this->assertNull($notOnList->fresh()->processed_at);
        $this->assertNull($segmentation->fresh()->processed_at);
    }
}
