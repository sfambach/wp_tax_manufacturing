<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\Core\Demand;

final class DemandTest extends TestCase
{
    /** D-1572: the bare board material of revision 305. */
    private const BOARD = 4305;

    private const POSITIONS = [305 => [
        ['id' => 700, 'thing' => 9001, 'count' => 3.0, 'fitting' => ''],
        ['id' => 701, 'thing' => 9002, 'count' => 1.0, 'fitting' => ''],
        ['id' => 702, 'thing' => 9003, 'count' => 1.0, 'fitting' => 'no'],
        ['id' => 703, 'thing' => 9004, 'count' => 1.0, 'fitting' => 'optional'],
    ]];

    /**
     * His s7vrm: 10 pieces, 2 fitted with 700, the coil (701) on none yet; the option 703 left out. D-1302 (replaces the rule
     * of D-1146 that fitting used parts up): a fitted board still holds its parts in the box, so only finished boards lower
     * what is still needed.
     */
    public function testOnlyFinishedBoardsReduceWhatIsStillNeeded(): void
    {
        $fitted = new Assembly(600, 305, [700 => ['part' => 1, 'pieces' => 6.0]], [703], bareBoard: self::BOARD);
        $rows   = Demand::of([$fitted], self::POSITIONS, 10, [self::BOARD => 8.0, 9001 => 20.0, 9002 => 3.0])[600];

        self::assertSame([0, 700, 701, 703], array_column($rows, 'position'));
        self::assertSame([10.0, 30.0, 10.0, 0.0], array_column($rows, 'needed'));
        self::assertSame([2, 2, 0, 0], array_column($rows, 'boards'));
        self::assertSame([10.0, 30.0, 10.0, 0.0], array_column($rows, 'open'));
        self::assertSame([2.0, 10.0, 7.0, 0.0], array_column($rows, 'missing'));
        self::assertSame(0, Demand::boardsFitted($rows));
        self::assertSame(3, Demand::missingRows([600 => $rows]));

        $done = new Assembly(600, 305, [700 => ['part' => 1, 'pieces' => 6.0], 701 => ['part' => 2, 'pieces' => 2.0]], [703], 2, 2, bareBoard: self::BOARD);
        $rows = Demand::of([$done], self::POSITIONS, 10, [self::BOARD => 8.0, 9001 => 24.0, 9002 => 8.0])[600];

        self::assertSame([8.0, 24.0, 8.0, 0.0], array_column($rows, 'open'));
        self::assertSame(0, Demand::missingRows([600 => $rows]));
    }

    public function testBoardsFittedIsTheSmallestCount(): void
    {
        $assembly = new Assembly(600, 305, [700 => ['part' => 1, 'pieces' => 9.0], 701 => ['part' => 2, 'pieces' => 2.0]], [703], bareBoard: self::BOARD);

        self::assertSame(2, Demand::boardsFitted(Demand::of([$assembly], self::POSITIONS, 10, [])[600]));
    }

    /** D-1302 «erst bei fertig»: finishing boards uses up each used position × its count and the board; fewer gives back. */
    public function testFinishingUsesUpThePartsOfTheFinishedBoards(): void
    {
        $assembly = new Assembly(600, 305, [700 => ['part' => 1, 'pieces' => 6.0]], [], bareBoard: self::BOARD);

        self::assertSame([9001 => 6.0, 9002 => 2.0, 9004 => 2.0, self::BOARD => 2.0], Demand::finished($assembly, 2, self::POSITIONS[305], []));
        self::assertSame([9001 => -3.0, 9002 => -1.0, self::BOARD => -1.0], Demand::finished($assembly, -1, self::POSITIONS[305], [703]));
        self::assertSame([], Demand::finished($assembly, 0, self::POSITIONS[305], []));
    }

