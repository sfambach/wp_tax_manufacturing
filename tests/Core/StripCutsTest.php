<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\StripCuts;

final class StripCutsTest extends TestCase
{
    public function testPiecesOfOneStripShareIt(): void
    {
        // CPLD-Zusatzplatine 02.01.2027: J2 2×10 + J3 2×5 from one 2×40 gerade.
        $shares = StripCuts::shared(
            [1 => ['part' => 51848, 'pins' => 20, 'rows' => 2, 'count' => 1.0], 2 => ['part' => 51848, 'pins' => 10, 'rows' => 2, 'count' => 1.0]],
            [51848 => 80],
            [51848 => 2]
        );

        self::assertEqualsWithDelta(1.0, $shares[1] + $shares[2], 1e-9);
        self::assertEqualsWithDelta(0.667, $shares[1], 1e-9);
        self::assertEqualsWithDelta(0.333, $shares[2], 1e-9);
    }

    public function testOnePositionKeepsWholeStrips(): void
    {
        self::assertSame([7 => 1.0], StripCuts::shared([7 => ['part' => 9, 'pins' => 20, 'rows' => 2, 'count' => 1.0]], [9 => 80], [9 => 2]));
        // Three 1×15 from 1×40: two per strip → 2 strips.
        self::assertSame([7 => 2.0], StripCuts::shared([7 => ['part' => 9, 'pins' => 15, 'rows' => 1, 'count' => 3.0]], [9 => 40], []));
    }

    public function testCutPlanFirstFitDecreasing(): void
    {
        self::assertSame(1, StripCuts::strips([30, 8], 40));
        self::assertSame(3, StripCuts::strips([25, 25, 25], 40));
        self::assertSame(2, StripCuts::strips([20, 20], 40, 1));
        self::assertSame(1, StripCuts::strips([20, 19], 40, 1));
        self::assertSame(0, StripCuts::strips([41], 40));
    }

    public function testPieceOfMoreRowsTakesSingleStrips(): void
    {
        // 2×10 from 1×40: two single pieces of 10 → one strip.
        self::assertSame([3 => 1.0], StripCuts::shared([3 => ['part' => 5, 'pins' => 20, 'rows' => 2, 'count' => 1.0]], [5 => 40], [5 => 1]));
    }

    public function testLabelAndHint(): void
    {
        self::assertSame('2×10', StripCuts::label(20, 2));
        self::assertSame('1×5', StripCuts::label(5, 1));
        self::assertTrue(StripCuts::wholeStripHint(80, 2, 0));
        self::assertTrue(StripCuts::wholeStripHint(40, 1, 0));
        self::assertFalse(StripCuts::wholeStripHint(80, 2, 20));
        self::assertFalse(StripCuts::wholeStripHint(20, 2, 0));
    }
}
