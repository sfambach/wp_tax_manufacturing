<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\AssemblyOrder;

/** D-1761/D-1762: the fitting order from the «Bestückregeln» of the one rule book (D-1541). */
final class AssemblyOrderTest extends TestCase
{
    private const SMD = 10;
    private const THT = 20;
    private const RESISTORS = 21;
    private const ELKOS = 22;
    private const MOUNT = 900;

    /** Stefan 13.12. «die großen SMD-Teile zuerst»: the rule's position is the rank; the first rule that holds wins. */
    public function testRankIsThePositionOfTheFirstRuleThatHolds(): void
    {
        $rules = [
            ['id' => 1, 'position' => 10, 'conditions' => [AssemblyOrder::NODE => self::SMD]],
            ['id' => 2, 'position' => 30, 'conditions' => [AssemblyOrder::NODE => self::RESISTORS]],
            ['id' => 3, 'position' => 50, 'conditions' => [AssemblyOrder::NODE => self::THT]],
        ];
        $paths = [100 => [self::RESISTORS, self::THT], 101 => [self::ELKOS, self::THT], 102 => [self::SMD], 103 => [999]];

        self::assertSame([100 => 30, 101 => 50, 102 => 10], AssemblyOrder::ranks($rules, $paths));
    }

    /** A filter narrows a rule, as everywhere in the rule book. */
    public function testAFilterNarrowsTheRule(): void
    {
        $rules = [['id' => 1, 'position' => 5, 'conditions' => [AssemblyOrder::NODE => self::THT], 'filters' => [['field' => self::MOUNT, 'value' => 'SMD']]]];
        $paths = [100 => [self::THT], 101 => [self::THT]];

        self::assertSame([101 => 5], AssemblyOrder::ranks($rules, $paths, [100 => [self::MOUNT => ['THT']], 101 => [self::MOUNT => ['SMD']]]));
    }

    /** No rule: the parts list's order stays — the way back of D-1611. */
    public function testWithoutRulesTheOrderStays(): void
    {
        $items = [['thing' => 3], ['thing' => 1], ['thing' => 2]];

        self::assertSame([], AssemblyOrder::ranks([], [1 => [self::SMD]]));
        self::assertSame($items, AssemblyOrder::sort($items, static fn (array $i): int => $i['thing'], []));
    }

    /** Ranked first by rank, the rest after in their order, equal ranks keep theirs. */
    public function testSortIsStable(): void
    {
        $items = [['thing' => 7], ['thing' => 1], ['thing' => 8], ['thing' => 2], ['thing' => 3]];
        $out   = AssemblyOrder::sort($items, static fn (array $i): int => $i['thing'], [1 => 50, 2 => 10, 3 => 50]);

        self::assertSame([2, 1, 3, 7, 8], array_column($out, 'thing'));
    }

    /** Stefan 13.12. «nach Bauteilhöhe»: within a rank the lowest first, those without a height after, as before. */
    public function testWithinARankLowestFirst(): void
    {
        $items = [['thing' => 1], ['thing' => 2], ['thing' => 3], ['thing' => 4]];
        $out   = AssemblyOrder::sort($items, static fn (array $i): int => $i['thing'], [1 => 10, 2 => 10, 3 => 10], [2 => 0.011, 3 => 0.004]);

        self::assertSame([3, 2, 1, 4], array_column($out, 'thing'));
    }

    /** e2e 13.12.: the bare board stays the first line, whatever the rules say — with rules and without. */
    public function testTheBoardStaysFirst(): void
    {
        $items = [['thing' => 1], ['thing' => 2], ['thing' => 9], ['thing' => 3]];
        $thing = static fn (array $i): int => $i['thing'];

        self::assertSame([9, 2, 1, 3], array_column(AssemblyOrder::sort($items, $thing, [1 => 20, 2 => 10], [], [9]), 'thing'));
        self::assertSame([9, 1, 2, 3], array_column(AssemblyOrder::sort($items, $thing, [], [], [9]), 'thing'));
    }
}
