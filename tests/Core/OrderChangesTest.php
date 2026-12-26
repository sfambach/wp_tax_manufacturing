<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\Core\BuildOrders;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\Core\OrderChanges;
use TaxmodManufacturing\Core\Structure;
use TaxmodManufacturing\Core\Table;

final class OrderChangesTest extends TestCase
{
    private const S = [
        'nodes'  => ['project' => 1, 'board' => 2, 'board_revision' => 3, 'bom_position' => 4, 'order' => 5, 'assembly' => 6, 'fitting' => 7],
        'fields' => [
            'label' => 10, 'project_boards' => 11, 'board_revisions' => 12, 'revision_positions' => 13, 'position_part' => 14, 'position_count' => 15,
            'order_project' => 20, 'order_count' => 21, 'order_status' => 22, 'order_assemblies' => 23, 'order_started' => 24, 'order_finished' => 25, 'order_shortage_reason' => 26,
            'assembly_revision' => 30, 'assembly_status' => 31, 'assembly_unused' => 32, 'assembly_note' => 33,
            'assembly_fitted' => 34, 'fitting_position' => 35, 'fitting_pieces' => 36, 'assembly_tested' => 37, 'assembly_done' => 38,
        ],
        'values' => [
            'order_planned' => 40, 'order_staging' => 44, 'order_building' => 41, 'order_done' => 42, 'order_cancelled' => 43, 'order_test' => 45,
            'build_open' => 50, 'build_parts' => 51, 'build_assembled' => 52, 'build_tested' => 53, 'build_done' => 54,
        ],
    ];

    private function s(): Structure
    {
        return Structure::fromArray(self::S);
    }

    public function testStructureIsCompleteWithAllKeys(): void
    {
        self::assertSame([], $this->s()->missing());
        self::assertContains('nodes.order', Structure::fromArray(['nodes' => ['project' => 1]])->missing());
    }

    public function testNewOrderTakesTheNewestRevisionOfEachBoard(): void
    {
        $changes   = new OrderChanges($this->s());
        $projects  = new Table([100 => [11 => ['200', '201']]]);
        $boards    = new Table([200 => [12 => ['300', '305']], 201 => [12 => ['310']]]);
        $revisions = $changes->revisionsOf(100, $projects, $boards);

        self::assertSame([305, 310], $revisions);
        self::assertSame([200 => 305, 201 => 310], $changes->newestRevisions(100, $projects, $boards));

        $list   = $changes->create(100, [310], '3', null, 'Fertigung s7vrm');
        $values = $list[1]['values'];

        self::assertSame(['op' => 'create_record', 'ref' => 'auftrag', 'node' => 5], $list[0]);
        self::assertSame('3', $values['21']);
        self::assertSame('40', $values['22']);
        self::assertSame([['30' => '310', '31' => '50']], array_values($values['23']));
    }

    /** Stefan 26.12.2026: «wir produzieren kein Projekt, sondern eine Revision» — an order builds exactly one revision. */
    public function testAnOrderBuildsExactlyOneRevision(): void
    {
        try {
            (new OrderChanges($this->s()))->create(100, [305, 310], '1', null, 'x');
            self::fail('refused');
        } catch (ManufacturingError $e) {
            self::assertSame('one_revision_per_order', $e->reason);
        }

        $planned = new BuildOrder(9, 'A', 100, 1, 'order_planned', null, null, null, [new Assembly(61, 305, [], [])]);

        try {
            (new OrderChanges($this->s()))->setBoards($planned, [305, 320], [305 => 200, 320 => 202]);
            self::fail('refused');
        } catch (ManufacturingError $e) {
            self::assertSame('one_revision_per_order', $e->reason);
        }

        // Another revision instead of the one built stays possible while planned (D-1373).
        self::assertNotSame([], (new OrderChanges($this->s()))->setBoards($planned, [306], [305 => 200, 306 => 200]));
    }

