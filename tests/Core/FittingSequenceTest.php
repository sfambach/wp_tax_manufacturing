<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\FittingSequence;

/** Stefan 26.12.2026: the parts list is the fitting order; this is the one-off proposal for it, by «Bestückungsklasse» alone. */
final class FittingSequenceTest extends TestCase
{
    /** Phat Rev 1.0: one run low to high — the MAX3232 (SMD IC, 1) before the 1206 parts listed above it, THT after. */
    public function testOneRunFromLowToHigh(): void
    {
        $positions = [
            ['id' => 1, 'class' => 9], // D-Sub
            ['id' => 2, 'class' => 2], // C 1206
            ['id' => 3, 'class' => 3], // wire bridge
            ['id' => 4, 'class' => 2], // R 1206
            ['id' => 5, 'class' => 1], // MAX3232 SOIC-16
            ['id' => 6, 'class' => 8], // pin header
        ];

        self::assertSame([5, 2, 4, 3, 6, 1], FittingSequence::proposal($positions));
    }

    /** Without a class a part comes last; within a class the list's order stays. */
    public function testWithoutClassAndWithinAClassTheListsOrderStays(): void
    {
        self::assertSame([2, 3, 4, 1], FittingSequence::proposal([['id' => 1], ['id' => 2, 'class' => 3], ['id' => 3, 'class' => 3], ['id' => 4, 'class' => 5]]));
    }

    public function testTypedNumbersOrderTheListAndKeepUntypedOnes(): void
    {
        self::assertSame([30, 10, 20, 40], FittingSequence::fromNumbers([10, 20, 30, 40], [10 => 2.0, 20 => 2.0, 30 => 1.0]));
    }
}
