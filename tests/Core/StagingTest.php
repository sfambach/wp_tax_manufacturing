<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\Demand;
use TaxmodManufacturing\Core\Staging;

/** Specification §3: one line per material with need, box, reserved and missing; D-1301, D-1387. */
final class StagingTest extends TestCase
{
    private const BOX      = 85697;
    private const PLATINEN = 500;
    private const REVISION = 85710;
    private const BOARD    = 88072;

    /** His ISA-Riser 16.11.: 8 boards, 5 in the box, 3 reserved at «Platinen» — nothing is missing, and the line says why. */
    public function testBoxAndReservationCoverTheNeed(): void
    {
        $assembly     = new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD);
        $reservations = [['line' => 11, 'thing' => self::BOARD, 'quantity' => 3.0, 'places' => [self::PLATINEN => 3.0], 'position' => 0]];
        $box          = [self::BOARD => 5.0];
        $demand       = Demand::of([$assembly], [], 8, Staging::available($box, $reservations, self::BOX));
        $lines        = Staging::lines($demand, $box, $reservations, [self::BOARD => [self::PLATINEN => 15.0]], self::BOX);

        self::assertCount(1, $lines);
        self::assertSame([8.0, 5.0, 3.0, 0.0], [$lines[0]['needed'], $lines[0]['box'], $lines[0]['reserved'], $lines[0]['missing']]);
        self::assertSame(['reserved'], array_column($lines[0]['sources'], 'kind'));
        self::assertSame(11, $lines[0]['sources'][0]['line']);
    }

    /** Without the reservation the three missing come from the largest stock: the proposal is 8 − 5 = 3. */
    public function testMissingIsNeedLessBox(): void
    {
        $assembly = new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD);
        $box      = [self::BOARD => 5.0];
        $demand   = Demand::of([$assembly], [], 8, Staging::available($box, [], self::BOX));
        $lines    = Staging::lines($demand, $box, [], [self::BOARD => [self::PLATINEN => 15.0]], self::BOX);

        self::assertSame(3.0, $lines[0]['missing']);
        self::assertSame([['free', self::PLATINEN, 15.0, 3.0]], array_map(static fn (array $s): array => [$s['kind'], $s['place'], $s['there'], $s['quantity']], $lines[0]['sources']));
    }

    /** Stefan 20.11. 20:56: every place with free pieces stands, each offering what is missing as far as it holds. */
    public function testEveryPlaceIsOffered(): void
    {
        $assembly = new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD);
        $demand   = Demand::of([$assembly], [], 1, Staging::available([], [], self::BOX));
        $lines    = Staging::lines($demand, [], [], [self::BOARD => [self::PLATINEN => 90.0, 85749 => 15.0]], self::BOX);

        self::assertSame([['free', self::PLATINEN, 1.0], ['free', 85749, 1.0]], array_map(static fn (array $s): array => [$s['kind'], $s['place'], $s['quantity']], $lines[0]['sources']));
    }

    /**
     * Stefan 23.12. (order 141164): 20 capacitors missing, the only stock lies untested in «DigiKey Import» — it covers nothing,
     * stands as «blocked» with its lot, and the 20 stay «at no storage place».
     */
    public function testBlockedStockIsShownButCoversNothing(): void
    {
        $assembly = new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD);
        $demand   = Demand::of([$assembly], [], 20, Staging::available([], [], self::BOX));
        $lines    = Staging::lines($demand, [], [], [], self::BOX, [], [self::BOARD => [700 => [['lot' => 138191, 'quantity' => 100.0, 'reason' => 'untested']]]]);

        self::assertSame([['blocked', 700, 100.0, 0.0], ['none', null, 0.0, 20.0]], array_map(static fn (array $s): array => [$s['kind'], $s['place'], $s['there'], $s['quantity']], $lines[0]['sources']));
        self::assertSame(138191, $lines[0]['sources'][0]['lots'][0]['lot']);
    }

    /** Free stock elsewhere is offered first; the blocked lot is still named so its stock is not mistaken for free. */
    public function testFreeStockFirstThenBlocked(): void
    {
        $assembly = new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD);
        $demand   = Demand::of([$assembly], [], 20, Staging::available([], [], self::BOX));
        $lines    = Staging::lines($demand, [], [], [self::BOARD => [self::PLATINEN => 50.0]], self::BOX, [], [self::BOARD => [700 => [['lot' => 1, 'quantity' => 10.0, 'reason' => 'test']]]]);

        self::assertSame(['free', 'blocked'], array_column($lines[0]['sources'], 'kind'));
    }

    /** D-1539: the PTC of 0.25 A in the box stands in for the missing 200 mA one; the order's own parts and other kinds do not. */
    public function testSubstitutesComeFromTheSameNodeInTheBox(): void
    {
        $nodes = [45559 => 7, 60843 => 7, 45842 => 9, 43907 => 7];
        $box   = [60843 => 5.0, 45842 => 20.0, 43907 => 2.0];

        $alike = Staging::candidates([45559 => 1.0, 45842 => 0.0], $nodes, $box, [45559, 45842, 43907]);

        self::assertSame([45559 => [60843]], $alike);
        self::assertSame([45559 => [60843 => 5.0]], Staging::substitutes([45559 => 1.0, 45842 => 0.0], $nodes, $box, [45559, 45842, 43907], $alike));
    }

    /** D-1540, Stefan 21.11.: only a stand-in with the same key values of its category — D-1619 F2: or one the model finds near (Stefan 01.12. 13:47). */
    public function testOnlyCandidatesWithTheSameKeyValuesStandIn(): void
    {
        $nodes = [45559 => 7, 60843 => 7, 60844 => 7];
        $box   = [60843 => 5.0, 60844 => 8.0];
        $free  = [7 => [60843 => 5.0, 60844 => 8.0]];

        self::assertSame([45559 => [60844 => 8.0]], Staging::substitutes([45559 => 1.0], $nodes, $box, [45559], [45559 => [60844]]));
        // D-1619 F2, Stefan 01.12. «ganz ohne macht keinen Sinn. Dann haben wir eine riesenlange Liste»: none alike and none near —
        // nothing (was, D-1619 INFERRED: the whole group). What is near reaches this as `$alike` from the model.
        self::assertSame([], Staging::substitutes([45559 => 1.0], $nodes, $box, [45559], []));
        self::assertSame([], Staging::substitutes([45559 => 1.0], [45559 => 7, 60843 => 9], [60843 => 5.0], [45559], []));
        self::assertSame([45559 => [60843]], Staging::standIns([45559 => 1.0], [45559 => 7], $free, [45559], [45559 => [60843]]));
    }

    /** D-1539: stand-ins in the stock come from the node of the missing material, the most first, the order's own left out. */
    public function testStandInsInTheStockAreCappedAndOrdered(): void
    {
        $nodes = [45559 => 7];
        $free  = [7 => [60843 => 5.0, 45559 => 3.0, 70001 => 40.0, 70002 => 0.0, 45842 => 9.0]];

        $alike = [45559 => [60843, 70001, 70002]];

        self::assertSame([45559 => [70001, 60843]], Staging::standIns([45559 => 1.0], $nodes, $free, [45559, 45842], $alike));
        self::assertSame([45559 => [70001]], Staging::standIns([45559 => 1.0], $nodes, $free, [45559, 45842], $alike, 1));
    }

    /** A reservation whose lot lies in the box is counted once, as in the box. */
    public function testReservationInTheBoxIsNotCountedTwice(): void
    {
        $reservations = [['line' => 12, 'thing' => self::BOARD, 'quantity' => 3.0, 'places' => [self::BOX => 3.0], 'position' => 0]];

        self::assertSame([self::BOARD => 5.0], Staging::available([self::BOARD => 5.0], $reservations, self::BOX));

        $demand = Demand::of([new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD)], [], 8, Staging::available([self::BOARD => 5.0], $reservations, self::BOX));
        $lines  = Staging::lines($demand, [self::BOARD => 5.0], $reservations, [], self::BOX);

        self::assertSame([3.0, 0.0], [$lines[0]['missing'], $lines[0]['reserved']]);
        self::assertSame(['reserved_box', 'none'], array_column($lines[0]['sources'], 'kind'));
    }

    /**
     * D-1601, Stefan 30.11. (10 kΩ, need 2): one reservation of 2 whose lot lies at «THT Widerstände» (15) and in another
     * project's box (2) reads «reserviert» once, where it is taken from — not twice.
     */
    public function testAReservationOverTwoPlacesIsShownOnceWhereItIsTaken(): void
    {
        $foreign      = 48262;
        $reservations = [['line' => 13, 'thing' => self::BOARD, 'quantity' => 2.0, 'places' => [$foreign => 2.0, self::PLATINEN => 15.0], 'position' => 0]];
        $demand       = Demand::of([new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD)], [], 2, Staging::available([], $reservations, self::BOX));
        $lines        = Staging::lines($demand, [], $reservations, [self::BOARD => [86261 => 50.0]], self::BOX, [$foreign, 86261]);

        self::assertSame([2.0, 2.0, 0.0], [$lines[0]['needed'], $lines[0]['reserved'], $lines[0]['missing']]);
        self::assertSame([['reserved', self::PLATINEN, 15.0, 2.0]], array_map(static fn (array $s): array => [$s['kind'], $s['place'], $s['there'], $s['quantity']], $lines[0]['sources']));
    }

    /**
     * F58 (e2e 19.12., order 96052): a lot split between the box (1) and the stock (47); 1 reserved at the stock reads
     * «reserviert» there, not «reserviert, im Gebinde».
     */
    public function testAReservationTakenAtAPlaceStaysThere(): void
    {
        $line         = ['line' => 13, 'thing' => self::BOARD, 'quantity' => 1.0, 'places' => [self::BOX => 1.0, self::PLATINEN => 47.0], 'place' => self::PLATINEN, 'position' => 0];
        $reservations = [['places' => Staging::placesOf($line)] + $line];
        $demand       = Demand::of([new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD)], [], 1, Staging::available([], $reservations, self::BOX));
        $lines        = Staging::lines($demand, [], $reservations, [], self::BOX);

        self::assertSame([['reserved', self::PLATINEN, 47.0, 1.0]], array_map(static fn (array $s): array => [$s['kind'], $s['place'], $s['there'], $s['quantity']], $lines[0]['sources']));
        self::assertSame(0.0, $lines[0]['missing']);
    }

    /** F58: once the reserved pieces left the place it names, the lot's places count as before. */
    public function testAReservationWhosePlaceNoLongerHoldsItKeepsTheLotsPlaces(): void
    {
        self::assertSame([self::BOX => 1.0, self::PLATINEN => 0.5], Staging::placesOf(['quantity' => 1.0, 'places' => [self::BOX => 1.0, self::PLATINEN => 0.5], 'place' => self::PLATINEN]));
        self::assertSame([self::BOX => 1.0], Staging::placesOf(['quantity' => 1.0, 'places' => [self::BOX => 1.0]]));
    }

    /** D-1601: what is missing is offered from the stock first; another project's box comes last and only to book over. */
    public function testAnotherProjectsBoxIsOfferedLastAndOnlyToBookOver(): void
    {
        $foreign = 48262;
        $demand  = Demand::of([new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD)], [], 2, []);
        $lines   = Staging::lines($demand, [], [], [self::BOARD => [$foreign => 50.0, self::PLATINEN => 1.0]], self::BOX, [$foreign]);

        self::assertSame([['free', self::PLATINEN, 1.0], ['none', null, 1.0], ['foreign', $foreign, 2.0]], array_map(static fn (array $s): array => [$s['kind'], $s['place'], $s['quantity']], $lines[0]['sources']));
    }

    /** Stefan 22.12. «anderes Projekt maximal ganz unten»: another project's box covers nothing; it stands below «an keinem Lagerort». */
    public function testAnotherProjectsBoxCoversNothingAndStandsLast(): void
    {
        $foreign = 48262;
        $demand  = Demand::of([new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD)], [], 10, []);
        $lines   = Staging::lines($demand, [], [], [self::BOARD => [$foreign => 50.0]], self::BOX, [$foreign]);

        self::assertSame([['none', null, 10.0], ['foreign', $foreign, 10.0]], array_map(static fn (array $s): array => [$s['kind'], $s['place'], $s['quantity']], $lines[0]['sources']));
    }

    /** Stefan 22.12. «andere projekte erlauben standard mässig aus»: off, the other box goes; a reservation in it stays. */
    public function testWithoutTheSwitchNoOtherProjectsBoxIsOffered(): void
    {
        $foreign      = 48262;
        $line         = ['line' => 13, 'thing' => self::BOARD, 'quantity' => 1.0, 'places' => [$foreign => 1.0], 'position' => 0];
        $reservations = [['places' => Staging::placesOf($line)] + $line];
        $demand       = Demand::of([new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD)], [], 3, Staging::available([], $reservations, self::BOX));
        $lines        = Staging::withoutForeign(Staging::lines($demand, [], $reservations, [self::BOARD => [$foreign => 50.0]], self::BOX, [$foreign]));

        self::assertSame([['reserved', $foreign], ['none', null]], array_map(static fn (array $s): array => [$s['kind'], $s['place']], $lines[0]['sources']));
    }

    /** Earth 22.12.: the switch loads the order on the module page and its view («nicht berechtigt» at page=taxmod-fertigung). */
    public function testTheSwitchLoadsTheOrderOnItsModulePageAndView(): void
    {
        self::assertSame(
            ['auftrag' => 96052, 'module' => \TaxmodManufacturing\WordPress\Admin\OrdersPage::VIEWS['order_staging'], 'page' => 'taxmod-lager-modul'],
            \TaxmodManufacturing\WordPress\Admin\StagingSection::switchArgs(96052, 'order_staging'),
        );
    }

    /** D-1601: a reservation whose lot partly lies in the box is laid on the box first. */
    public function testASpreadReservationFillsTheBoxFirst(): void
    {
        self::assertSame([self::BOX => [1.0, 1.0], self::PLATINEN => [15.0, 2.0]], Staging::spread(3.0, [self::PLATINEN => 15.0, self::BOX => 1.0], self::BOX));
        self::assertSame([0 => [3.0, 3.0]], Staging::spread(3.0, [], self::BOX));
    }

    /** What is found nowhere reads «nicht zugewiesen» (D-1387). */
    public function testNothingAnywhereIsUnassigned(): void
    {
        $demand = Demand::of([new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD)], [], 2, []);
        $lines  = Staging::lines($demand, [], [], [], self::BOX);

        self::assertSame([['none', null, 2.0]], array_map(static fn (array $s): array => [$s['kind'], $s['place'], $s['quantity']], $lines[0]['sources']));
    }

    /** Stefan 18.12.: a stock chosen for the line (a replacement too) takes «an keinem Lagerort» away by its quantity. */
    public function testATakenStockCoversWhatLiesNowhere(): void
    {
        $demand = Demand::of([new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD)], [], 2, []);
        $lines  = Staging::lines($demand, [], [], [], self::BOX);
        $kinds  = static fn (array $lines): array => array_map(static fn (array $s): array => [$s['kind'], $s['quantity']], $lines[0]['sources']);

        self::assertSame([], $kinds(Staging::coverByTaken($lines, [self::BOARD => [['kind' => 'free', 'quantity' => 2.0]]])), 'covered in full: the row goes');
        self::assertSame([['none', 1.0]], $kinds(Staging::coverByTaken($lines, [self::BOARD => [['kind' => 'free', 'quantity' => 1.0]]])), 'in part: the rest stays');
        self::assertSame([['none', 2.0]], $kinds(Staging::coverByTaken($lines, [])), 'nothing taken: unchanged');
    }

    public function testTheMissingPiecesOfAStripAreCountedByLengthLongestFirst(): void
    {
        // D-1535 (P1): P1/P2 1×5 (10 pins missing), J1 1×6 (6), J2–J4 1×2 (6) — all from one 1×40 material 51307.
        $demand = [7 => [
            ['position' => 1, 'thing' => 51307, 'missing' => 10.0],
            ['position' => 2, 'thing' => 51307, 'missing' => 6.0],
            ['position' => 3, 'thing' => 51307, 'missing' => 6.0],
            ['position' => 4, 'thing' => 900, 'missing' => 3.0],
        ]];

        self::assertSame([51307 => [6 => 1, 5 => 2, 2 => 3]], Staging::pieces($demand, [1 => 5, 2 => 6, 3 => 2]));
    }

    public function testALineNamesThePieceThePartsListAsksFor(): void
    {
        // Stefan 07.12. (131636): U1 asks for 1×12 (131709), a 1×40 (51307) is reserved for it; R1 is its own material.
        $demand = [1 => [['thing' => 51307, 'position' => 131450], ['thing' => 77, 'position' => 5]], 2 => [['thing' => 88, 'position' => 6], ['thing' => 88, 'position' => 7]]];

        self::assertSame([51307 => 131709], Staging::bomPieces($demand, [131450 => 131709, 5 => 77, 6 => 90, 7 => 91]), 'two pieces on one strip: the strip stays');
    }

    /** E33 (e2e 12.12.): «1×12 aus 1×38» gives 3 — asked for 4, the row offers 3 and the rest waits for the next source. */
    public function test_a_cut_row_offers_what_its_source_gives(): void
    {
        self::assertSame(3.0, Staging::cutDefault(4.0, 3));
        self::assertSame(2.0, Staging::cutDefault(2.0, 3));
        self::assertSame(4.0, Staging::cutDefault(4.0, 0), 'a stock module without «gives» offers the need as before');
    }

    public function testAMissingMaterialWithAStandInReadyIsPossible(): void
    {
        $lines = [
            ['thing' => 34702, 'missing' => 2.0],
            ['thing' => 34669, 'missing' => 1.0],
            ['thing' => 24586, 'missing' => 0.0],
        ];
        $inStock = [34702 => [60306 => [94672 => 50]], 24586 => [24587 => [1 => 3]]];

        self::assertSame([34702 => true], Staging::standInPossible($lines, [], $inStock), 'nothing for a covered line, nothing without a stand-in');
        self::assertSame([34669 => true], Staging::standInPossible($lines, [34669 => [66672 => 5]], []), 'a stand-in in the box counts too');
    }

    public function testRowsWithAStandInStandApartFromTheMissing(): void
    {
        $demand = [
            1 => [['thing' => 34702, 'missing' => 2.0], ['thing' => 34669, 'missing' => 1.0], ['thing' => 24586, 'missing' => 0.0]],
            2 => [['thing' => 34702, 'missing' => 1.0]],
        ];

        self::assertSame([1, 2], Staging::missingSplit($demand, [34702 => true]));
        self::assertSame([3, 0], Staging::missingSplit($demand, []), 'without stand-ins everything stays missing');
    }

    /** Stefan 02.01.2027: free stock at «Platinen» covers the 3 missing — the row's «Bedarf anmelden» still asks for all 3. */
    public function testRowDemandTakesMissingDespiteFreeStock(): void
    {
        $assembly = new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD);
        $box      = [self::BOARD => 5.0];
        $demand   = Demand::of([$assembly], [], 8, Staging::available($box, [], self::BOX));
        $lines    = Staging::lines($demand, $box, [], [self::BOARD => [self::PLATINEN => 15.0]], self::BOX);

        self::assertSame([], Staging::reorderable($lines, []), 'the order-wide act takes only what lies nowhere');
        self::assertSame([self::BOARD => 3.0], Staging::reorderable($lines, [], self::BOARD));
        self::assertSame(15.0, Staging::freeThere($lines[0]));
        self::assertSame([self::BOARD => 1.0], Staging::reorderable($lines, [self::BOARD => ['announced' => 2.0, 'drafted' => 0.0, 'ordered' => 0.0]], self::BOARD));
        self::assertSame([], Staging::reorderable($lines, [self::BOARD => ['announced' => 3.0, 'drafted' => 0.0, 'ordered' => 0.0]], self::BOARD));
    }

    /** Nothing in stock: both acts ask for what lies nowhere. */
    public function testDemandWithoutStock(): void
    {
        $assembly = new Assembly(1, self::REVISION, [], [], bareBoard: self::BOARD);
        $demand   = Demand::of([$assembly], [], 8, Staging::available([], [], self::BOX));
        $lines    = Staging::lines($demand, [], [], [], self::BOX);

        self::assertSame([self::BOARD => 8.0], Staging::reorderable($lines, []));
        self::assertSame([self::BOARD => 8.0], Staging::reorderable($lines, [], self::BOARD));
        self::assertSame(0.0, Staging::freeThere($lines[0]));
    }

    public function testABoardStandsInOnlyForOneOfTheSameRevision(): void
    {
        // Stefan 02.01.2027: Arcade-Joystick CPLD board 1 (revision 10) — OpenC64Cart 2 (revision 20), BarrelBatteryBlaster 3 (30).
        $candidates = [1 => [2, 3, 4], 5 => [6, 7], 8 => [9, 1]];
        $binding    = [1 => 'b:10', 2 => 'b:20', 3 => 'b:30', 4 => 'b:10', 6 => 'a:40:0', 7 => 'a:40:1', 5 => 'a:40:0', 9 => 'b:50'];

        self::assertSame([1 => [4], 5 => [6]], Staging::sameBinding($candidates, $binding), 'boards and finished materials keep only their own revision and variant');
        self::assertSame([11 => [12, 13]], Staging::sameBinding([11 => [12, 13]], []), 'materials without revision keep their candidates');
        self::assertSame([], Staging::sameBinding([11 => [12]], [12 => 'b:10']), 'a board never stands in for a material without revision');
    }

    public function testStandInsOutsideTheBoxLeaveOtherProjectsBoxesWithoutTheSwitch(): void
    {
        $away = [1 => [2 => [100 => 97.0, 101 => 3.0], 3 => [102 => 50.0]]];

        self::assertSame([1 => [2 => [101 => 3.0]]], Staging::awayWithoutForeign($away, [100, 102]));
        self::assertSame($away, Staging::awayWithoutForeign($away, []));
    }
}