    /** Stefan 21.11. 10:34: plans are added, dropped, and another revision of a built board keeps its assembly. */
    public function testPlansAreAddedDroppedAndSwapped(): void
    {
        $order   = new BuildOrder(9, 'A', 100, 1, 'order_planned', null, null, null, [new Assembly(61, 305, [], []), new Assembly(62, 310, [], [])]);
        $changes = (new OrderChanges($this->s()))->setBoards($order, [306, 320], [305 => 200, 306 => 200, 310 => 201, 320 => 202]);

        self::assertSame([
            ['op' => 'set_values', 'record' => '61', 'values' => ['30' => '306']],
            ['op' => 'remove_record', 'record' => '62'],
            ['op' => 'set_values', 'record' => '9', 'values' => ['23' => ['n1' => ['30' => '320', '31' => '50']]]],
        ], $changes);
        self::assertSame([], (new OrderChanges($this->s()))->setBoards($order, [305, 310], []));
    }

    public function testThePlansStayOnceTheOrderLeftPlanningOrWhenNoneIsLeft(): void
    {
        $changes = new OrderChanges($this->s());
        $staged  = new BuildOrder(9, 'A', 100, 1, 'order_staging', null, null, null, [new Assembly(61, 305, [], [])]);
        $planned = new BuildOrder(9, 'A', 100, 1, 'order_planned', null, null, null, [new Assembly(61, 305, [], [])]);

        foreach ([[$staged, [306]], [$planned, []]] as [$order, $revisions]) {
            try {
                $changes->setBoards($order, $revisions, []);
                self::fail('refused');
            } catch (ManufacturingError $e) {
                self::assertContains($e->reason, ['boards_fixed', 'no_board_chosen']);
            }
        }
    }

    /** The preview keeps the assemblies of the plans it keeps and adds empty ones for new plans. */
    public function testThePreviewShowsTheChosenPlans(): void
    {
        $order   = new BuildOrder(9, 'A', 100, 1, 'order_planned', null, null, null, [new Assembly(61, 305, [], [4]), new Assembly(62, 310, [], [])]);
        $preview = $order->withRevisions([310, 320]);

        self::assertSame([[62, 310], [-1, 320]], array_map(static fn (Assembly $a): array => [$a->id, $a->revision], $preview->assemblies));
    }

    /** Stefan 13.12.2026 «Planung überspringen»: the new order starts in «Bereitstellung»; a model without it keeps «Planung». */
    public function testSkipPlanningStartsInStaging(): void
    {
        self::assertSame('44', (new OrderChanges($this->s()))->create(100, [305], '1', 7, 'x', false, true)[1]['values']['22']);
        self::assertSame('40', (new OrderChanges($this->s()))->create(100, [305], '1', null, 'x')[1]['values']['22']);

        $raw = self::S;
        unset($raw['values']['order_staging']);
        self::assertSame('40', (new OrderChanges(Structure::fromArray($raw)))->create(100, [305], '1', null, 'x', false, true)[1]['values']['22']);
    }

    /** Live 20.12. (Auftrag 138338): skipping planning without a box left the order no step to get one in. */
    public function testSkipPlanningNeedsABox(): void
    {
        $this->expectException(ManufacturingError::class);
        (new OrderChanges($this->s()))->create(100, [305], '1', null, 'x', false, true);
    }

    /** Stefan 20.12.: the desired date comes with «Neuer Auftrag». */
    public function testDueGivenAtCreate(): void
    {
        $s = Structure::fromArray(['fields' => ['order_due' => 27] + self::S['fields']] + self::S);
        self::assertSame('2027-01-15', (new OrderChanges($s))->create(100, [305], '1', null, 'x', false, false, '2027-01-15')[1]['values']['27']);
    }

    public function testProjectWithoutBoardsIsRefused(): void
    {
        $this->expectException(ManufacturingError::class);
        (new OrderChanges($this->s()))->create(100, [], '1', null, 'x');
    }