    /** D-1572 step 3 (replaces D-1388): the revision itself is no material; without a bare board there is no board row and nothing to consume. */
    public function testARevisionWithoutBareBoardNeedsNoBoard(): void
    {
        $assembly = new Assembly(600, 305, [], []);
        $demand   = Demand::of([$assembly], self::POSITIONS, 2, [305 => 2.0]);

        self::assertSame([700, 701, 703], array_column($demand[600], 'position'));
        self::assertNotContains(305, array_column($demand[600], 'thing'));
        self::assertSame([9001 => 3.0, 9002 => 1.0], Demand::finished($assembly, 1, self::POSITIONS[305], [703]));
    }

    /** D-1572: a revision with its own bare board material is needed and consumed as that material, no longer as itself. */
    public function testBareBoardIsItsOwnMaterialOnceThereIsOne(): void
    {
        $assembly = new Assembly(600, 305, [], [], 0, 0, '', 4711);
        $demand   = Demand::of([$assembly], self::POSITIONS, 2, [305 => 2.0, 4711 => 1.0]);

        self::assertSame(4711, $demand[600][0]['thing']);
        self::assertSame(1.0, $demand[600][0]['missing']);
        self::assertSame([9001 => 3.0, 9002 => 1.0, 4711 => 1.0], Demand::finished($assembly, 1, self::POSITIONS[305], [703]));
    }

    /** Live-Check 21.11. (88226, MCEBlaster): a revision whose parts list holds nothing to fit has all its pieces fitted. */
    public function testABoardWithNothingToFitIsFitted(): void
    {
        $rows = Demand::of([new Assembly(600, 305, [], [], bareBoard: self::BOARD)], [305 => []], 3, [self::BOARD => 3.0])[600];

        self::assertSame(3, Demand::boardsFitted($rows));
        self::assertSame(3, $rows[0]['boards']);
        self::assertSame(0, Demand::boardsFitted(Demand::of([new Assembly(600, 305, [], [])], [305 => []], 3, [])[600]));
    }

        public function testBoxIsHandedOutOnce(): void
    {
        $positions = [1 => [['id' => 10, 'thing' => 50, 'count' => 1.0, 'fitting' => '']], 2 => [['id' => 20, 'thing' => 50, 'count' => 1.0, 'fitting' => '']]];
        $demand    = Demand::of([new Assembly(100, 1, [], [], bareBoard: 1001), new Assembly(200, 2, [], [], bareBoard: 1002)], $positions, 1, [50 => 1.0]);

        self::assertSame(0.0, $demand[100][1]['missing']);
        self::assertSame(1.0, $demand[200][1]['missing']);
    }

    public function testPartsEnteredBecomeWholeBoards(): void
    {
        $positions = [['id' => 1, 'count' => 3.0], ['id' => 2, 'count' => 1.0], ['id' => 3, 'count' => 0.0]];

        self::assertSame([1 => 10, 2 => 4, 3 => 0], Demand::boardsFromPieces([1 => 30.0, 2 => 4.0, 3 => 5.0], $positions));
        self::assertSame([1 => 3], Demand::boardsFromPieces([1 => 10.0], $positions));
    }

    /** D-1763, Stefan 13.12. «Einzelschritt»: R6, R7, R8 on one position — 1 of 3 stays 1 part, no board complete yet. */
    public function testOnePartOfThreeStaysOnePart(): void
    {
        $assembly = new Assembly(600, 305, [700 => ['part' => 1, 'pieces' => 1.0], 701 => ['part' => 2, 'pieces' => 1.0]], [703], bareBoard: self::BOARD);
        $byId     = array_column(Demand::of([$assembly], self::POSITIONS, 2, [])[600], null, 'position');

        self::assertSame(1.0, $byId[700]['fitted']);
        self::assertSame(0, $byId[700]['boards']);
        self::assertSame(0, Demand::boardsFitted(array_values($byId)));

        $three = new Assembly(600, 305, [700 => ['part' => 1, 'pieces' => 4.0], 701 => ['part' => 2, 'pieces' => 1.0]], [703], bareBoard: self::BOARD);
        $rows  = Demand::of([$three], self::POSITIONS, 2, [])[600];

        self::assertSame(1, Demand::boardsFitted($rows));
        self::assertSame(4.0, array_column($rows, 'fitted', 'position')[700]);
    }

