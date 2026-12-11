<?php

namespace Tests\Feature;

use App\Models\PancakeOrder;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReportSummaryQuickViewTest extends TestCase
{
    use RefreshDatabase;

    private User $supervisor;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        // Today is Fri, Oct 9: week 2 (Oct 8–14) of October, 2 days in.
        $this->travelTo(CarbonImmutable::parse('2026-10-09 18:00', 'Asia/Manila'));
        $this->withoutDefer();
        $this->supervisor = User::create(['email' => 'sup@example.com', 'role_id' => Role::firstWhere('slug', Role::CRA_SUPERVISOR)->id, 'is_active' => true]);
        foreach ([['Lhea', 'CRD Lhei'], ['Regina', 'CRD Rej Vergara']] as [$name, $pancake]) {
            User::create([
                'email' => strtolower($name).'@example.com', 'display_name' => $name, 'pancake_name' => $pancake,
                'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true,
            ]);
        }

        $this->order('CRD LHEI', PancakeOrder::BROADCAST, 1000, '2026-10-01');
        $this->order('CRD LHEI', PancakeOrder::SEGMENTATION, 2000, '2026-10-01');
        $this->order('CRD REJ VERGARA', PancakeOrder::SEGMENTATION, 3000, '2026-10-02');
        $this->order('CRD LHEI', PancakeOrder::BROADCAST, 4000, '2026-10-05');
        $this->order('CRD REJ VERGARA', PancakeOrder::BROADCAST, 6000, '2026-10-08');
        $this->order('CRD LHEI', PancakeOrder::SEGMENTATION, 2500, '2026-10-09');
    }

    private function order(string $seller, string $type, float $total, string $day): void
    {
        $this->seq++;
        PancakeOrder::create([
            'pancake_order_id' => "P{$this->seq}", 'ordered_on' => $day, 'ordered_at' => $day.' 02:00:00', 'seller_name' => $seller,
            'customer_name' => "Buyer {$this->seq}", 'page_name' => 'Sinuxyl Nasal Spray', 'status' => 2, 'total_price' => $total, 'conversion_type' => $type,
        ]);
    }

    public function test_daily_compares_two_days_and_charts_the_14_days_up_to_the_later_one(): void
    {
        $response = $this->actingAs($this->supervisor)
            ->getJson(route('report-summary.quick-view', ['mode' => 'daily', 'a' => '2026-10-09', 'b' => '2026-10-08']))
            ->assertOk()
            ->assertJsonPath('a.label', 'Today, Fri Oct 9 (so far)')
            ->assertJsonPath('b.label', 'Yesterday, Thu Oct 8')
            ->assertJsonPath('a.figures.gross', 2500)
            ->assertJsonPath('a.figures.orders', 1)
            ->assertJsonPath('b.figures.gross', 6000)
            ->assertJsonPath('b.figures.aov', 6000);

        $series = $response->json('series');
        $this->assertCount(14, $series);
        $this->assertSame(['2026-09-26', '2026-10-09'], [$series[0]['date'], $series[13]['date']]);
        $this->assertSame(1000 + 2000, (int) collect($series)->firstWhere('date', '2026-10-01')['figures']['gross']);
    }

    public function test_a_closed_daily_view_loads_only_its_two_days(): void
    {
        $this->actingAs($this->supervisor)
            ->getJson(route('report-summary.quick-view', ['mode' => 'daily', 'a' => '2026-10-05', 'b' => '2026-10-01', 'series' => 0]))
            ->assertOk()
            ->assertJsonPath('series', [])
            ->assertJsonPath('a.label', 'Mon, Oct 5')
            ->assertJsonPath('a.figures.gross', 4000)
            ->assertJsonPath('b.figures.orders', 2);
    }

    public function test_weekly_sets_this_week_so_far_beside_the_same_days_of_the_other_week(): void
    {
        $response = $this->actingAs($this->supervisor)
            ->getJson(route('report-summary.quick-view', ['mode' => 'weekly', 'a' => '2026-10-08', 'b' => '2026-10-01']))
            ->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('a.label', 'Week 2 · Oct 8–9 so far')
            ->assertJsonPath('a.partial', true)
            ->assertJsonPath('a.figures.gross', 8500)
            // Week 1 is cut to Oct 1–2, so Oct 5 is left out of its figures but still drawn day by day.
            ->assertJsonPath('b.label', 'Week 1 · Oct 1–2')
            ->assertJsonPath('b.cut', true)
            ->assertJsonPath('b.range', 'Oct 1–7')
            ->assertJsonPath('b.figures.gross', 6000)
            ->assertJsonPath('b.figures.orders', 3);

        $this->assertCount(2, $response->json('a.days'));
        $this->assertCount(7, $response->json('b.days'));
    }

    public function test_two_whole_weeks_compare_in_full(): void
    {
        $this->actingAs($this->supervisor)
            ->getJson(route('report-summary.quick-view', ['mode' => 'weekly', 'a' => '2026-10-01', 'b' => '2026-09-22']))
            ->assertOk()
            ->assertJsonPath('count', 7)
            ->assertJsonPath('a.label', 'Week 1 · Oct 1–7')
            ->assertJsonPath('a.cut', false)
            ->assertJsonPath('a.figures.gross', 10000)
            ->assertJsonPath('b.label', 'Week 4 · Sep 22–28')
            ->assertJsonPath('b.figures.gross', 0);
    }

    public function test_the_page_opens_each_quick_view_on_the_one_before(): void
    {
        $this->actingAs($this->supervisor)->get(route('report-summary.index'))->assertOk()
            ->assertViewHas('quickWeekA', '2026-10-08')
            ->assertViewHas('quickWeekB', '2026-10-01')
            ->assertSee('Week 2 · Oct 8–14 (so far)')
            ->assertSee('data-quick-view="daily"', false)
            ->assertSee('value="2026-10-09"', false)
            ->assertSee('value="2026-10-08"', false);

        // In Week 1, last week is the month before's Week 4, listed for that.
        $this->actingAs($this->supervisor)->get(route('report-summary.index', ['month' => '2026-10', 'week' => 1]))->assertOk()
            ->assertViewHas('quickWeekA', '2026-10-01')
            ->assertViewHas('quickWeekB', '2026-09-22')
            ->assertViewHas('quickWeeks', fn (array $weeks) => $weeks[0]['label'] === 'Week 4 · Sep 22–28' && $weeks[3]['disabled'] === true);
    }

    public function test_quick_view_has_no_date_filter_of_its_own_and_follows_the_sections(): void
    {
        // Opens on today vs yesterday and this week vs last week, with no picker of its own.
        $this->actingAs($this->supervisor)->get(route('report-summary.index'))->assertOk()
            ->assertSee('<input type="hidden" data-qv-field="a" value="2026-10-09">', false)
            ->assertSee('<input type="hidden" data-qv-field="b" value="2026-10-08">', false)
            ->assertSee('<input type="hidden" data-qv-field="a" value="2026-10-08">', false)
            ->assertSee('<input type="hidden" data-qv-field="b" value="2026-10-01">', false)
            ->assertDontSee('<select data-qv-field', false)
            ->assertDontSee('type="date" data-qv-field', false);

        // A picked day, or the last day of a range, against the day before it.
        $this->actingAs($this->supervisor)->get(route('report-summary.index', ['date' => '2026-10-01', 'to' => '2026-10-03']))->assertOk()
            ->assertSee('<input type="hidden" data-qv-field="a" value="2026-10-03">', false)
            ->assertSee('<input type="hidden" data-qv-field="b" value="2026-10-02">', false);
    }

    public function test_days_after_today_are_refused(): void
    {
        $this->actingAs($this->supervisor)
            ->getJson(route('report-summary.quick-view', ['mode' => 'daily', 'a' => '2026-10-10', 'b' => '2026-10-08']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('a');
    }
}