    public function testCountMustBePositive(): void
    {
        $this->expectException(ManufacturingError::class);
        (new OrderChanges($this->s()))->create(100, [305], '0', null, 'x');
    }

    /** His s7vrm, 10 pieces, 2 built: every position on 2 boards but the coil; the order goes «in Bau». */
    public function testFittedCountsAreAddedAndStartThePlannedOrder(): void
    {
        $order   = $this->order('40', [[[], 0]]);
        $changes = (new OrderChanges($this->s()))->updateAssembly($order, 600, [700 => 2, 701 => 0], [], [700, 701], [], null, null, 'Spule erst durchmessen', '2026-11-04');

        // Review F11: the choice «nicht verwenden» is unchanged, so it is not written.
        self::assertSame(['34' => ['f700' => ['35' => '700', '36' => '2']], '33' => 'Spule erst durchmessen'], $changes[0]['values']);
        self::assertSame(['22' => '41', '24' => '2026-11-04'], $changes[1]['values']);
    }

    public function testAnExistingCountIsRewrittenInPlace(): void
    {
        $changes = (new OrderChanges($this->s()))->updateAssembly($this->order('41', [[[700 => 2], 0]]), 600, [700 => 1], [], [700], [], null, null, null, '2026-11-04');

        // Review F11: nothing else of the assembly changed, so the count is the only write.
        self::assertSame([['op' => 'set_values', 'record' => '800', 'values' => ['36' => '1']]], $changes);
    }

    /** N21 (2.0): after the act «Menge» of a fitting is a unit value — the part «0» gets the number, a new one also «Stück». */
    public function testCountsAreWrittenAsUnitValuePartsAfterTheAct(): void
    {
        $amount  = ['number' => 4234, 'unit' => 4236, 'piece' => 4062];
        $added   = (new OrderChanges($this->s(), $amount))->updateAssembly($this->order('41', [[[], 0]]), 600, [700 => 2], [], [700], [], null, null, null, '2026-11-04');
        $changed = (new OrderChanges($this->s(), $amount))->updateAssembly($this->order('41', [[[700 => 2], 0]]), 600, [700 => 1], [], [700], [], null, null, null, '2026-11-04');

        self::assertSame(['34' => ['f700' => ['35' => '700', '36' => ['0' => ['4234' => '2', '4236' => '4062']]]]], $added[0]['values']);
        self::assertSame([['op' => 'set_values', 'record' => '800', 'values' => ['36' => ['0' => ['4234' => '1']]]]], $changed);
    }

    public function testASaveThatChangesNothingWritesNothing(): void
    {
        $changes = (new OrderChanges($this->s()))->updateAssembly($this->order('41', [[[], 0]]), 600, [], [], [700, 701], [], null, null, null, '2026-11-04');

        self::assertSame([], $changes);
    }

    /** D-1763: parts one by one — 2 of 3 per board is stored as 2, the bound is parts per board × boards. */
    public function testPartsAreStoredOneByOne(): void
    {
        $changes = (new OrderChanges($this->s()))->updateAssembly($this->order('41', [[[700 => 2], 0]]), 600, [700 => 5.0], [], [700], [], null, null, null, '2026-11-04', [700 => 3.0]);

        self::assertSame([['op' => 'set_values', 'record' => '800', 'values' => ['36' => '5']]], $changes);
        $this->expectException(ManufacturingError::class);
        (new OrderChanges($this->s()))->updateAssembly($this->order('41', [[[], 0]]), 600, [700 => 31.0], [], [700], [], null, null, null, '2026-11-04', [700 => 3.0]);
    }

