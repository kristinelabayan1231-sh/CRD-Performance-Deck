<?php

namespace App\Support;

use App\Services\PresentationBoard;

/**
 * Main vs upsell, for showing: a split of PresentationBoard::products()' figures, nothing counted again. Main = the
 * products' own sales; Upsell = what was upsold on their orders plus the TSD products' own sales, as a TSD product is
 * always an upsell, also when it was bought with no main product. A product's Main % and Upsold % split everything on
 * its orders, its own sales and what was upsold on them, so the two add up to 100%.
 */
class UpsellBreakdown
{
    /**
     * @return array{main: float, upsold: float} shares of 1; both 0 when there is nothing
     */
    public static function rates(float $sales, float $upsold): array
    {
        $total = $sales + $upsold;

        return $total > 0 ? ['main' => $sales / $total, 'upsold' => $upsold / $total] : ['main' => 0.0, 'upsold' => 0.0];
    }

    /**
     * The dates' main and upsell, each item once at its share of gross, so they add up to the dates' gross: main = the
     * non-TSD products' own sales, less what they sold as an upsell; upsold = what was upsold on their orders; tsd = the
     * TSD products' own sales (not as an upsell) and what was upsold on theirs, with tsd_products those products.
     *
     * @param  array{products: list<array<string, mixed>>}  $top  PresentationBoard::products()
     * @param  list<string>  $tsdNames
     * @return array{main: float, upsold: float, tsd: float, upsell: float, total: float, tsd_products: list<array{name: string, value: float, orders: int, qty: int}>}
     */
    public static function totals(array $top, array $tsdNames): array
    {
        $main = 0.0;
        $upsold = 0.0;
        $tsdProducts = [];
        foreach ($top['products'] as $product) {
            $own = (float) $product['sales'] - (float) ($product['upsell_sales'] ?? 0);
            $upsoldOnIt = (float) collect($product['upsold'] ?? [])->sum(fn (array $item) => (float) ($item['sales'] ?? $item['value'] ?? 0));

            if (in_array($product['name'], $tsdNames, true)) {
                $tsdProducts[] = [
                    'name' => $product['name'],
                    'value' => $own + $upsoldOnIt,
                    'orders' => (int) $product['orders'],
                    'qty' => (int) $product['qty'],
                ];

                continue;
            }

            $main += $own;
            $upsold += $upsoldOnIt;
        }

        $tsdProducts = collect($tsdProducts)->filter(fn (array $product) => $product['value'] > 0)->sortByDesc('value')->values()->all();
        $tsd = (float) array_sum(array_column($tsdProducts, 'value'));

        return [
            'main' => $main,
            'upsold' => $upsold,
            'tsd' => $tsd,
            'upsell' => $upsold + $tsd,
            'total' => $main + $upsold + $tsd,
            'tsd_products' => $tsdProducts,
        ];
    }

    /**
     * The products ranked two ways: by main sales (largest first), and by upsold % among those with something upsold
     * on their orders (highest first, bigger sales first on a tie).
     *
     * @param  list<array<string, mixed>>  $products
     * @return array{sales: array<string, int>, upsell: array<string, int>} name => place
     */
    public static function places(array $products): array
    {
        $rate = fn (array $product) => self::rates((float) $product['sales'], (float) $product['upsold_value'])['upsold'];
        $placed = fn ($sorted) => $sorted->values()->mapWithKeys(fn (array $product, int $index) => [$product['name'] => $index + 1])->all();

        return [
            'sales' => $placed(collect($products)->filter(fn (array $product) => $product['sales'] > 0)->sortByDesc('sales')),
            'upsell' => $placed(collect($products)->filter(fn (array $product) => $product['upsold_value'] > 0)
                ->sort(fn (array $a, array $b) => [$rate($b), $b['sales']] <=> [$rate($a), $a['sales']])),
        ];
    }

    /**
     * The products to list beside the TSD row: every product but the TSD ones and Others.
     *
     * @param  list<array<string, mixed>>  $products
     * @param  list<string>  $tsdNames
     * @return list<array<string, mixed>>
     */
    public static function listed(array $products, array $tsdNames): array
    {
        return collect($products)
            ->reject(fn (array $product) => $product['name'] === PresentationBoard::OTHERS || in_array($product['name'], $tsdNames, true))
            ->values()->all();
    }
}