    public function testCutLossAddsOnePerPiece(): void
    {
        $positions = [
            ['id' => 1, 'thing' => 7, 'count' => 40.0, 'piece' => 20, 'fitting' => '', 'ref' => 'J1, J2'],
            ['id' => 2, 'thing' => 7, 'count' => 8.0, 'piece' => 8, 'fitting' => '', 'ref' => ''],
            ['id' => 3, 'thing' => 9, 'count' => 3.0, 'piece' => 0, 'fitting' => '', 'ref' => 'R1 R2'],
        ];
        $result = Demand::withCutLoss($positions, [7 => 1]);

        self::assertSame([42.0, 9.0, 3.0], array_column($result, 'count'));
    }

    /** His question 2026-11-30 «warum brauche ich 3 1x12 buchsenleisten?»: a part of the piece's length is not cut. */
    public function testAPartOfThePiecesLengthLosesNothing(): void
    {
        $positions = [['id' => 1, 'thing' => 87, 'count' => 2.0, 'piece' => 0, 'fitting' => '', 'ref' => 'J1']];

        self::assertSame([2.0], array_column(Demand::withCutLoss($positions, [87 => 1]), 'count'));
    }

    /**
     * His word 2026-11-15 («den Sockel weglassen»): a mandatory position left out at «Angelegt» drops out of demand, pick list
     * and «missing» like an option; it no longer holds the fitted count down. Before, only an option could be left out (D-954).
     */
    public function testALeftOutMandatoryPositionIsNeitherNeededNorMissing(): void
    {
        $assembly = new Assembly(600, 305, [700 => ['part' => 1, 'pieces' => 6.0]], [701, 703], bareBoard: self::BOARD);
        $rows     = Demand::of([$assembly], self::POSITIONS, 10, [self::BOARD => 10.0, 9001 => 30.0])[600];
        $socket   = $rows[2];

        self::assertSame(701, $socket['position']);
        self::assertTrue($socket['unused']);
        self::assertSame(0.0, $socket['needed']);
        self::assertSame(0.0, $socket['missing']);
        self::assertSame(2, Demand::boardsFitted($rows));
        self::assertSame(0, Demand::missingRows([600 => $rows]));
        self::assertSame([9001 => 3.0, self::BOARD => 1.0], Demand::finished($assembly, 1, self::POSITIONS[305], [701, 703]));
    }

    /** D-1387: a substitute assigned to position 701 counts for it; the stock of the listed part does not. */
    public function testAnAssignedSubstituteCountsForItsPosition(): void
    {
        $lists    = Demand::withAssigned(self::POSITIONS, [701 => 9555]);
        $assembly = new Assembly(600, 305, [], [], bareBoard: self::BOARD);
        $rows     = array_column(Demand::of([$assembly], $lists, 2, [9555 => 2.0, 9002 => 5.0])[600], null, 'position');

        self::assertSame(9555, $rows[701]['thing']);
        self::assertSame(0.0, $rows[701]['missing']);
        self::assertSame(9001, $rows[700]['thing']);
        self::assertSame(self::POSITIONS, Demand::withAssigned(self::POSITIONS, []));
    }

    public function testAFallingCountReleasesWholeSurplusReservationsLargestFirst(): void
    {
        // Need 6 of 305 and 2 of 306; the box holds 1 of 305.
        $demand = [1 => [['thing' => 305, 'open' => 6.0], ['thing' => 306, 'open' => 2.0]]];
        $lines  = [
            ['line' => 1, 'thing' => 305, 'quantity' => 4.0],
            ['line' => 2, 'thing' => 305, 'quantity' => 5.0],
            ['line' => 3, 'thing' => 305, 'quantity' => 1.0],
            ['line' => 4, 'thing' => 306, 'quantity' => 2.0],
            ['line' => 5, 'thing' => 307, 'quantity' => 3.0],
        ];

        // 305: 1 + 10 − 6 = 5 spare → line 2 (5) goes, then nothing more fits; 306 has no spare; 307 is not needed at all.
        self::assertSame([2, 5], Demand::surplusReservations($demand, [305 => 1.0], $lines));
    }