    /** D-1763, once: 2 boards of a position with 3 per board become 6 parts; 1 per board and unknown counts stay. */
    public function testStoredBoardsBecomeParts(): void
    {
        $order   = $this->order('41', [[[700 => 2, 701 => 2, 702 => 1], 0]]);
        $changes = (new OrderChanges($this->s()))->piecesFromBoards($order, [305 => [['id' => 700, 'count' => 3.0], ['id' => 701, 'count' => 1.0]]]);

        self::assertSame([['op' => 'set_values', 'record' => '800', 'values' => ['36' => '6']]], $changes);
    }

    public function testCountsStayWithinThePieces(): void
    {
        $this->expectException(ManufacturingError::class);
        (new OrderChanges($this->s()))->updateAssembly($this->order('40', [[[], 0]]), 600, [700 => 11], [], [700], [], null, null, null, '2026-11-04');
    }

    public function testOnlyAnOptionMayBeLeftOut(): void
    {
        $this->expectException(ManufacturingError::class);
        (new OrderChanges($this->s()))->updateAssembly($this->order('40', [[[], 0]]), 600, [], [700], [700, 701], [701], null, null, null, '2026-11-04');
    }

    /** D-1652, D-1653: «später» and «nicht im Lieferumfang» are written only where they change; «nicht verwenden» wins. */
    public function testDeferredPositionsAreWrittenOnlyWhereTheyChange(): void
    {
        $s       = Structure::fromArray(array_merge_recursive(self::S, ['fields' => ['assembly_later' => 60, 'assembly_not_supplied' => 61]]));
        $order   = new BuildOrder(500, 'A', 100, 1, 'order_test', null, null, null, [new Assembly(600, 305, [], [702], later: [700])]);
        $changes = (new OrderChanges($s))->setDeferred($order, 600, [], [700], [700, 701, 702]);

        self::assertSame([['op' => 'set_values', 'record' => '600', 'values' => ['60' => ['values' => []], '61' => ['values' => ['700']]]]], $changes);
        self::assertSame([], (new OrderChanges($s))->setDeferred($order, 600, [700, 702], [], [700, 701, 702]));
    }

    public function testADeferredPositionMustBeOnTheRevision(): void
    {
        $s = Structure::fromArray(array_merge_recursive(self::S, ['fields' => ['assembly_later' => 60, 'assembly_not_supplied' => 61]]));
        $this->expectException(ManufacturingError::class);
        (new OrderChanges($s))->setDeferred(new BuildOrder(500, 'A', 100, 1, 'order_building', null, null, null, [new Assembly(600, 305, [], [])]), 600, [999], [], [700]);
    }

    public function testOrderClosesOnlyWhenEveryBoardIsDone(): void
    {
        $changes = new OrderChanges($this->s());
        self::assertSame(['22' => '42', '25' => '2026-11-04'], $changes->setStep($this->order('41', [[[700 => 3], 3]]), 'order_done', '2026-11-04')[0]['values']);

        $this->expectException(ManufacturingError::class);
        $changes->setStep($this->order('41', [[[700 => 3], 2]]), 'order_done', '2026-11-04');
    }

    /** D-1419: «Test» once all boards are completed; a partial completion stays «In Fertigung». */
    public function testTestStepOnlyWhenEveryBoardIsCompleted(): void
    {
        $changes = new OrderChanges($this->s());
        self::assertSame(['22' => '45'], $changes->setStep($this->order('41', [[[700 => 3], 3]]), 'order_test', '2026-11-17')[0]['values']);
        self::assertSame('order_test', $this->order('45', [[[700 => 3], 3]])->step);

        try {
            $changes->setStep($this->order('41', [[[700 => 3], 1]]), 'order_test', '2026-11-17');
            self::fail('a partial completion must not go to «Test»');
        } catch (ManufacturingError $e) {
            self::assertSame('assemblies_not_done', $e->reason);
        }

        $this->expectException(ManufacturingError::class);
        $changes->setStep($this->order('42', [[[700 => 3], 3]]), 'order_test', '2026-11-17');
    }

