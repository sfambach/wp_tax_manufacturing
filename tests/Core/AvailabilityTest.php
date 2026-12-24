<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\Availability;

final class AvailabilityTest extends TestCase
{
    public function testShortIsWhatNeitherStockNorOrdersCover(): void
    {
        $rows = Availability::rows(
            [1 => [['thing' => 10, 'missing' => 4.0], ['thing' => 11, 'missing' => 2.0]], 2 => [['thing' => 10, 'missing' => 3.0], ['thing' => 12, 'missing' => 5.0, 'unused' => true]]],
            [10 => 2.0, 11 => 5.0],
            [10 => 1.0],
        );

        self::assertSame([10, 11], array_column($rows, 'thing'));
        self::assertSame(7.0, $rows[0]['needed']);
        self::assertSame(4.0, $rows[0]['short']);
        self::assertSame(0.0, $rows[1]['short']);
    }

    public function testNothingNeededWhenAllIsThere(): void
    {
        self::assertSame(0.0, Availability::rows([1 => [['thing' => 10, 'missing' => 0.0]]], [], [])[0]['needed']);
    }
}
