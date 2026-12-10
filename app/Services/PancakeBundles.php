<?php

namespace App\Services;

/**
 * The Pancake variations of one of our products (Product Consumption list), each with how many pieces it holds, so
 * an order of "2 bottles" can be made with the 2-piece bundle instead of 2 of a bundle.
 */
class PancakeBundles
{
    /** @var array<string, ?int>|null Pancake product name => our product id */
    private ?array $ours = null;

    public function __construct(private PancakeClient $pancake, private ProductCatalog $catalog) {}

    /**
     * Every variation of the Pancake products that are $productId.
     *
     * @return list<array{variation_id: string, product_id: ?string, name: string, label: string, count: ?int, price: int}>
     */
    public function forProduct(int $productId): array
    {
        $variations = $this->pancake->productVariations();
        $this->ours ??= collect($variations)->pluck('name')->unique()
            ->mapWithKeys(fn (string $name) => [$name => $this->catalog->match($name)?->id])->all();

        return collect($variations)->filter(fn (array $variation) => ($this->ours[$variation['name']] ?? null) === $productId)->values()->all();
    }
}