    /** D-1419: «Fertiggestellt» from «Test» only when every board passed or is scrapped. */
    public function testTestsSettleWhenEveryBoardPassedOrIsScrapped(): void
    {
        $order = $this->order('45', [[[700 => 3], 3]]);

        self::assertTrue($order->testsSettled(['passed', 'scrapped', 'passed']));
        self::assertFalse($order->testsSettled(['passed', 'failed', 'passed']));
        self::assertFalse($order->testsSettled(['passed', 'untested']));
        self::assertSame(2, $order->openTests(['passed', 'failed', 'untested', 'scrapped']));
        self::assertSame(0, $order->openTests(['passed', 'scrapped']));
        self::assertFalse($order->testsSettled([]));
        self::assertFalse($this->order('41', [[[700 => 3], 2]])->testsSettled(['passed', 'passed']));
    }

    public function testReopenGoesBackToBuildingAndClearsTheEnd(): void
    {
        // A finished order is taken up again only where the model has no «Test» (with it: «← Zurück in Test»).
        $raw = self::S;
        unset($raw['values']['order_test']);
        $plain = new OrderChanges(Structure::fromArray($raw));
        self::assertSame(['22' => '41', '25' => ''], $plain->setStep($this->order('42', [[[700 => 3], 3]]), 'reopen', '2026-11-04')[0]['values']);
        self::assertSame(['22' => '40', '25' => ''], (new OrderChanges($this->s()))->setStep($this->order('43', [[[], 0]]), 'reopen', '2026-11-04')[0]['values']);
    }

    /** Nacht-Review 12.12., A9: «Wieder aufnehmen» is refused for an order that has not ended — its step stays as it is. */
    public function testReopenIsRefusedForAnOrderThatHasNotEnded(): void
    {
        $changes = new OrderChanges($this->s());

        // «Planung», «Bereitstellung», «In Bau», «Test», and «Fertig» in a model with «Test».
        foreach (['40', '44', '41', '45', '42'] as $status) {
            try {
                $changes->setStep($this->order($status, [[[700 => 3], 3]]), 'reopen', '2026-11-04');
                self::fail('reopen out of status ' . $status . ' is refused');
            } catch (ManufacturingError $error) {
                self::assertSame('unknown_status', $error->reason);
            }
        }
    }

    /** D-1464: with «Fehlgeschlagen» in the model an assembly holds only that mark — none at creation. */
    public function testWithTheFailedValueANewAssemblyHasNoStatus(): void
    {
        $raw                           = self::S;
        $raw['values']['order_failed'] = 46;
        unset($raw['values']['build_open'], $raw['values']['build_parts'], $raw['values']['build_assembled'], $raw['values']['build_tested'], $raw['values']['build_done']);
        $s = Structure::fromArray($raw);

        self::assertSame([], $s->missing(), 'the old assembly steps are no longer needed');
        $list = (new OrderChanges($s))->create(100, [305], '1', null, 'A');
        self::assertSame([['30' => '305']], array_values($list[1]['values']['23']));
    }

    /** D-1464: «Fehlgeschlagen» is the whole order's — only from «Fertig», with a finding added to the order's note. */
    public function testMarkFailedOnlyAfterDoneWithAFinding(): void
    {
        $raw                           = self::S;
        $raw['values']['order_failed'] = 46;
        $raw['fields']['order_note']   = 27;
        $s       = Structure::fromArray($raw);
        $changes = new OrderChanges($s);
        $done    = (new BuildOrders($s))->one(500, new Table([500 => [10 => ['A'], 20 => ['100'], 21 => ['1'], 22 => ['42'], 23 => ['600'], 27 => ['alt']]]), new Table([600 => [30 => ['305'], 38 => ['1']]]), new Table([]));

        self::assertSame([['op' => 'set_values', 'record' => '500', 'values' => ['22' => '46', '27' => "alt\nBauplan falsch"]]], $changes->markFailed($done, ' Bauplan falsch '));

        try {
            $changes->markFailed($done, ' ');
            self::fail('a failure without a finding is refused');
        } catch (ManufacturingError) {
        }

        $running = (new BuildOrders($s))->one(500, new Table([500 => [10 => ['A'], 20 => ['100'], 21 => ['1'], 22 => ['41'], 23 => ['600']]]), new Table([600 => [30 => ['305']]]), new Table([]));
        $this->expectException(ManufacturingError::class);
        $changes->markFailed($running, 'x');
    }

