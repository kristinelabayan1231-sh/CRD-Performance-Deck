<?php

namespace Tests\Feature;

use App\Models\ExclusiveListLead;
use App\Models\ExclusiveRemovedLead;
use App\Models\Lead;
use App\Models\PancakeOrder;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\ExclusiveLeads;
use App\Services\LeadGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * From leftover_split_from a month's target is half leftovers carried into its first day (the oldest; the extra untouched
 * ones go back to the pool for the month) and half new leads spread evenly over its days, the calendar showing each day
 * at the quota with leftovers filling it.
 */
class ExclusiveLeftoverSplitTest extends TestCase
{
    use RefreshDatabase;

    private User $joanna;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-27 09:00', 'Asia/Manila'));
        config([
            'services.shecom.key' => 'test-key',
            'exclusive_leads.quota_overrides' => [],
            'exclusive_leads.build_from' => '2026-11-01',
            'exclusive_leads.keep_listed_before' => null,
            'exclusive_leads.daily_quota' => 4,
            'exclusive_leads.month_target' => 10,
            'exclusive_leads.leftover_share_percent' => 50,
            'exclusive_leads.leftover_split_from' => '2026-11-01',
            'exclusive_leads.auto_hold' => 0,
        ]);
        Product::create(['name' => 'Pterygium', 'srp' => 499]);
        $this->joanna = User::create([
            'email' => 'joanna@example.com', 'display_name' => 'Joanna Rose', 'pancake_name' => 'CRD ANNA PACLIBARE 2',
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true, 'exclusive_from' => '2026-10-01',
        ]);
    }

    private function lead(string $day, ?User $cra = null, array $extra = []): Lead
    {
        $this->seq++;

        return Lead::create([
            'order_id' => (string) (9000 + $this->seq), 'customer_name' => 'C'.$this->seq, 'phone_number' => '09170000'.str_pad((string) $this->seq, 3, '0', STR_PAD_LEFT),
            'product_name' => 'Pterygium', 'qty' => 1, 'delivered_date' => '2026-06-01', 'consumption_days' => 30,
            'est_out_of_stock_date' => $day, 'listed_on' => $day, 'lead_type' => Lead::TYPE_FSD, 'assigned_to' => $cra?->id, ...$extra,
        ]);
    }

    /**
     * A lead of hers first listed on $firstDay and carried into the month's first day (Nov 1) as a leftover.
     */
    private function carried(string $firstDay, array $extra = []): Lead
    {
        $lead = $this->lead('2026-11-01', $this->joanna, $extra);
        // Plain dates, as the list builder writes them.
        ExclusiveListLead::insert([
            ['user_id' => $this->joanna->id, 'list_date' => $firstDay, 'lead_id' => $lead->id, 'source' => ExclusiveLeads::FSA],
            ['user_id' => $this->joanna->id, 'list_date' => '2026-11-01', 'lead_id' => $lead->id, 'source' => ExclusiveLeads::LEFTOVER],
        ]);

        return $lead;
    }

    private function handledBy(User $cra, Lead $lead): void
    {
        foreach ([1, 2] as $ignored) {
            PancakeOrder::create(['pancake_order_id' => 'H'.++$this->seq, 'ordered_on' => '2026-08-01', 'ordered_at' => '2026-08-01 02:00:00',
                'seller_name' => $cra->pancake_name, 'phone_key' => LeadGenerator::normalizePhone($lead->phone_number), 'status' => 3, 'total_price' => 300]);
        }
    }

    public function test_leftovers_past_the_share_go_back_to_the_pool_oldest_stay_and_worked_ones_stay(): void
    {
        $kept = collect(['2026-10-20', '2026-10-21', '2026-10-22', '2026-10-23', '2026-10-24'])->map(fn (string $day) => $this->carried($day));
        $extraWorked = $this->carried('2026-10-25', ['contact_time' => '10:00']);
        $extraUntouched = $this->carried('2026-10-26');

        $released = app(ExclusiveLeads::class)->capLeftovers($this->joanna, CarbonImmutable::parse('2026-11-27'));

        $this->assertSame(1, $released);
        $this->assertNull($extraUntouched->fresh()->assigned_to);
        $this->assertSame($this->joanna->id, $extraWorked->fresh()->assigned_to);
        $kept->each(fn (Lead $lead) => $this->assertSame($this->joanna->id, $lead->fresh()->assigned_to));
        $this->assertTrue(ExclusiveRemovedLead::where('lead_id', $extraUntouched->id)->where('via', ExclusiveRemovedLead::VIA_CAP)->exists());
        // Running it again changes nothing.
        $this->assertSame(0, app(ExclusiveLeads::class)->capLeftovers($this->joanna, CarbonImmutable::parse('2026-11-27')));
    }

    public function test_no_leftovers_are_let_go_before_the_split_starts(): void
    {
        config(['exclusive_leads.leftover_split_from' => '2026-12-07']);
        foreach (range(20, 26) as $day) {
            $this->carried("2026-10-{$day}");
        }

        $this->assertSame(0, app(ExclusiveLeads::class)->capLeftovers($this->joanna, CarbonImmutable::parse('2026-11-27')));
        $this->assertSame(7, Lead::where('assigned_to', $this->joanna->id)->count());
    }

    public function test_new_leads_spread_over_the_days_left_and_leftovers_fill_the_calendar_day(): void
    {
        // 2 leftovers carried in: the month's new leads are 10 - 2 = 8, over Nov 27-30 (4 days) = 2 a day.
        $this->carried('2026-10-20');
        $this->carried('2026-10-21');
        foreach (range(1, 5) as $ignored) {
            $this->handledBy($this->joanna, $this->lead('2026-11-27'));
        }

        app(ExclusiveLeads::class)->syncCra($this->joanna->fresh(), CarbonImmutable::parse('2026-11-27'));

        $sources = collect(app(ExclusiveLeads::class)->sourcesFor($this->joanna, CarbonImmutable::parse('2026-11-27'))->all());
        $this->assertSame(2, $sources->reject(fn (string $source) => $source === ExclusiveLeads::LEFTOVER)->count());
        $this->assertSame(2, $sources->filter(fn (string $source) => $source === ExclusiveLeads::LEFTOVER)->count());

        $month = app(ExclusiveLeads::class)->month($this->joanna->fresh(), CarbonImmutable::parse('2026-11-01'));
        $days = collect($month['days'])->keyBy('date');
        // 2 new + 2 leftovers fill the day's 4.
        $this->assertSame([2, 4], [$days['2026-11-27']['new'], $days['2026-11-27']['day_leads']]);
        // Days ahead show the full day; the plan reaches the target.
        $this->assertSame(4, $days['2026-11-28']['quota']);
        $this->assertSame(10, $month['planned']['leads']);
    }
}
