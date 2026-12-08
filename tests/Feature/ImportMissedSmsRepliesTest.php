<?php

namespace Tests\Feature;

use App\Models\DoNotText;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\SmsReply;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ImportMissedSmsRepliesTest extends TestCase
{
    use RefreshDatabase;

    private User $july;

    private string $backup;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-04 18:00', 'Asia/Manila'));
        Http::fake();
        $this->july = User::create(['email' => 'july@example.com', 'display_name' => 'July', 'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true]);
        $this->sentText('9170000001', '2026-11-25 10:00');
        $this->sentText('9170000003', '2026-11-26 10:00');

        $this->backup = tempnam(sys_get_temp_dir(), 'sms').'.xml';
        file_put_contents($this->backup, '<?xml version="1.0" encoding="UTF-8"?><smses>'
            .$this->sms('+639170000001', 'Meron pa po', '2026-11-25 09:00')
            .$this->sms('+639170000001', 'Meron pa po', '2026-11-25 11:00')
            .$this->sms('+639170000001', 'Meron pa po', '2026-11-25 11:00')
            .$this->sms('+639170000002', 'Kumain ka na?', '2026-11-25 12:00')
            .$this->sms('+639170000003', 'STOP', '2026-11-26 11:00')
            .$this->sms('+639170000003', 'Hi po', '2026-11-26 10:30', type: 2)
            .'</smses>');
    }

    protected function tearDown(): void
    {
        @unlink($this->backup);

        parent::tearDown();
    }

    private function sentText(string $phoneKey, string $at): void
    {
        RestockReminder::create(['phone_key' => $phoneKey, 'phone_number' => '0'.$phoneKey, 'customer_name' => 'Maria Santos', 'customer_type' => 'CRD', 'products' => 'Sinuxyl',
            'run_out_on' => substr($at, 0, 10), 'remind_on' => substr($at, 0, 10), 'user_id' => $this->july->id, 'status' => RestockReminder::SENT,
            'sent_at' => CarbonImmutable::parse($at, 'Asia/Manila')->utc(), 'message' => 'Hi Maria!']);
    }

    private function sms(string $number, string $body, string $at, int $type = 1): string
    {
        $ms = CarbonImmutable::parse($at, 'Asia/Manila')->getTimestampMs();

        return "<sms address=\"{$number}\" date=\"".($ms + 2000)."\" date_sent=\"{$ms}\" type=\"{$type}\" body=\"{$body}\" />";
    }

    public function test_a_dry_run_saves_nothing(): void
    {
        $this->artisan('sms:import-missed-replies', ['file' => $this->backup, 'cra' => $this->july->id])->assertSuccessful();

        $this->assertSame(0, SmsReply::count());
        $this->assertFalse(DoNotText::has('9170000003'));
    }

    public function test_only_replies_to_the_cras_texts_come_in_once_without_texting_anyone(): void
    {
        $this->artisan('sms:import-missed-replies', ['file' => $this->backup, 'cra' => $this->july->id, '--apply' => true])->assertSuccessful();
        $this->artisan('sms:import-missed-replies', ['file' => $this->backup, 'cra' => $this->july->id, '--apply' => true])->assertSuccessful();

        $replies = SmsReply::orderBy('received_at')->get();
        $this->assertSame(['9170000001', '9170000003'], $replies->pluck('phone_key')->all());
        $this->assertSame([SmsReply::HAS_STOCK, SmsReply::STOP], $replies->pluck('kind')->all());
        $this->assertSame('2026-11-25 11:00', $replies[0]->received_at->setTimezone('Asia/Manila')->format('Y-m-d H:i'));
        // Still has stock with no day of their own: the follow-ups stay on schedule.
        $this->assertNull($replies[0]->follow_up_on);
        $this->assertTrue(DoNotText::has('9170000003'));
        Http::assertNothingSent();
    }
}