    /** Stefan 26.12.2026: back in planning the reservations stay; a change gives free only what no longer fits. */
    public function testAChangeInPlanningReleasesOnlyTheReservationsThatNoLongerFit(): void
    {
        // After a variant change position 11 is no longer built (needed 0); 10 needs 4 of 305, 12 needs 2 of 306 with a stand-in 309.
        $demand = [1 => [
            ['position' => 10, 'thing' => 305, 'needed' => 4.0, 'open' => 4.0],
            ['position' => 11, 'thing' => 307, 'needed' => 0.0, 'open' => 0.0],
            ['position' => 12, 'thing' => 306, 'needed' => 2.0, 'open' => 2.0],
        ]];
        $lines  = [
            ['line' => 1, 'thing' => 305, 'quantity' => 4.0, 'position' => 0],
            ['line' => 2, 'thing' => 307, 'quantity' => 3.0, 'position' => 11],
            ['line' => 3, 'thing' => 309, 'quantity' => 2.0, 'position' => 12],
            ['line' => 4, 'thing' => 308, 'quantity' => 1.0, 'position' => 0],
            ['line' => 5, 'thing' => 305, 'quantity' => 2.0, 'position' => 99],
        ];

        // 2 and 5 name positions no longer built; 4 is not needed at all; 1 is needed; 3 is the stand-in of a built position.
        self::assertSame([2, 5, 4], Demand::unfittingReservations($demand, [], $lines));
    }

    public function testNothingIsReleasedWhenEveryReservationStillFits(): void
    {
        $demand = [1 => [['position' => 10, 'thing' => 305, 'needed' => 4.0, 'open' => 4.0]]];

        self::assertSame([], Demand::unfittingReservations($demand, [], [['line' => 1, 'thing' => 305, 'quantity' => 4.0, 'position' => 10]]));
    }

    /** Stefan 22.11., card «Nur echte Zuweisungen»: the box is not split by age — what is not assigned is open to every order. */
    public function testABoxIsNotSplitByAge(): void
    {
        $older  = new BuildOrder(10, 'A', 1, 2, 'order_staging', 70, null, null, [new Assembly(100, 300, [], [], 0, 0, bareBoard: 3000)]);
        $newer  = new BuildOrder(11, 'B', 1, 2, 'order_staging', 70, null, null, [new Assembly(101, 300, [], [], 0, 0, bareBoard: 3000)]);
        $shares = Demand::boxShares([$newer, $older], [70 => [305 => 10.0, 3000 => 1.0]]);

        self::assertSame([305 => 10.0, 3000 => 1.0], $shares[10]);
        self::assertSame([305 => 10.0, 3000 => 1.0], $shares[11]);
        self::assertSame([], Demand::boxTakers([$newer, $older]));
    }

    /** D-1582, Stefan 22.11. (Atari, 3 strips, 3 orders): the newest order was given 2 in the box; the 1 left is open to the others. */
    public function testWhatAnOrderWasGivenInTheBoxIsItsOwn(): void
    {
        $order  = static fn (int $id): BuildOrder => new BuildOrder($id, 'A', 1, 1, 'order_staging', 70, null, null, [new Assembly($id * 10, 300, [], [])]);
        $orders = [$order(10), $order(11), $order(12)];
        $given  = [12 => [87436 => 2.0]];
        $shares = Demand::boxShares($orders, [70 => [87436 => 3.0]], $given);

        self::assertSame([87436 => 3.0], $shares[12]);
        self::assertSame([87436 => 1.0], $shares[10]);
        self::assertSame([87436 => 1.0], $shares[11]);
        self::assertSame([87436 => [12 => 2.0]], Demand::boxTakers($orders, $given)[10]);
        self::assertSame([87436 => [12 => 2.0]], Demand::boxTakers($orders, $given)[11]);
        self::assertArrayNotHasKey(12, Demand::boxTakers($orders, $given));
    }

