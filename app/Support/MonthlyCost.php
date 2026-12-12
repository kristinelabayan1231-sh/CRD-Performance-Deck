<?php

namespace App\Support;

use App\Models\MonthlyCostRow;
use App\Models\Setting;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/**
 * CRD - MC: what the Customer Retention Dept. costs a month.
 *
 * Customer Retention (TOTAL SALARY OF CRD) = every row's monthly salary + the shared salaries
 * (Sales Manager, VP of Internal Affairs, CEO: base salary × CRD's share). 13th Month = Customer
 * Retention ÷ 12; SIL = Customer Retention × 12 ÷ 313; Gov. Benefits = (PHIC + HDMF + SSS) ×
 * the people (rows with a name). Total = the four added up before rounding, as in the sheet, so the
 * parts shown (rounded to centavos) can be a centavo off the total.
 *
 * Settings are kept per month (forMonth): a month's own saved value (monthly_cost@<Y-m>.<key>), else the value saved
 * before CRD - MC was kept per month (monthly_cost.<key>), else the default. A new month copies the month before's
 * (MonthlyCostRow::ensureMonth).
 */
class MonthlyCost
{
    /** Settings key prefix; each setting is stored as monthly_cost.<key>. */
    public const PREFIX = 'monthly_cost.';

    /** Settings key prefix of a month's own settings: monthly_cost@<Y-m>.<key>. */
    public const MONTH_PREFIX = 'monthly_cost@';

    /** @var array<string, float>|null */
    private ?array $settings = null;

    /** The month (Y-m) whose settings are read; null = this month. */
    private ?string $month = null;

    public static function monthPrefix(string $month): string
    {
        return self::MONTH_PREFIX.$month.'.';
    }

    /**
     * The settings of $month (Y-m, or a date in it): its own when it has some, else the month it reads its rows from.
     */
    public function forMonth(string|CarbonInterface $month): static
    {
        $copy = new static;
        $copy->month = MonthlyCostRow::monthFor($month) ?? MonthlyCostRow::monthKey($month);

        return $copy;
    }

    /**
     * The month whose settings are read (Y-m).
     */
    public function month(): string
    {
        return $this->month ??= MonthlyCostRow::monthFor(now(config('segmentation.timezone'))) ?? now(config('segmentation.timezone'))->format('Y-m');
    }

    /**
     * Every setting, saved value or its default.
     *
     * @return array<string, float>
     */
    public function settings(): array
    {
        if ($this->settings === null) {
            $monthPrefix = self::monthPrefix($this->month());
            $saved = Setting::where('key', 'like', self::PREFIX.'%')->orWhere('key', 'like', $monthPrefix.'%')->pluck('value', 'key');
            $this->settings = collect(config('monthly_cost.defaults'))
                ->map(fn ($default, string $key) => (float) ($saved[$monthPrefix.$key] ?? $saved[self::PREFIX.$key] ?? $default))->all();
        }

        return $this->settings;
    }

    public function setting(string $key): float
    {
        return $this->settings()[$key];
    }

    public function dailyRate(string $payType): float
    {
        return $this->settings()['rate_'.$payType] ?? 0.0;
    }

    public function workingDays(): float
    {
        return $this->setting('working_days');
    }

    public function govBenefitsPerPerson(): float
    {
        return round($this->setting('phic') + $this->setting('hdmf') + $this->setting('sss'), 2);
    }

    /**
     * The shared salaries: base salary × CRD's share.
     *
     * @return list<array{key: string, label: string, salary: float, share: float, amount: float}>
     */
    public function shared(): array
    {
        return array_map(fn (array $row) => [
            'key' => $row[1],
            'label' => $row[0],
            'salary' => $this->setting($row[1].'_salary'),
            'share' => $this->setting($row[1].'_share'),
            'amount' => round($this->setting($row[1].'_salary') * $this->setting($row[1].'_share') / 100, 2),
        ], [['Sales Manager', 'sales_manager'], ['VP of Internal Affairs', 'vp'], ['CEO', 'ceo']]);
    }

    /**
     * @param  Collection<int, MonthlyCostRow>  $rows
     * @return array{team: float, shared: float, customer_retention: float, thirteenth_month: float, sil: float, gov_benefits: float, people: int, total: float}
     */
    public function totals(Collection $rows): array
    {
        $team = round($rows->sum(fn (MonthlyCostRow $row) => $row->monthlySalary()), 2);
        $shared = round(collect($this->shared())->sum('amount'), 2);
        $retention = round($team + $shared, 2);
        $people = $rows->filter(fn (MonthlyCostRow $row) => $row->isFilled())->count();
        $gov = round($this->govBenefitsPerPerson() * $people, 2);
        // In centavos, so a half centavo rounds up as in the sheet (281,979.30 ÷ 12 = 23,498.28, not .27).
        $cents = (int) round($retention * 100);
        $thirteenth = $cents / 12;
        $sil = $cents * 12 / config('monthly_cost.sil_days');

        return [
            'team' => $team,
            'shared' => $shared,
            'customer_retention' => $retention,
            'thirteenth_month' => round($thirteenth) / 100,
            'sil' => round($sil) / 100,
            'gov_benefits' => $gov,
            'people' => $people,
            'total' => round($cents + $thirteenth + $sil + $gov * 100) / 100,
        ];
    }
}