    /** D-1464: the stored «Fehlgeschlagen» is read as the order's step, closes it, and «Wieder aufnehmen» takes it back. */
    public function testAFailedOrderIsClosedAndReopenTakesItBack(): void
    {
        $raw                           = self::S;
        $raw['values']['order_failed'] = 46;
        $s      = Structure::fromArray($raw);
        $failed = (new BuildOrders($s))->one(500, new Table([500 => [10 => ['A'], 20 => ['100'], 21 => ['1'], 22 => ['46'], 23 => ['600']]]), new Table([600 => [30 => ['305'], 34 => ['800'], 38 => ['1']]]), new Table([800 => [35 => ['700'], 36 => ['1']]]));

        self::assertSame('order_failed', $failed->step);
        self::assertTrue($failed->isClosed());
        self::assertSame([['op' => 'set_values', 'record' => '500', 'values' => ['22' => '41', '25' => '']]], (new OrderChanges($s))->setStep($failed, 'reopen', '2026-11-18'));
    }

    /** D-1460: the systems' ids are optional — without them nothing is missing and nothing is offered. */
    public function testSystemsAreOptional(): void
    {
        $raw                               = self::S;
        $raw['fields']['hardware_systems'] = 60;
        $s                                 = Structure::fromArray($raw);

        self::assertSame([], $s->missing());
        self::assertTrue($s->hasField('hardware_systems'));
        self::assertFalse($s->hasField('board_systems'));
    }

    /** @param list<array{0: array<int, int>, 1: int}> $parts fitted (position → boards) and finished boards per assembly, ids from 600, fitted parts from 800 */
    private function order(string $status, array $parts): \TaxmodManufacturing\Core\BuildOrder
    {
        $assemblies = [];
        $fittings   = [];
        $next       = 800;

        foreach ($parts as $i => [$fitted, $done]) {
            $ids = [];

            foreach ($fitted as $position => $boards) {
                $fittings[$next] = [35 => [(string) $position], 36 => [(string) $boards]];
                $ids[]           = (string) $next++;
            }

            $assemblies[600 + $i] = [30 => ['305'], 34 => $ids, 38 => [(string) $done]];
        }

        $orders = new Table([500 => [10 => ['Fertigung s7vrm'], 20 => ['100'], 21 => ['3'], 22 => [$status], 23 => array_map('strval', array_keys($assemblies))]]);

        return (new BuildOrders($this->s()))->one(500, $orders, new Table($assemblies), new Table($fittings));
    }

    public function testIntoBuildingWithMissingPartsNeedsAReasonAndKeepsOnlyIt(): void
    {
        $changes = new OrderChanges($this->s());
        $order   = new \TaxmodManufacturing\Core\BuildOrder(9, 'A', 1, 2, 'order_staging', 70, null, null, []);

        self::assertSame('44', (new OrderChanges($this->s()))->setStep(new \TaxmodManufacturing\Core\BuildOrder(9, 'A', 1, 2, 'order_planned', 70, null, null, []), 'order_staging', '2026-11-13')[0]['values']['22']);

        try {
            $changes->setStep($order, 'order_building', '2026-11-13', 3, ' ');
            self::fail('a shortage without a reason must be refused');
        } catch (ManufacturingError $e) {
            self::assertSame('shortage_without_reason', $e->reason);
        }

        $values = $changes->setStep($order, 'order_building', '2026-11-13', 3, 'Spule kommt Montag')[0]['values'];
        self::assertSame(['22' => '41', '24' => '2026-11-13', '26' => 'Spule kommt Montag'], $values);
        self::assertSame('', $changes->setStep($order, 'order_building', '2026-11-13', 0, 'egal')[0]['values']['26']);
    }