    public function testShortfallNamesWhatTheBoxLacksForAFinish(): void
    {
        self::assertSame([305 => 2.0], Demand::shortfall([305 => 6.0, 300 => 1.0], [305 => 4.0, 300 => 1.0]));
        self::assertSame([], Demand::shortfall([305 => 4.0], [305 => 4.0]));
    }

    public function testReservationsOutsideTheBoxCoverAFinish(): void
    {
        // D-1302: a part reserved where it lies counts for «Fertig» like one in the box.
        $held = Demand::together([305 => 1.0], [305 => 1.0, 310 => 2.0]);

        self::assertSame([], Demand::shortfall([305 => 2.0, 310 => 2.0], $held));
        self::assertSame([310 => 1.0], Demand::shortfall([310 => 3.0], $held));
    }

    /** D-1566: J1 asks for a 12-pin strip and its part is a 12-pin strip — pieces; a long strip stays in pins (D-1398). */
    public function testACutStripCountsInPieces(): void
    {
        self::assertSame([2 => 12], Demand::withoutCutStrips([1 => 12, 2 => 12], [1 => 87436, 2 => 64765], [87436 => 12, 64765 => 40]));
        self::assertSame([1 => 12], Demand::withoutCutStrips([1 => 12], [1 => 5], []));
    }

    /** E40 (e2e 12.12.): «Rundkontakt statt eckig» reserves a longer round strip whole — as many strips as the pieces need. */
    public function testARoundStripStandsInWholeForThePiecesItGives(): void
    {
        $pins = [10 => 12, 20 => 40, 21 => 12];
        $rows = [10 => 2, 20 => 2, 21 => 2];

        self::assertSame([['thing' => 20, 'from' => 500, 'qty' => 2.0, 'position' => 7]], Demand::roundLines([7 => ['thing' => 10, 'quantity' => 4.0]], [10 => 20], [20 => [500 => 2.0]], $pins, $rows, []),
            'four 2×6 from 2×20 round strips: three per strip, two strips');
        self::assertSame([['thing' => 21, 'from' => 501, 'qty' => 4.0, 'position' => 7]], Demand::roundLines([7 => ['thing' => 10, 'quantity' => 4.0]], [10 => 21], [21 => [500 => 1.0, 501 => 5.0]], $pins, $rows, []),
            'the same length: one round strip per piece, from the place holding most');
        self::assertSame([], Demand::roundLines([7 => ['thing' => 10, 'quantity' => 4.0]], [10 => 20], [20 => [500 => 1.0]], $pins, $rows, []), 'one strip is not enough: left as it is');
    }

    /** Live 06.12. (Auftrag 131636): «U1 · 2 × 12 polig» on a 1×40 kept in whole strips needs one strip, not 24 pins. */
    public function testAStripKeptInWholeStripsIsNeededInStrips(): void
    {
        self::assertSame([131450 => 3.0], Demand::piecesPerStrip([131450 => 12], [], [131450 => 51307], [51307 => 40], [], [], []));
        self::assertSame([], Demand::piecesPerStrip([131450 => 12], [], [131450 => 51307], [51307 => 40], [], [51307 => true], []), 'a strip counted in pins stays in pins');
        self::assertSame([1 => 3.0], Demand::piecesPerStrip([1 => 12], [], [1 => 51301], [51301 => 40], [], [], [51301 => 1]), 'three 12s and two cuts take 38 pins');
        self::assertSame([1 => 2.0], Demand::piecesPerStrip([1 => 13], [], [1 => 51301], [51301 => 40], [], [], [51301 => 1]), 'three 13s and two cuts would take 41');
        self::assertSame([], Demand::piecesPerStrip([1 => 40], [], [1 => 51307], [51307 => 40], [], [], []), 'a whole strip is no piece of it');
        self::assertSame([1 => 3.0], Demand::piecesPerStrip([1 => 24], [1 => 2], [1 => 9], [9 => 80], [9 => 2], [], []), '2×12 from a 2×40: along its length');
    }

