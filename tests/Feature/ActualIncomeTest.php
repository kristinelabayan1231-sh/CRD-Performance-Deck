<?php

namespace Tests\Feature;

use App\Models\ActualIncomeInput;
use App\Models\ActualIncomeStatement;
use App\Models\MonthlyCostRow;
use App\Models\PancakeOrder;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\ActualIncome;
use App\Services\DailyIncomeStatement;
use App\Services\LeadGenerator;
use App\Services\MonthlyMni;
use App\Support\ProductGroups;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class ActualIncomeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-11 10:00', 'Asia/Manila'));
    }

    private function user(string $name, string $role): User
    {
        return User::create([
            'email' => str_replace(' ', '', strtolower($name)).'@example.com', 'display_name' => $name,
            'role_id' => Role::firstWhere('slug', $role)->id, 'is_active' => true,
        ]);
    }

    /**
     * @return Collection<int, User>
     */
    private function fiveCras(): Collection
    {
        return collect(['Regina', 'July Ann', 'Joanna Rose', 'Lhea', 'Rose-An'])->map(fn (string $name) => $this->user($name, Role::CRA));
    }

    /**
     * @param  array<string, float>  $amounts
     */
    private function type(?User $cra, array $amounts): void
    {
        foreach ($amounts as $field => $amount) {
            ActualIncomeInput::create(['month' => '2026-11-01', 'user_id' => $cra?->id, 'field' => $field, 'amount' => $amount]);
        }
    }

    public function test_cards_follow_the_crd_sheets_formulas(): void
    {
        // The CRD sheet: Joanna's typed figures and the CRD's typed amounts, shared over 5 CRAs. (Without the Nov 1–2
        // sheet product costs, which would fill the other CRAs' Product Cost as on the Daily I.S.)
        Setting::where('key', DailyIncomeStatement::PRODUCT_COST_OVERRIDES_KEY)->delete();
        $cras = $this->fiveCras();
        $joanna = $cras[2];
        $this->type($joanna, ['orders' => 510, 'gross' => 429688, 'cancelled' => 28186, 'returns' => 35476, 'delivered' => 366026, 'product_cost' => 50827]);
        $this->type($cras[0], ['orders' => 490, 'gross' => 400000, 'delivered' => 350000]);
        $this->type(null, ['tax' => 100000, 'advertising' => 967246.48, 'ads_vat' => 3266.94, 'product_research' => 500, 'communication' => 600, 'misc' => 7000]);
        // Another month's amounts are left out.
        ActualIncomeInput::create(['month' => '2026-10-01', 'user_id' => $joanna->id, 'field' => 'orders', 'amount' => 999]);

        $data = $this->actingAs($this->user('Sup', Role::CRA_SUPERVISOR))->get(route('actual-income.index', ['month' => '2026-11']))
            ->assertSee('Actual Income')
            ->viewData('data');

        $card = array_map(fn ($value) => is_float($value) ? round($value, 2) : $value, $data['cras'][$joanna->id]);
        $this->assertSame([
            'orders' => 510.0, 'conversion' => null, 'aov' => 842.53, 'unfulfilled' => 0.0, 'tax' => 20000.0,
            'gross_profit' => 295199.0, 'advertising' => 193449.3, 'ads_vat' => 653.39, 'shipping' => 38250.0, 'cod' => 7320.52, 'fulfillment' => 12750.0,
            'product_research' => 166.67, 'selling' => 252589.87, 'income_before_opex' => 42609.13, 'communication' => 120.0, 'misc' => 1400.0,
        ], array_intersect_key($card, array_flip(['orders', 'conversion', 'aov', 'unfulfilled', 'tax', 'gross_profit', 'advertising',
            'ads_vat', 'shipping', 'cod', 'fulfillment', 'product_research', 'selling', 'income_before_opex', 'communication', 'misc'])));
        // Salaries to Government Benefits come from the 1M Monthly MNI.
        $mni = app(MonthlyMni::class)->for($cras, CarbonImmutable::parse('2026-11-01'), '1m')['cras'][$joanna->id];
        $this->assertSame([$mni['salaries'], $mni['thirteenth_month'], $mni['sil'], $mni['gov_benefits']],
            array_values(array_intersect_key($data['cras'][$joanna->id], array_flip(['salaries', 'thirteenth_month', 'sil', 'gov_benefits']))));
        $this->assertEqualsWithDelta(295199 - 252589.87 - $card['operating'], $card['net_income'], 0.01);

        // The CRD card adds up the CRA cards and keeps its own typed amounts.
        $department = $data['department'];
        $this->assertSame(1000.0, $department['orders']);
        $this->assertSame(829688.0, $department['gross']);
        $this->assertSame(75000.0, $department['shipping']);
        $this->assertSame(100000.0, $department['tax']);
        $this->assertSame(500.0, $department['product_research']);
        $this->assertSame(716026.0 - 100000 - 50827, $department['gross_profit']);
    }

    public function test_a_supervisor_saves_and_clears_amounts_on_the_cards(): void
    {
        $joanna = $this->fiveCras()[2];
        $supervisor = $this->user('Sup', Role::CRA_SUPERVISOR);

        $this->actingAs($supervisor)->putJson(route('actual-income.update'), ['month' => '2026-11', 'cra' => $joanna->id, 'field' => 'orders', 'value' => 510])->assertOk();
        $this->actingAs($supervisor)->putJson(route('actual-income.update'), ['month' => '2026-11', 'cra' => null, 'field' => 'tax', 'value' => 100000])->assertOk();
        $this->actingAs($supervisor)->putJson(route('actual-income.update'), ['month' => '2026-11', 'cra' => $joanna->id, 'field' => 'orders', 'value' => 520])->assertOk();

        $this->assertDatabaseCount('actual_income_inputs', 2);
        $this->assertDatabaseHas('actual_income_inputs', ['user_id' => $joanna->id, 'field' => 'orders', 'amount' => 520, 'updated_by' => $supervisor->id]);
        $this->assertDatabaseHas('actual_income_inputs', ['user_id' => null, 'field' => 'tax', 'amount' => 100000]);

        $this->actingAs($supervisor)->putJson(route('actual-income.update'), ['month' => '2026-11', 'cra' => null, 'field' => 'tax', 'value' => null])->assertOk();

        $this->assertDatabaseMissing('actual_income_inputs', ['field' => 'tax']);
    }

    public function test_a_line_worked_out_on_a_card_cannot_be_typed_there(): void
    {
        $joanna = $this->fiveCras()[2];

        // Tax Allocation is the CRD's ÷ CRAs on a CRA card; Gross Sales adds up the CRA cards on the CRD card.
        $this->actingAs($this->user('Sup', Role::CRA_SUPERVISOR))
            ->putJson(route('actual-income.update'), ['month' => '2026-11', 'cra' => $joanna->id, 'field' => 'tax', 'value' => 5])
            ->assertUnprocessable();
        $this->putJson(route('actual-income.update'), ['month' => '2026-11', 'cra' => null, 'field' => 'gross', 'value' => 5])
            ->assertUnprocessable();

        $this->assertDatabaseCount('actual_income_inputs', 0);
    }

    public function test_a_cra_cannot_see_or_type_the_actual_income(): void
    {
        $joanna = $this->fiveCras()[2];

        $this->actingAs($joanna)->get(route('actual-income.index'))->assertForbidden();
        $this->actingAs($joanna)->putJson(route('actual-income.update'), ['month' => '2026-11', 'cra' => $joanna->id, 'field' => 'orders', 'value' => 1])->assertForbidden();

        $this->assertDatabaseCount('actual_income_inputs', 0);
    }

    public function test_months_open_read_only_and_edit_mode_is_for_the_supervisor(): void
    {
        $joanna = $this->fiveCras()[2];
        $supervisor = $this->user('Sup', Role::CRA_SUPERVISOR);

        $this->actingAs($supervisor)->get(route('actual-income.index', ['month' => '2026-11']))
            ->assertViewHas('canEdit', false)->assertSee('>Edit</a>', false)->assertDontSee('data-actual-income-input', false)
            ->assertSee('type="month" name="month" value="2026-11"', false);
        $this->get(route('actual-income.index', ['month' => '2026-11', 'edit' => 1]))
            ->assertViewHas('canEdit', true)->assertSee('>Done</a>', false)->assertSee('data-actual-income-input', false);

        // Someone who can view but not type gets no Edit button, even with ?edit=1.
        $viewer = $this->user('Viewer', Role::CRA);
        $viewer->role->update(['permissions' => ['actual_income.view']]);
        $this->actingAs($viewer)->get(route('actual-income.index', ['month' => '2026-11', 'edit' => 1]))
            ->assertViewHas('canEdit', false)->assertDontSee('>Edit</a>', false);
        $this->actingAs($viewer)->putJson(route('actual-income.update'), ['month' => '2026-11', 'cra' => $joanna->id, 'field' => 'orders', 'value' => 1])
            ->assertForbidden();
    }

    public function test_a_supervisor_types_over_a_line_of_a_month_from_the_sheet_and_its_totals_move_with_it(): void
    {
        $joanna = $this->fiveCras()[2];
        $sharie = $this->user('Sharie', Role::CRA);
        $sharie->update(['is_active' => false]);
        ActualIncomeStatement::create(['month' => '2026-01-01', 'user_id' => $joanna->id, 'figures' => [
            'orders' => 10, 'gross' => 10000, 'delivered' => 8000, 'unfulfilled' => 500, 'gross_profit' => 6000,
            'selling' => 1000, 'operating' => 2000, 'net_income' => 3000, 'aov' => 1000,
        ]]);
        ActualIncomeStatement::create(['month' => '2026-01-01', 'user_id' => $sharie->id, 'figures' => ['gross' => 100, 'net_income' => -5]]);
        $supervisor = $this->user('Sup', Role::CRA_SUPERVISOR);

        $this->actingAs($supervisor)->get(route('actual-income.index', ['month' => '2026-01', 'edit' => 1]))
            ->assertViewHas('canEdit', true)->assertSee('data-field="delivered"', false)->assertDontSee('data-field="net_income"', false);

        $put = fn (?int $cra, string $field, $value) => $this->actingAs($supervisor)
            ->putJson(route('actual-income.update'), ['month' => '2026-01', 'cra' => $cra, 'field' => $field, 'value' => $value]);
        $put($joanna->id, 'delivered', 8500)->assertOk();
        $put($joanna->id, 'rent', 300)->assertOk();
        $put($joanna->id, 'gross', 12000)->assertOk();
        // An inactive CRA's sheet card can be corrected too; a total can't be typed over.
        $put($sharie->id, 'gross', 200)->assertOk();
        $put($joanna->id, 'net_income', 1)->assertUnprocessable();

        $figures = ActualIncomeStatement::where('user_id', $joanna->id)->first()->figures;
        $this->assertEquals([8500, 12000, 2000, 6500, 1000, 2300, 3200, 1200, 300],
            [$figures['delivered'], $figures['gross'], $figures['unfulfilled'], $figures['gross_profit'], $figures['selling'],
                $figures['operating'], $figures['net_income'], $figures['aov'], $figures['rent']]);
        $this->assertEquals(200, ActualIncomeStatement::where('user_id', $sharie->id)->first()->figures['gross']);
        $this->assertDatabaseCount('actual_income_inputs', 0);
    }

    public function test_a_month_from_the_sheet_shows_its_cards_as_they_are(): void
    {
        $joanna = $this->fiveCras()[2];
        $sharie = $this->user('Sharie', Role::CRA);
        $sharie->update(['is_active' => false]);
        // January 2026 as in the sheet: its Shipping Fee and NET INCOME aren't what the formulas would give.
        ActualIncomeStatement::create(['month' => '2026-01-01', 'user_id' => null, 'figures' => ['gross' => 1952486, 'shipping' => 175132, 'net_income' => 758698.72]]);
        ActualIncomeStatement::create(['month' => '2026-01-01', 'user_id' => $joanna->id, 'figures' => [
            'orders' => 926, 'aov' => 800, 'gross' => 733282, 'cancelled' => 41000, 'shipping' => 66046, 'vat_on_cod' => 1072.09, 'packaging' => 0,
            'gross_profit' => 500000, 'selling' => 150000, 'net_income' => 292860.75,
        ]]);
        ActualIncomeStatement::create(['month' => '2026-01-01', 'user_id' => $sharie->id, 'figures' => ['gross' => 100, 'net_income' => -5]]);
        $supervisor = $this->user('Sup', Role::CRA_SUPERVISOR);

        $response = $this->actingAs($supervisor)->get(route('actual-income.index', ['month' => '2026-01']));

        $data = $response->viewData('data');
        $this->assertSame([$joanna->id, $sharie->id], $data['shown']->pluck('id')->sort()->values()->all());
        $this->assertSame([66046.0, 292860.75, 800.0], [$data['cras'][$joanna->id]['shipping'], $data['cras'][$joanna->id]['net_income'], $data['cras'][$joanna->id]['aov']]);
        $this->assertSame(758698.72, $data['department']['net_income']);
        // Income Before OPEX comes from the sheet's own totals.
        $this->assertSame(350000.0, $data['cras'][$joanna->id]['income_before_opex']);
        // A sheet-only line shows only when a card has an amount on it.
        $this->assertNotContains('Packaging Costs', array_column($data['lines'], 0));
        $this->assertFalse($response->viewData('canEdit'));
    }

    public function test_from_september_a_cras_order_lines_come_from_their_orders_and_a_typed_amount_replaces_one(): void
    {
        $regina = User::create(['email' => 'regina@example.com', 'display_name' => 'Regina', 'pancake_name' => 'CRD Rej Vergara',
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true]);
        ProductGroups::save([['name' => 'Sinuxyl', 'pages' => ['Sinuxyl Nasal Spray']]]);
        // Her November orders by status now: delivered, returned, canceled, shipped (on the way); a deleted one is left out.
        foreach ([[3, 1000], [5, 300], [6, 200], [2, 500], [7, 900]] as $n => [$status, $amount]) {
            PancakeOrder::create(['pancake_order_id' => (string) (1390000 + $n), 'ordered_on' => '2026-11-0'.($n + 2), 'ordered_at' => '2026-11-02 02:00:00',
                'seller_name' => 'CRD REJ VERGARA', 'customer_name' => 'Buyer', 'status' => $status, 'total_price' => $amount,
                'page_name' => 'Sinuxyl Nasal Spray', 'tags' => [], 'non_crd' => false]);
        }
        $supervisor = $this->user('Sup', Role::CRA_SUPERVISOR);
        $card = fn () => $this->actingAs($supervisor)->get(route('actual-income.index', ['month' => '2026-11']))->viewData('data')['cras'][$regina->id];

        $figures = $card();
        $this->assertSame([4.0, 2000.0, 200.0, 300.0, 1000.0, 500.0, 0.0],
            array_map(fn (string $key) => (float) $figures[$key], ['orders', 'gross', 'cancelled', 'returns', 'delivered', 'fulfilled', 'unfulfilled']));

        // A typed amount replaces the orders' one; clearing it goes back.
        $this->putJson(route('actual-income.update'), ['month' => '2026-11', 'cra' => $regina->id, 'field' => 'delivered', 'value' => 900])->assertOk();
        $this->assertSame(900.0, $card()['delivered']);
        $this->putJson(route('actual-income.update'), ['month' => '2026-11', 'cra' => $regina->id, 'field' => 'delivered', 'value' => null])->assertOk();
        $this->assertSame(1000.0, $card()['delivered']);

        // Before September the cards are only what was typed.
        $this->assertFalse(ActualIncome::isFilled(CarbonImmutable::parse('2026-08-01')));
        $this->assertTrue(ActualIncome::isFilled(CarbonImmutable::parse('2026-09-01')));
    }

    public function test_vat_on_cod_fee_is_typed_on_every_card_and_shows_its_percent_of_cancelled_sales(): void
    {
        $joanna = $this->fiveCras()[2];
        $this->type($joanna, ['gross' => 641993, 'cancelled' => 70641, 'vat_on_cod' => 1279.20]);
        $this->type(null, ['vat_on_cod' => 5000]);
        $supervisor = $this->user('Sup', Role::CRA_SUPERVISOR);

        $response = $this->actingAs($supervisor)->get(route('actual-income.index', ['month' => '2026-11']));
        $data = $response->viewData('data');
        // The CRD card keeps its own amount, not the CRAs' added up; it counts in Total Selling Costs.
        $this->assertSame([1279.20, 5000.0], [$data['cras'][$joanna->id]['vat_on_cod'], $data['department']['vat_on_cod']]);
        $this->assertEqualsWithDelta(1279.20 + $data['cras'][$joanna->id]['cod'] + $data['cras'][$joanna->id]['shipping']
            + $data['cras'][$joanna->id]['fulfillment'], $data['cras'][$joanna->id]['selling'], 0.01);
        // Its % is of Cancelled Sales (1,279.20 ÷ 70,641), not Gross Sales.
        $response->assertSee('1.81%');
        $this->putJson(route('actual-income.update'), ['month' => '2026-11', 'cra' => null, 'field' => 'vat_on_cod', 'value' => 6000])->assertOk();
    }

    public function test_a_locked_month_keeps_its_figures_until_the_supervisor_unlocks_it(): void
    {
        $cras = $this->fiveCras();
        $joanna = $cras[2];
        $this->type($joanna, ['orders' => 510, 'gross' => 429688, 'delivered' => 366026]);
        $this->type(null, ['tax' => 100000]);
        $supervisor = $this->user('Sup', Role::CRA_SUPERVISOR);
        $data = fn () => $this->actingAs($supervisor)->get(route('actual-income.index', ['month' => '2026-11']))->viewData('data');
        $before = $data();

        // Not locked yet: Gross Sales is highlighted, as it can still change.
        $this->actingAs($supervisor)->get(route('actual-income.index', ['month' => '2026-11']))
            ->assertSee("isn't locked yet", false)->assertSee('(not locked yet)');

        // Only the Supervisor (or Team Lead) locks.
        $this->actingAs($joanna)->post(route('actual-income.lock'), ['month' => '2026-11'])->assertForbidden();
        $this->actingAs($supervisor)->post(route('actual-income.lock'), ['month' => '2026-11'])->assertRedirect(route('actual-income.index', ['month' => '2026-11']));
        $this->assertDatabaseHas('actual_income_locks', ['locked_by' => $supervisor->id]);

        // Later changes don't move it, and it can't be edited.
        ActualIncomeInput::where('user_id', $joanna->id)->where('field', 'gross')->update(['amount' => 1]);
        $this->type($cras[0], ['orders' => 99]);
        $locked = $data();
        $this->assertSame([$before['cras'], $before['department']], [$locked['cras'], $locked['department']]);
        $this->assertSame($before['shown']->pluck('id')->all(), $locked['shown']->pluck('id')->all());
        $this->assertSame('Sup', $locked['locked']['by']);
        $this->get(route('actual-income.index', ['month' => '2026-11', 'edit' => 1]))
            ->assertViewHas('canEdit', false)->assertSee('Unlock')->assertDontSee('>Edit</a>', false)->assertDontSee('data-actual-income-input', false)
            ->assertDontSee("isn't locked yet", false)->assertDontSee('(not locked yet)');
        $this->putJson(route('actual-income.update'), ['month' => '2026-11', 'cra' => $joanna->id, 'field' => 'orders', 'value' => 1])->assertStatus(423);

        // Unlocked, it's worked out again.
        $this->delete(route('actual-income.unlock'), ['month' => '2026-11'])->assertRedirect();
        $this->assertSame(1.0, $data()['cras'][$joanna->id]['gross']);
        $this->assertNull($data()['locked']);
    }

    public function test_the_junior_ai_engineer_has_her_own_card_from_november_and_leaves_the_cras_shared_salaries(): void
    {
        $cras = $this->fiveCras();
        MonthlyCostRow::factory()->fixed(19500)->create(['user_id' => $cras[0]->id]);
        MonthlyCostRow::factory()->fixed(60000)->create(['position' => 'Customer Retention Manager']);
        $engineer = MonthlyCostRow::factory()->fixed(30000)->create(['position' => 'Junior AI Engineer - for Automation', 'name' => 'Kristine Labayan']);
        $supervisor = $this->user('Sup', Role::CRA_SUPERVISOR);
        $data = fn (string $month) => $this->actingAs($supervisor)->get(route('actual-income.index', ['month' => $month]))->viewData('data');
        // The CRAs' salaries as the Monthly MNI shares them without her row.
        $withoutHer = fn (string $month) => app(MonthlyMni::class)->for($cras, CarbonImmutable::parse($month.'-01'), '1m',
            MonthlyCostRow::countingOn(CarbonImmutable::parse($month.'-01')->endOfMonth()->startOfDay())->reject(fn ($row) => $row->is($engineer)))['cras'];

        // October: not onboarded yet, no card, and her salary isn't in the CRAs'.
        $october = $data('2026-10');
        $this->assertTrue($october['staff']->isEmpty());
        $this->assertEqualsWithDelta($withoutHer('2026-10')[$cras[0]->id]['salaries'], $october['cras'][$cras[0]->id]['salaries'], 0.01);

        // November on: her card, Salaries from CRD - MC; the CRD card adds it to the CRAs'.
        $this->actingAs($supervisor)->get(route('actual-income.index', ['month' => '2026-11']))->assertSee('Kristine Labayan')->assertSee('Junior AI Engineer - for Automation');
        $november = $data('2026-11');
        $card = $november['staffCards'][$engineer->id];
        $this->assertSame([30000.0, 2500.0, 0.0, 0.0], [$card['salaries'], $card['thirteenth_month'], $card['tax'], $card['advertising']]);
        $this->assertEqualsWithDelta($withoutHer('2026-11')[$cras[0]->id]['salaries'], $november['cras'][$cras[0]->id]['salaries'], 0.01);
        $this->assertEqualsWithDelta(collect($november['cras'])->sum('salaries') + 30000, $november['department']['salaries'], 0.01);

        // The Supervisor (or Team Lead) types her other lines; a CRA can't, and not for a month before November.
        $this->putJson(route('actual-income.update'), ['month' => '2026-11', 'staff' => $engineer->id, 'field' => 'gross', 'value' => 5000])->assertOk();
        $this->assertDatabaseHas('actual_income_inputs', ['monthly_cost_row_id' => $engineer->id, 'user_id' => null, 'field' => 'gross', 'amount' => 5000]);
        $this->assertSame(5000.0, $data('2026-11')['staffCards'][$engineer->id]['gross']);
        $this->assertSame(0.0, $data('2026-11')['department']['tax']);
        $this->putJson(route('actual-income.update'), ['month' => '2026-10', 'staff' => $engineer->id, 'field' => 'gross', 'value' => 1])->assertStatus(422);
        $this->actingAs($cras[0])->putJson(route('actual-income.update'), ['month' => '2026-11', 'staff' => $engineer->id, 'field' => 'gross', 'value' => 1])->assertForbidden();
    }

    public function test_sharie_shows_only_in_the_months_she_was_a_cra(): void
    {
        // Added inactive for her June and July sheet cards; left before August (migration set_sharie_galano_left_on_august_1_2026).
        $sharie = User::create(['email' => 'sharie.galano@crd-deck.invalid', 'display_name' => 'Sharie', 'name' => 'Sharie Galano',
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => false]);
        $sharie->forceFill(['deactivated_at' => CarbonImmutable::parse('2026-11-12 12:01')])->save();
        (include database_path('migrations/'.collect(scandir(database_path('migrations')))->first(fn ($file) => str_contains($file, 'set_sharie_galano_left_on_august_1_2026'))))->up();
        $this->fiveCras();

        $this->assertTrue(LeadGenerator::crasOfMonth(CarbonImmutable::parse('2026-07-01'))->contains('id', $sharie->id));
        foreach (['2026-08-01', '2026-10-01', '2026-11-01'] as $month) {
            $this->assertFalse(LeadGenerator::crasOfMonth(CarbonImmutable::parse($month))->contains('id', $sharie->id), $month);
        }
        $this->actingAs($this->user('Sup', Role::CRA_SUPERVISOR))->get(route('actual-income.index', ['month' => '2026-10']))->assertOk()->assertDontSee('Sharie');
    }
}
