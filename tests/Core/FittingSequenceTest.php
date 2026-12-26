<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\FittingMethod;
use TaxmodManufacturing\Core\FittingSequence;

/** Stefan 26.12.2026: the parts list is the fitting order; this is the one-off proposal for it, by «Bestückungsklasse» alone. */
final class FittingSequenceTest extends TestCase
{
    /** Phat Rev 1.0: the MAX3232 (class of the ICs) before the 1206 parts listed above it; THT lowest class first. */
    public function testLargeSmdIcsFirstThenByHandLowestClassFirst(): void
    {
        $positions = [
            ['id' => 1, 'method' => FittingMethod::HAND, 'class' => 8],   // D-Sub
            ['id' => 2, 'method' => FittingMethod::REFLOW, 'class' => 4], // C 1206
            ['id' => 3, 'method' => FittingMethod::HAND, 'class' => 3],   // wire bridge
            ['id' => 4, 'method' => FittingMethod::REFLOW, 'class' => 3], // R 1206
            ['id' => 5, 'method' => FittingMethod::REFLOW, 'class' => 5], // MAX3232 SOIC-16
            ['id' => 6, 'method' => FittingMethod::HAND, 'class' => 7],   // pin header
        ];

        self::assertSame([5, 2, 4, 3, 6, 1], FittingSequence::proposal($positions));
    }

    /** Without a class a part follows the classed ones of its method; within a class the list's order stays. */
    public function testWithoutClassAndWithinAClassTheListsOrderStays(): void
    {
        $positions = [
            ['id' => 1, 'method' => FittingMethod::HAND],
            ['id' => 2, 'method' => FittingMethod::HAND, 'class' => 3],
            ['id' => 3, 'method' => FittingMethod::HAND, 'class' => 3],
            ['id' => 4, 'method' => FittingMethod::REFLOW],
        ];

        self::assertSame([4, 2, 3, 1], FittingSequence::proposal($positions));
    }

    public function testTypedNumbersOrderTheListAndKeepUntypedOnes(): void
    {
        self::assertSame([30, 10, 20, 40], FittingSequence::fromNumbers([10, 20, 30, 40], [10 => 2.0, 20 => 2.0, 30 => 1.0]));
    }
}
