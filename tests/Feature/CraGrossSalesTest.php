<?php

namespace Tests\Feature;

use App\Models\ActualIncomeInput;
use App\Models\ActualIncomeLock;
use App\Models\ActualIncomeStatement;
use App\Models\CraGrossSale;
use App\Models\MonthlyCostRow;
use App\Models\PancakeOrder;
use App\Models\Role;
use App\Models\User;
use App\Services\ActualIncome;
use App\Services\LeadGenerator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CraGrossSalesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-12 10:00', 'Asia/Manila'));
    }

    private function user(string $name, string $role): User
    {
        return User::create([
            'email' => str_replace(' ', '', strtolower($name)).'@example.com', 'display_name' => $name,
            'role_id' => Role::firstWhere('slug', $role)->id, 'is_active' => true,
        ]);
    }

    /**
     * A CRA's card on a month taken from the CRD Sales Report sheet.
     */
    private function sheet(string $month, User $cra, float $gross, float $net): void
    {
        ActualIncomeStatement::create(['month' => $month, 'user_id' => $cra->id, 'figures' => ['gross' => $gross, 'net_income' => $net]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function page(array $query = []): array
    {
        $supervisor = User::firstWhere('email', 'sup@example.com') ?? $this->user('Sup', Role::CRA_SUPERVISOR);

        return $this->actingAs($supervisor)
            ->get(route('cra-gross-sales.index', ['year' => 2026, ...$query]))->assertOk()->viewData('data');
    }

    public function test_each_month_shows_the_cras_actual_income_card(): void
    {
        $joanna = $this->user('Joanna Rose', Role::CRA);
        $regina = $this->user('Regina', Role::CRA);
        $sharie = $this->user('Sharie', Role::CRA);
        $sharie->update(['is_active' => false]);
        $this->sheet('2026-01-01', $joanna, 733282, 292860.75);
        $this->sheet('2026-01-01', $regina, 689904, 100000);
        $this->sheet('2026-06-01', $sharie, 116783, -85261.84);
        // October is filled from orders; a typed Gross on Joanna's card.
        ActualIncomeInput::create(['month' => '2026-10-01', 'user_id' => $joanna->id, 'field' => 'gross', 'amount' => 500000]);

        $data = $this->page();

        $this->assertSame(['gross' => 733282.0, 'net' => 292860.75], $data['cras'][$joanna->id]['months'][0]);
        $this->assertSame(['gross' => 116783.0, 'net' => -85261.84], $data['cras'][$sharie->id]['months'][5]);
        $october = app(ActualIncome::class)->month(LeadGenerator::crasOfMonth(CarbonImmutable::parse('2026-10-01')), CarbonImmutable::parse('2026-10-01'))['cras'][$joanna->id];
        $this->assertSame(500000.0, $data['cras'][$joanna->id]['months'][9]['gross']);
        $this->assertEqualsWithDelta($october['net_income'], $data['cras'][$joanna->id]['months'][9]['net'], 0.01);
        // No card that month (February, before cards were filled from orders), or a month still to come.
        $this->assertNull($data['cras'][$joanna->id]['months'][1]);
        $this->assertNull($data['cras'][$sharie->id]['months'][6]);
        $this->assertNull($data['cras'][$joanna->id]['months'][11]);
    }

    public function test_a_sheet_month_keeps_the_figures_typed_on_the_page(): void
    {
        $joanna = $this->user('Joanna Rose', Role::CRA);
        $lhea = $this->user('Lhea', Role::CRA);
        $this->sheet('2026-06-01', $joanna, 630014, 157290);
        $this->sheet('2026-06-01', $lhea, 3000, 2169);
        CraGrossSale::create(['month' => '2026-06-01', 'user_id' => $joanna->id, 'gross' => 630014, 'net' => 238525]);
        // Only Gross typed: Net Income stays the card's.
        CraGrossSale::create(['month' => '2026-06-01', 'user_id' => $lhea->id, 'gross' => 83399, 'net' => null]);
        // A month filled from orders follows Actual Income, not what was typed.
        ActualIncomeInput::create(['month' => '2026-10-01', 'user_id' => $joanna->id, 'field' => 'gross', 'amount' => 500000]);
        CraGrossSale::create(['month' => '2026-10-01', 'user_id' => $joanna->id, 'gross' => 1, 'net' => 1]);

        $data = $this->page();

        $this->assertSame(['gross' => 630014.0, 'net' => 238525.0], $data['cras'][$joanna->id]['months'][5]);
        $this->assertSame(['gross' => 83399.0, 'net' => 2169.0], $data['cras'][$lhea->id]['months'][5]);
        $this->assertSame(500000.0, $data['cras'][$joanna->id]['months'][9]['gross']);
    }

    public function test_a_locked_month_shows_its_locked_copy(): void
    {
        $joanna = $this->user('Joanna Rose', Role::CRA);
        $this->sheet('2026-07-01', $joanna, 606647, 63214);
        $july = CarbonImmutable::parse('2026-07-01');
        ActualIncomeLock::create(['month' => $july, 'cards' => ActualIncome::snapshot(app(ActualIncome::class)->month(collect([$joanna]), $july))]);
        ActualIncomeStatement::query()->update(['figures' => ['gross' => 1, 'net_income' => 1]]);

        $this->assertSame(['gross' => 606647.0, 'net' => 63214.0], $this->page()['cras'][$joanna->id]['months'][6]);
    }

    public function test_net_income_and_acb_count_only_months_below_250k(): void
    {
        // Sheet months only: no month filled from orders this year.
        config(['actual_income.filled_from' => '2027-01-01']);
        $joanna = $this->user('Joanna Rose', Role::CRA);
        $regina = $this->user('Regina', Role::CRA);
        $this->sheet('2026-01-01', $joanna, 700000, 200000);
        $this->sheet('2026-02-01', $joanna, 700000, 292860.75);
        $this->sheet('2026-03-01', $joanna, 700000, -50000);
        $this->sheet('2026-05-01', $joanna, 700000, 250000);
        $this->sheet('2026-06-01', $joanna, 700000, 300000);
        $this->sheet('2026-01-01', $regina, 500000, 100000);

        $data = $this->page();

        // Gross adds every month; Net Income only the months below 250k, negative ones too.
        $this->assertSame(['gross' => 3500000.0, 'net' => 150000.0], $data['cras'][$joanna->id]['year']);
        $this->assertSame([true, false, true, false, false, false], array_slice($data['counted'][$joanna->id], 0, 6));
        $this->assertSame(2100.0, $data['acb'][$joanna->id]);
        $this->assertSame(['gross' => 4000000.0, 'net' => 250000.0], $data['year']);
        $this->assertSame(3500.0, $data['acbTotal']);
    }

    public function test_the_ai_engineer_supervisor_and_manager_get_the_department_net_income_times_their_rate(): void
    {
        // Sheet months only: no month filled from orders this year.
        config(['actual_income.filled_from' => '2027-01-01']);
        MonthlyCostRow::factory()->create(['position' => 'Junior AI Engineer - for Automation', 'name' => 'Kristine Labayan']);
        MonthlyCostRow::factory()->create(['position' => 'Customer Retention Supervisor', 'name' => 'Joanne Karen Maclang']);
        MonthlyCostRow::factory()->create(['position' => 'Customer Retention Manager', 'name' => 'Oliver Alejandro']);
        $joanna = $this->user('Joanna Rose', Role::CRA);
        foreach (['2026-01-01', '2026-02-01', '2026-03-01', '2026-04-01', '2026-05-01', '2026-06-01', '2026-07-01'] as $month) {
            $this->sheet($month, $joanna, 600000, 249999);
        }

        // Below ₱2M: the AI Engineer at 0.35%.
        $leaders = collect($this->page()['leaders'])->keyBy('title');
        $this->assertSame(['name' => 'Kristine Labayan', 'title' => 'AI Engineer', 'rate' => 0.0035, 'acb' => round(1749993 * 0.0035, 2)], $leaders['AI Engineer']);
        $this->assertSame([0.014, round(1749993 * 0.014, 2)], [$leaders['Supervisor']['rate'], $leaders['Supervisor']['acb']]);
        $this->assertSame('Oliver Alejandro', $leaders['Manager']['name']);

        // From ₱2M: 0.7%, and no higher.
        $this->sheet('2026-08-01', $joanna, 600000, 249999);
        $this->sheet('2026-09-01', $joanna, 600000, 249999);
        $this->sheet('2026-10-01', $joanna, 600000, 249999);
        $this->sheet('2026-11-01', $joanna, 600000, 249999);
        $leaders = collect($this->page()['leaders'])->keyBy('title');
        $this->assertSame([0.007, round(2749989 * 0.007, 2)], [$leaders['AI Engineer']['rate'], $leaders['AI Engineer']['acb']]);
        $this->assertSame(0.014, $leaders['Manager']['rate']);
    }

    public function test_the_top_seller_is_the_cra_with_the_most_gross_sales_and_the_goal_is_250k_a_month(): void
    {
        $joanna = $this->user('Joanna Rose', Role::CRA);
        $regina = $this->user('Regina', Role::CRA);
        // Regina sells more in February though Joanna keeps more Net Income.
        $this->sheet('2026-02-01', $joanna, 601167, 300000);
        $this->sheet('2026-02-01', $regina, 677181, 100000);

        // March: no Gross Sales at all, so no top seller.
        $this->sheet('2026-03-01', $joanna, 0, -61464);

        $response = $this->actingAs($this->user('Sup', Role::CRA_SUPERVISOR))->get(route('cra-gross-sales.index', ['year' => 2026]));

        $this->assertSame($regina->id, $response->viewData('data')['top'][1]);
        $this->assertNull($response->viewData('data')['top'][2]);
        $this->assertNull($response->viewData('data')['top'][0]);
        $this->assertSame(250000.0, $response->viewData('goal'));
    }

    private function order(string $id, string $seller, string $day, float $price, array $extra = []): void
    {
        PancakeOrder::forceCreate(['pancake_order_id' => $id, 'seller_name' => $seller, 'ordered_on' => $day, 'total_price' => $price, ...$extra]);
    }

    public function test_orders_and_aov_come_from_the_cras_pos_orders(): void
    {
        $july = $this->user('July Ann', Role::CRA);
        $july->update(['pancake_name' => 'CRD JULY ANN']);
        $lhea = $this->user('Lhea', Role::CRA);
        $lhea->update(['pancake_name' => 'CRD LHEI']);
        // Her own account and her other account (CRD JULY DE LOS SANTOS); a canceled order counts, Shecom's amount first.
        $this->order('1', 'CRD JULY ANN', '2026-03-02', 1000);
        $this->order('2', 'CRD July de los Santos', '2026-03-20', 900, ['total_discount' => 100]);
        $this->order('3', 'CRD JULY ANN', '2026-03-21', 999, ['status' => 6, 'shecom_sales' => 800]);
        // Left out: deleted, no CRD product, another year.
        $this->order('4', 'CRD JULY ANN', '2026-03-22', 5000, ['status' => 7]);
        $this->order('5', 'CRD JULY ANN', '2026-03-23', 5000, ['non_crd' => true]);
        $this->order('6', 'CRD JULY ANN', '2025-03-23', 5000);
        // Lhea's FSD account counts only from her CRD start (2026-07-29).
        $this->order('7', 'LHEA GATDULA', '2026-07-28', 700);
        $this->order('8', 'LHEA GATDULA', '2026-07-29', 1000);
        $this->order('9', 'CRD LHEI', '2026-08-05', 900);

        $response = $this->actingAs($this->user('Sup', Role::CRA_SUPERVISOR))->get(route('cra-gross-sales.index', ['year' => 2026, 'show' => 'orders']));
        $data = $response->viewData('data');

        $this->assertSame(['orders' => 3, 'sales' => 2800.0], $data['pos'][$july->id]['months'][2]);
        $this->assertSame(['orders' => 1, 'sales' => 1000.0], $data['pos'][$lhea->id]['months'][6]);
        $this->assertSame(['orders' => 2, 'sales' => 1900.0], $data['pos'][$lhea->id]['year']);
        $this->assertSame(['orders' => 5, 'sales' => 4700.0], $data['posYear']);
        $this->assertNull($data['pos'][$july->id]['months'][3]);
        $this->get(route('cra-gross-sales.index', ['year' => 2026, 'show' => 'aov']))->assertSee('933.33');
    }

    public function test_the_page_is_read_only_and_a_cra_cannot_see_it(): void
    {
        $joanna = $this->user('Joanna Rose', Role::CRA);

        $this->actingAs($this->user('Sup', Role::CRA_SUPERVISOR))->get(route('cra-gross-sales.index', ['year' => 2026]))
            ->assertOk()->assertDontSee('>Edit</a>', false);
        $this->actingAs($joanna)->get(route('cra-gross-sales.index'))->assertForbidden();
    }
}
