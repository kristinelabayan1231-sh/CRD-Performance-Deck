<?php

namespace Tests\Unit;

use App\Support\ChangedRows;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Whether a value a sync would save equals the saved one, as each database hands it back.
 */
class ChangedRowsTest extends TestCase
{
    /**
     * @return array<string, array{0: mixed, 1: mixed, 2: bool}>
     */
    public static function values(): array
    {
        return [
            'float vs Postgres decimal' => [899.0, '899.00', true],
            'different amounts' => [899.0, '999.00', false],
            'true vs Postgres boolean' => [true, true, true],
            'true vs SQLite / MySQL 1' => [true, 1, true],
            'false vs 1' => [false, 1, false],
            'phone keeps its leading zero' => ['09170000001', '9170000001', false],
            'same phone' => ['09170000001', '09170000001', true],
            'JSON key order and spacing' => ['{"b":1,"a":[1,2]}', '{"a": [1, 2], "b": 1}', true],
            'JSON list order matters' => ['[1,2]', '[2,1]', false],
            'null vs empty text' => [null, '', false],
            'null vs null' => [null, null, true],
            'text' => ['CRD LHEI', 'CRD LHEI', true],
            'changed text' => ['CRD LHEI', 'CRD ANNA', false],
        ];
    }

    #[DataProvider('values')]
    public function test_compares_a_new_value_with_the_saved_one(mixed $new, mixed $saved, bool $same): void
    {
        $this->assertSame($same, ChangedRows::same($new, $saved));
    }
}
