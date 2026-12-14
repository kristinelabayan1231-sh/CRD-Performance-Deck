<?php

namespace App\Services;

use App\Models\User;
use App\Support\WorkingDate;
use Carbon\CarbonImmutable;

/**
 * CRD Board (dashboard): the department's figures, every CRA active on each day. The day's Gross Sales and Net Income
 * (today: running so far), the same for the two days before, and the same day's top seller and top product: the CRA and
 * the product card with the highest Net Income among those with sales. The top product shows its photo from the Drive
 * "Product Photos" folder when it has one.
 *
 * Gross Sales (department and top seller) are Running Sales' (tagged orders on any page, unpublished pages included):
 * today the Running Sales snapshot itself, so the two pages always agree; the days before worked out the same way. Net
 * Income and the top product stay the Daily I.S.'s.
 */
class CrdBoard
{
    public function __construct(private DailyIncomeStatement $statement, private ProductPhotos $photos, private RunningSales $runningSales) {}

    /**
     * @return array{today: array{day: CarbonImmutable, gross: float, net: float}, days: list<array{day: CarbonImmutable, gross: float, net: float}>, topSeller: ?array{user: User, gross: float, net: float}, topProduct: ?array{name: string, image: ?string, gross: float, net: float}, topDay: CarbonImmutable, fetchedAt: ?CarbonImmutable}
     */
    public function for(CarbonImmutable $today): array
    {
        // Each day counts whose sales count that day, as the Daily I.S. page does (a selling supervisor too, so Net Income
        // matches Gross Sales); a CRA disabled today still counts on the days before.
        $cras = LeadGenerator::salesCrasBetween($today->subDays(2), $today);
        $figures = fn (array $total) => ['gross' => (float) $total['gross'], 'net' => (float) $total['net_income']];
        $statements = collect([2, 1, 0])->mapWithKeys(fn (int $back) => [$back => $this->statement->day(LeadGenerator::salesCrasOn($today->subDays($back)), $today->subDays($back))]);
        $shown = $statements[0];

        // Running Sales' gross per CRA for each day: today's from its snapshot.
        $fetchedAt = null;
        $gross = collect([2, 1, 0])->mapWithKeys(function (int $back) use ($today, &$fetchedAt) {
            $day = $today->subDays($back);
            if ($day->isSameDay(WorkingDate::realToday())) {
                $snapshot = $this->runningSales->snapshot('today');
                $fetchedAt = CarbonImmutable::parse($snapshot['fetched_at']);

                return [$back => array_column($snapshot['cras'], 'sales', 'id')];
            }

            return [$back => RunningSales::grossByCra(LeadGenerator::salesCrasOn($day), $day)];
        });
        $departmentGross = fn (int $back) => (float) array_sum($gross[$back]);

        $topSeller = collect($shown['cras'])
            ->map(fn (array $statement, int $craId) => ['user' => $cras->firstWhere('id', $craId), ...$figures($statement['total']), 'gross' => (float) ($gross[0][$craId] ?? 0)])
            ->filter(fn (array $row) => $row['gross'] > 0)
            ->sortByDesc('net')->first();

        $names = array_column($shown['products'], 'name', 'slug');
        $topProduct = collect($shown['department']['products'])
            ->map(fn (array $statement, string $slug) => ['name' => $names[$slug], 'image' => $this->photos->urlFor($names[$slug]), ...$figures($statement)])
            ->filter(fn (array $row) => $row['gross'] > 0)
            ->sortByDesc('net')->first();

        return [
            'today' => ['day' => $today, ...$figures($statements[0]['department']['total']), 'gross' => $departmentGross(0)],
            'days' => array_map(fn (int $back) => ['day' => $today->subDays($back), ...$figures($statements[$back]['department']['total']), 'gross' => $departmentGross($back)], [2, 1]),
            'topSeller' => $topSeller,
            'topProduct' => $topProduct,
            'topDay' => $today,
            'fetchedAt' => $fetchedAt,
        ];
    }
}