    public function testBuildingComesOnlyOutOfStagingWhereTheModelHasIt(): void
    {
        $planned = new \TaxmodManufacturing\Core\BuildOrder(9, 'A', 1, 2, 'order_planned', 70, null, null, []);

        try {
            (new OrderChanges($this->s()))->setStep($planned, 'order_building', '2026-12-03');
            self::fail('D-1300: «Planung» → «Bau» skips «Bereitstellung»');
        } catch (ManufacturingError $e) {
            self::assertSame('unknown_status', $e->reason);
        }

        $values = self::S['values'];
        unset($values['order_staging']);
        $withoutStaging = Structure::fromArray(['values' => $values] + self::S);

        self::assertSame('41', (new OrderChanges($withoutStaging))->setStep($planned, 'order_building', '2026-12-03')[0]['values']['22']);
    }

    public function testHeadChangesOnlyWhilePlannedAndSwapsTheOneRevision(): void
    {
        $changes = new OrderChanges($this->s());
        $list    = $changes->setHead($this->order('40', [[[], 0]]), '5', 310);

        self::assertSame(['21' => '5'], $list[0]['values']);
        self::assertSame(['op' => 'set_values', 'record' => '600', 'values' => ['30' => '310']], $list[1]);
        self::assertCount(1, $changes->setHead($this->order('40', [[[], 0]]), '5', 305));
    }

    public function testWishedDateIsOptionalAndADay(): void
    {
        $s       = Structure::fromArray(['fields' => ['order_due' => 27] + self::S['fields']] + self::S);
        $changes = new OrderChanges($s);

        self::assertSame(['21' => '3', '27' => '2026-12-01'], $changes->setHead($this->order('40', [[[], 0]]), '3', null, '2026-12-01')[0]['values']);
        self::assertSame(['21' => '3'], $changes->setHead($this->order('40', [[[], 0]]), '3', null, '')[0]['values']);
        self::assertSame(['21' => '3'], (new OrderChanges($this->s()))->setHead($this->order('40', [[[], 0]]), '3', null, '2026-12-01')[0]['values']);
        // Stefan 20.12.: after «Planung» the desired date stands.
        self::assertSame(['21' => '3'], $changes->setHead($this->order('41', [[[], 0]]), '3', null, '2026-12-01')[0]['values']);

        $this->expectException(ManufacturingError::class);
        $changes->setHead($this->order('40', [[[], 0]]), '3', null, '1.12.2026');
    }

    public function testCountChangesInEveryOpenStepButNeverBelowTheFinishedBoards(): void
    {
        $changes = new OrderChanges($this->s());

        // D-1300: «In Fertigung» changes the count, never the revision.
        self::assertSame([['op' => 'set_values', 'record' => '500', 'values' => ['21' => '2']]], $changes->setHead($this->order('41', [[[], 2]]), '2', 310));

        try {
            $changes->setHead($this->order('41', [[[], 2]]), '1', null);
            self::fail('below the finished boards');
        } catch (ManufacturingError $e) {
            self::assertSame('count_below_done', $e->reason);
        }

        $this->expectException(ManufacturingError::class);
        $changes->setHead($this->order('42', [[[], 0]]), '5', null);
    }

    public function testStepBackUntilTheFirstFittedBoard(): void
    {
        $changes = new OrderChanges($this->s());

        self::assertSame(['22' => '40'], $changes->stepBack($this->order('44', [[[], 0]]))[0]['values']);
        self::assertSame(['22' => '44'], $changes->stepBack($this->order('41', [[[], 0]]))[0]['values']);

        $this->expectException(ManufacturingError::class);
        $changes->stepBack($this->order('41', [[[700 => 1], 0]]));
    }
}
