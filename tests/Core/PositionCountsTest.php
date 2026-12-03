<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\PositionCounts;

/** D-1667: the parts-list «Anzahl» read as a number before the model act and as a unit value after it. */
final class PositionCountsTest extends TestCase
{
    #[Test]
    public function plain_numbers_are_read_as_they_stand_and_an_empty_one_counts_one(): void
    {
        self::assertSame([1 => 2.0, 2 => 0.5, 3 => 1.0], PositionCounts::of([1 => '2', 2 => '0.5', 3 => null], false));
    }

    #[Test]
    public function a_unit_value_is_read_through_its_part_never_as_its_id(): void
    {
        $parts = [
            149000200001 => ['number' => '4', 'prefix' => 0, 'unit' => 4062],
            149000200002 => ['number' => '250', 'prefix' => 4014, 'unit' => 4044],
        ];
        $counts = PositionCounts::of([1 => '149000200001', 2 => '149000200002', 3 => '149000200003', 4 => null], true, $parts, [4014 => 0.001]);

        self::assertSame([1 => 4.0, 2 => 0.25, 3 => 0.0, 4 => 1.0], $counts);
        self::assertSame([149000200001, 149000200002, 149000200003], PositionCounts::partsIn([1 => '149000200001', 2 => '149000200002', 3 => '149000200003', 4 => null]));
        self::assertSame([4014], PositionCounts::prefixesIn($parts));
    }
}
