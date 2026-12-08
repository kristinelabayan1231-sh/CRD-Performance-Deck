<?php

namespace Tests\Feature;

use App\Models\PancakeOrder;
use App\Models\RestockReminder;
use App\Models\Role;
use App\Models\SmsAiCall;
use App\Models\SmsMessage;
use App\Models\SmsReply;
use App\Models\User;
use App\Support\SmsHoldout;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * AI Performance: per CRA and per day, texts sent (restock, follow-ups, typed, AI), customers who replied, AI calls and
 * cost, orders from texts, what's not catered yet (replies after the shift, follow-ups not sent) and the CVR check.
 */
class AiPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private User $anna;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-12-05 12:00', 'Asia/Manila'));
        $this->anna = $this->cra('Anna', ['sms_ai_enabled' => true, 'shift_start' => '06:00', 'shift_end' => '15:00']);
    }

    private function cra(string $name, array $extra = []): User
    {
        return User::create(['email' => strtolower($name).'@example.com', 'display_name' => $name, 'pancake_name' => 'CRD '.strtoupper($name),
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true, ...$extra]);
    }

    private function text(string $phone, string $name, string $at, string $kind = RestockReminder::REMINDER, string $status = RestockReminder::SENT, ?User $cra = null): RestockReminder
    {
        return RestockReminder::create([
            'phone_key' => substr($phone, -10), 'phone_number' => $phone, 'customer_name' => $name, 'products' => 'CanPro Guyabano', 'customer_type' => 'repeat',
            'run_out_on' => '2026-12-10', 'remind_on' => CarbonImmutable::parse($at)->toDateString(), 'kind' => $kind, 'follow_up_number' => $kind === RestockReminder::FOLLOW_UP ? 1 : 0,
            'user_id' => ($cra ?? $this->anna)->id, 'status' => $status, 'message' => 'Hi!', 'sent_at' => $status === RestockReminder::SENT ? CarbonImmutable::parse($at, 'Asia/Manila')->utc() : null,
        ]);
    }

    private function reply(RestockReminder $text, string $body, string $kind, string $at, bool $handled = false): SmsReply
    {
        return SmsReply::create(['user_id' => $text->user_id, 'restock_reminder_id' => $text->id, 'phone_key' => $text->phone_key, 'phone_number' => $text->phone_number,
            'body' => $body, 'kind' => $kind, 'received_at' => CarbonImmutable::parse($at, 'Asia/Manila')->utc(), 'handled_at' => $handled ? now() : null]);
    }

    private function ordered(string $phone, string $at, float $amount, ?User $cra = null, string $type = PancakeOrder::BROADCAST): PancakeOrder
    {
        $this->seq++;
        $orderedAt = CarbonImmutable::parse($at, 'Asia/Manila');

        return PancakeOrder::create([
            'pancake_order_id' => 'POS-'.$this->seq, 'ordered_on' => $orderedAt->toDateString(), 'ordered_at' => $orderedAt, 'phone_key' => substr($phone, -10),
            'seller_name' => ($cra ?? $this->anna)->pancake_name, 'conversion_type' => $type, 'items_total' => $amount, 'total_price' => $amount,
            'items' => [['name' => 'CanPro Guyabano', 'qty' => 2, 'price' => $amount / 2]],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function report(User $viewer, array $query = []): array
    {
        return $this->actingAs($viewer)->get(route('sms-reminders.ai-performance.index', $query))->assertOk()->viewData('report');
    }

    public function test_texted_customers_are_compared_with_the_held_back_ones_once_their_7_days_are_over(): void
    {
        $this->text('09170000001', 'Texted A', '2026-11-25 10:00');
        $this->text('09170000002', 'Texted B', '2026-11-25 10:00');
        $held = $this->text('09170000003', 'Held', '2026-11-25 10:00', status: RestockReminder::SKIPPED);
        $held->update(['error' => SmsHoldout::REASON]);
        $this->text('09170000004', 'Still counting', '2026-12-03 10:00');
        $this->ordered('09170000001', '2026-11-28 09:00', 899);
        $this->ordered('09170000003', '2026-12-10 09:00', 899);

        $holdout = $this->report($this->anna, ['from' => '2026-11-20', 'to' => '2026-12-05'])['holdout'];

        $this->assertSame([2, 1, 50.0], array_values($holdout['texted']));
        $this->assertSame([1, 0, 0.0], array_values($holdout['held']));
        $this->assertSame([50.0, 1], [$holdout['lift'], $holdout['counting']]);
        $this->get(route('sms-reminders.ai-performance.index', ['from' => '2026-11-20', 'to' => '2026-12-05']))->assertSee('Texted vs held back');
    }

    public function test_a_cra_sees_her_texts_replies_ai_cost_and_orders_from_texts(): void
    {
        $maria = $this->text('09170000001', 'Maria Santos', '2026-12-03 09:00');
        $this->reply($maria, 'yes po', SmsReply::YES, '2026-12-03 10:00', handled: true);
        $maria->update(['reordered_at' => CarbonImmutable::parse('2026-12-03 11:00', 'Asia/Manila')]);
        $this->ordered('09170000001', '2026-12-04 10:00', 998);
        $rose = $this->text('09170000002', 'Rose Tan', '2026-12-04 09:00', RestockReminder::FOLLOW_UP);
        $this->reply($rose, 'next week po', SmsReply::LATER, '2026-12-04 09:30', handled: true);
        $this->reply($rose, 'next month na lang', SmsReply::LATER, '2026-12-04 09:40', handled: true);
        SmsMessage::create(['restock_reminder_id' => $rose->id, 'phone_user_id' => $this->anna->id, 'sent_by' => null, 'phone_number' => '09170000002', 'body' => 'Sige po', 'sent_at' => now(), 'is_ai' => true]);
        SmsMessage::create(['restock_reminder_id' => $rose->id, 'phone_user_id' => $this->anna->id, 'sent_by' => $this->anna->id, 'phone_number' => '09170000002', 'body' => 'Hello', 'sent_at' => now()]);
        SmsAiCall::create(['user_id' => $this->anna->id, 'model' => 'claude-haiku-5-5', 'cost_usd' => 0.012]);
        SmsAiCall::create(['user_id' => $this->anna->id, 'model' => 'claude-haiku-5-5', 'cost_usd' => 0.5, 'simulated' => true]);
        // Not sent yet, and another CRA's text: neither counts for Anna.
        $this->text('09170000003', 'Queued', '2026-12-05 09:00', status: RestockReminder::QUEUED);
        $this->text('09170000004', 'Mikas Customer', '2026-12-04 09:00', cra: $this->cra('Mika'));

        $report = $this->report($this->anna, ['cra' => 999]);

        $this->assertCount(1, $report['cras']);
        $anna = $report['cras']->first();
        $this->assertSame([4, 1, 1, 1, 1, 2], [$anna['texts'], $anna['restock'], $anna['followUps'], $anna['typed'], $anna['ai'], $anna['texted']]);
        $this->assertSame([2, 1, 1, 0], [$anna['replied'], $anna['yes'], $anna['later'], $anna['stop']]);
        $this->assertSame([1, 0.012, 1, 998.0], [$anna['calls'], $anna['cost'], $anna['orders'], $anna['sales']]);
        $dec5 = $report['days']->first(fn (array $day) => $day['date']->toDateString() === '2026-12-05');
        $this->assertSame([2, 1, 1], [$dec5['texts'], $dec5['typed'], $dec5['ai']]);
        $this->assertSame(['CanPro Guyabano', 1, 2, 998.0], array_values(array_intersect_key($report['products']->first(), array_flip(['name', 'customers', 'qty', 'sales']))));
    }

    public function test_not_catered_lists_open_replies_after_the_shift_and_follow_ups_that_did_not_go_out(): void
    {
        $late = $this->text('09170000001', 'Late Reply', '2026-12-04 09:00');
        $this->reply($late, 'magkano po?', SmsReply::OTHER, '2026-12-04 22:42');
        $inShift = $this->text('09170000002', 'In Shift', '2026-12-04 09:00');
        $this->reply($inShift, 'magkano po?', SmsReply::OTHER, '2026-12-04 10:00');
        $answered = $this->text('09170000003', 'Answered', '2026-12-04 09:00');
        $this->reply($answered, 'magkano po?', SmsReply::OTHER, '2026-12-04 23:00', handled: true);
        $this->text('09170000004', 'Missed Follow Up', '2026-12-03 09:00', RestockReminder::FOLLOW_UP, RestockReminder::QUEUED);
        $this->text('09170000005', 'Due Today', '2026-12-05 09:00', RestockReminder::FOLLOW_UP, RestockReminder::PENDING);

        $report = $this->report($this->anna);

        $this->assertSame(['Missed Follow Up', 'Late Reply'], $report['pending']->pluck('name')->all());
        $this->assertSame('Now · AI', $report['pending']->last()['next']);
        $this->assertSame(2, $report['cras']->first()['notCatered']);
        $dec4 = $report['days']->first(fn (array $day) => $day['date']->toDateString() === '2026-12-04');
        $this->assertSame([2, 1], [$dec4['late'], $dec4['lateOpen']]);
    }

    public function test_the_cvr_check_shows_orders_from_texts_missing_on_the_cvr_tracker(): void
    {
        $tagged = $this->text('09170000001', 'Tagged', '2026-12-03 09:00');
        $this->reply($tagged, 'yes', SmsReply::YES, '2026-12-03 10:00', handled: true);
        $tagged->update(['reordered_at' => now()]);
        $this->ordered('09170000001', '2026-12-04 10:00', 998);
        $untagged = $this->text('09170000002', 'Untagged', '2026-12-03 09:00');
        $this->reply($untagged, 'yes', SmsReply::YES, '2026-12-03 10:00', handled: true);
        $untagged->update(['reordered_at' => now()]);
        $this->ordered('09170000002', '2026-12-04 11:00', 500, type: '');
        $this->ordered('09170000009', '2026-12-04 12:00', 700);

        $row = $this->report($this->anna)['cvr']->first();

        $this->assertSame([1, 2, 3, 2, 1], [$row['pancake'], $row['texts'], $row['total'], $row['tracker'], $row['off']]);
        $this->assertSame(['Untagged'], $row['missing']->pluck('name')->all());
    }

    public function test_someone_who_sees_every_cra_picks_one_and_a_cra_only_sees_her_own(): void
    {
        $mika = $this->cra('Mika', ['exclusive_from' => '2026-11-01']);
        $this->anna->update(['exclusive_from' => '2026-11-01']);
        $this->text('09170000001', 'Annas', '2026-12-04 09:00');
        $this->text('09170000002', 'Mikas', '2026-12-04 09:00', cra: $mika);
        $admin = User::create(['email' => 'admin@example.com', 'display_name' => 'Boss', 'role_id' => Role::firstWhere('slug', Role::SUPER_ADMIN)->id, 'is_active' => true]);

        $names = fn (Collection $rows) => $rows->map(fn (array $row) => $row['user']->display_name)->all();
        // An empty ?cra= is All CRAs (no CRA filled in by the tracker).
        $this->assertSame(['Anna', 'Mika'], $names($this->report($admin, ['cra' => ''])['cras']));
        $this->assertSame(['Mika'], $names($this->report($admin, ['cra' => $mika->id])['cras']));
        $this->assertSame(['Anna'], $names($this->report($this->anna, ['cra' => $mika->id])['cras']));
    }
}