    /** D-1724 (Auftrag 131636): «U1 · 1×12 · 2» with a 1×40 reserved for it needs one strip, not two. */
    public function testALongerStripAssignedCountsItsPieces(): void
    {
        $lists = [43524 => [['id' => 131450, 'thing' => 131709, 'count' => 2.0, 'fitting' => '']]];
        $per   = Demand::piecesPerStrip([131450 => 12], [], [131450 => 51307], [51307 => 40], [], [], []);
        $out   = Demand::withAssigned($lists, [131450 => 51307], $per);

        self::assertSame(51307, $out[43524][0]['thing']);
        self::assertSame(1.0, $out[43524][0]['count']);
        self::assertSame(2.0, Demand::withAssigned($lists, [131450 => 51307])[43524][0]['count'], 'without pieces per strip as before');
    }

    /** Stefan 07.12. (131636 JP1): a 2×40 reserved for one 2×2 is one strip, not one per piece. */
    public function testADoubleStripReservedForAShortDoublePieceIsOneStrip(): void
    {
        $per = Demand::piecesPerStrip([131472 => 4], [131472 => 2], [131472 => 51870], [51870 => 80], [51870 => 2], [], []);

        self::assertSame([131472 => 20.0], $per);
        self::assertSame(1.0, Demand::withAssigned([1 => [['id' => 131472, 'thing' => 9, 'count' => 1.0, 'fitting' => '']]], [131472 => 51870], $per)[1][0]['count']);
    }

    /** D-1724, Stefan 06.12. 11:19 «2x40 mit 2x1x40 abdecken»: a double strip is made of two single ones. */
    public function testADoubleStripIsMadeOfTwoSingleOnes(): void
    {
        self::assertSame([7 => 0.5], Demand::piecesPerStrip([7 => 80], [7 => 2], [7 => 51307], [51307 => 40], [], [], []));
        self::assertSame([7 => 1.5], Demand::piecesPerStrip([7 => 24], [7 => 2], [7 => 51307], [51307 => 40], [], [], []), 'a 1×40 gives three 1×12, one and a half 2×12');
        self::assertSame([], Demand::piecesPerStrip([7 => 12], [7 => 1], [7 => 9], [9 => 80], [9 => 2], [], []), 'a double strip is not split into rows');

        $lists = [1 => [['id' => 7, 'thing' => 88845, 'count' => 1.0, 'fitting' => '']]];
        self::assertSame(2.0, Demand::withAssigned($lists, [7 => 51307], [7 => 0.5])[1][0]['count']);
    }

    /** D-1642, his word 02.12. «1-3 ja»: 6×6 button «Höhe beliebig» — the 7 mm in the box fits, no stand-in; the 5 mm guide stays while there. */
    public function testAPositionWithDemandsTakesWhatFitsFromTheBox(): void
    {
        $lists = [305 => [['id' => 700, 'thing' => 75143, 'count' => 1.0, 'fitting' => '', 'demands' => [['field' => 1, 'rule' => 'ignore', 'value' => null]]]]];

        $taken = Demand::withFitting($lists, [700 => [60929, 94660]], [60929 => 40.0, 94660 => 10.0]);
        self::assertSame(60929, $taken[305][0]['thing'], 'the fitting material the box holds most of');
        self::assertSame(75143, $taken[305][0]['guide'], 'the guide material is kept beside it');

        $kept = Demand::withFitting($lists, [700 => [60929]], [75143 => 5.0, 60929 => 40.0]);
        self::assertSame(75143, $kept[305][0]['thing'], 'the guide stays while the box holds it');
        self::assertSame([60929 => 40.0], $kept[305][0]['mix'], 'D-1737: what else fits in the box may cover the rest');
        self::assertSame($lists, Demand::withFitting($lists, [], [60929 => 40.0]), 'without demands nothing changes');
        self::assertSame($lists, Demand::withFitting($lists, [700 => [60929]], []), 'nothing fitting in the box, the guide is needed as before');
    }

