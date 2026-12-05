<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\Demand;
use TaxmodManufacturing\Core\ReserveLines;

final class ReserveLinesTest extends TestCase
{
    public function testLinesBecomeReservationLines(): void
    {
        self::assertSame(
            [['thing' => 5, 'from' => 7, 'qty' => 2.0, 'position' => 9], ['thing' => 6, 'from' => 7, 'qty' => 1.5]],
            ReserveLines::of([['thing' => 5, 'place' => 7, 'quantity' => 2, 'position' => 9], ['thing' => '6', 'place' => 7, 'quantity' => '1.5']])
        );
    }

    public function testIncompleteLinesAreRefused(): void
    {
        self::assertNull(ReserveLines::of([]));
        self::assertNull(ReserveLines::of([['thing' => 5, 'place' => 7, 'quantity' => 0]]));
        self::assertNull(ReserveLines::of([['thing' => 5, 'quantity' => 1]]));
    }

    public function testShortRowsListOnlyWhatIsMissing(): void
    {
        $rows = [1 => [
            ['position' => 0, 'thing' => 3, 'missing' => 0.0],
            ['position' => 11, 'thing' => 4, 'missing' => 2.0],
        ]];

        self::assertSame([['position' => 11, 'thing' => 4, 'missing' => 2.0]], Demand::shortRows($rows));
    }
}
