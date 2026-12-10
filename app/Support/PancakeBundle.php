<?php

namespace App\Support;

/**
 * A Pancake product variation as the CRAs know it. Pancake gives every variation its product's name; how many pieces a
 * bundle holds is only in the variation's code (display_id): "2-HERBAL DROPS", "2 AudiCure", "Lucky Bracelet - 3",
 * "2 Pterygium + 1 Haplunas Balm". An older product with a number-only code keeps the bundle in its name.
 */
class PancakeBundle
{
    /**
     * What the variation is called on the order form and in the product list: its code, else its name.
     *
     * @param  array{display_id?: mixed, name?: mixed}  $variation
     */
    public static function label(array $variation, ?string $productName = null): string
    {
        $code = trim(preg_replace('/\s+/u', ' ', (string) ($variation['display_id'] ?? '')));
        $name = trim((string) ($productName ?? $variation['name'] ?? ''));

        return preg_match('/\p{L}/u', $code) ? $code : ($name !== '' ? $name : 'Product');
    }

    /**
     * How many pieces of one product the label holds: "2-HERBAL DROPS" = 2, "Lucky Bracelet - 3" = 3. Null for a mix of
     * products ("2 Pterygium + 1 Haplunas Balm") or a label with no count.
     */
    public static function count(string $label): ?int
    {
        if (str_contains($label, '+')) {
            return null;
        }
        if (preg_match('/^\s*(\d{1,3})\s*(?:[-x×]\s*)?\p{L}/iu', $label, $match) || preg_match('/\p{L}.*\s[-–]\s*(\d{1,3})\s*$/u', $label, $match)) {
            return (int) $match[1] ?: null;
        }

        return null;
    }
}