    /**
     * D-1652: a position fitted later is neither needed nor missing, does not hold the board back from «voll bestückt» and takes
     * nothing at «Fertig» — but stays marked as open.
     */
    public function testAPositionFittedLaterBlocksNothingAndStaysOpen(): void
    {
        $assembly = new Assembly(600, 305, [700 => ['part' => 1, 'pieces' => 6.0]], [703], bareBoard: self::BOARD, later: [701]);
        $rows     = Demand::of([$assembly], self::POSITIONS, 2, [self::BOARD => 2.0, 9001 => 6.0])[600];
        $byId     = array_column($rows, null, 'position');

        self::assertTrue($byId[701]['later']);
        self::assertFalse($byId[701]['unused']);
        self::assertSame(0.0, $byId[701]['needed']);
        self::assertSame(0.0, $byId[701]['missing']);
        self::assertSame(0, Demand::missingRows([600 => $rows]));
        self::assertSame(2, Demand::boardsFitted($rows));
        self::assertSame([9001 => 6.0, self::BOARD => 2.0], Demand::finished($assembly, 2, self::POSITIONS[305], $assembly->leftOut()));
    }

    /** D-1653: a position the boards are delivered without counts like one fitted later until «Zurück in Test» reopens it. */
    public function testNotSuppliedCountsLikeLater(): void
    {
        $assembly = new Assembly(600, 305, [], [], bareBoard: self::BOARD, notSupplied: [701]);

        self::assertSame([701], $assembly->deferred());
        self::assertContains(701, $assembly->leftOut());
        self::assertTrue(array_column(Demand::of([$assembly], self::POSITIONS, 1, [])[600], null, 'position')[701]['later']);
    }

    public function testJointsArePinsElsePolzahlElseTwo(): void
    {
        self::assertSame(24, Demand::joints(2.0, 12, 0));
        self::assertSame(32, Demand::joints(2.0, 0, 16));
        self::assertSame(6, Demand::joints(3.0, 0, 0));
    }

    public function testBoardJointsSkipLeftOutNotFittedAndPackaging(): void
    {
        $list = [
            ['id' => 1, 'thing' => 10, 'fitting' => '', 'joints' => 20],
            ['id' => 2, 'thing' => 11, 'fitting' => 'no', 'joints' => 8],
            ['id' => 3, 'thing' => 12, 'fitting' => 'optional', 'joints' => 4],
            ['id' => 4, 'thing' => 13, 'fitting' => '', 'joints' => 0],
        ];

        self::assertSame(24, Demand::boardJoints($list, []));
        self::assertSame(20, Demand::boardJoints($list, [3]));
    }

    public function testSingleStripsGoToThePositionsOfTheirDoublePiece(): void
    {
        // 2×4 (thing 24): position 1 needs 1 piece, position 2 needs 2; five 1×4 strips (thing 14) came into the box 9.
        $out = Demand::singleStripsFor([['thing' => 14, 'from' => 9, 'qty' => 5.0, 'for' => 24]], [24 => [1 => 1.0, 2 => 2.0]], [24 => 2]);

        self::assertSame([['thing' => 14, 'from' => 9, 'qty' => 2.0, 'position' => 1], ['thing' => 14, 'from' => 9, 'qty' => 3.0, 'position' => 2]], $out);
        self::assertSame([], Demand::singleStripsFor([['thing' => 14, 'from' => 9, 'qty' => 2.0, 'for' => 99]], [24 => [1 => 1.0]], []), 'no position, nothing');
    }
}
