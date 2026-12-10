<?php

namespace Tests\Unit;

use App\Support\PancakeBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pancake's bundle codes, as the shop writes them, and how many pieces each holds.
 */
class PancakeBundleTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: ?int}>
     */
    public static function codes(): array
    {
        return [
            'dash' => ['2-HERBAL DROPS', 2],
            'space' => ['3 Clear Sight 3.0', 3],
            'no space' => ['3Nutrilay - ThunderMax', 3],
            'count at the end' => ['Lucky Bracelet - 2', 2],
            'product version is not a count' => ['Sinuxyl 2.0', null],
            'a mix of products' => ['2 Pterygium Drops + 3 Haplunas Balm', null],
            'no count' => ['Clear Sight', null],
        ];
    }

    #[DataProvider('codes')]
    public function test_the_count_is_read_from_a_single_product_bundle_code(string $code, ?int $count): void
    {
        $this->assertSame($count, PancakeBundle::count($code));
    }

    public function test_the_label_is_the_code_unless_the_code_is_only_a_number(): void
    {
        $this->assertSame('2-HERBAL DROPS', PancakeBundle::label(['display_id' => '2-HERBAL DROPS', 'name' => 'GALLVEX HERBAL DROPS']));
        $this->assertSame('2 Blueberry Eyedrop', PancakeBundle::label(['display_id' => '1', 'name' => '2 Blueberry Eyedrop']));
    }
}
