<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\Core\BuildOrders;
use TaxmodManufacturing\Core\OrderChanges;
use TaxmodManufacturing\Core\Structure;
use TaxmodManufacturing\Core\Table;
use TaxmodManufacturing\Core\Demand;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\Core\Variants;

/** D-1598: an assembly builds one variant of its revision; positions of the others drop out like a left-out one. */
final class VariantsTest extends TestCase
{
    private const ROUND    = 9001;
    private const ORIGINAL = 9002;

    /** Atari Nano: 701 the Nano (always), 702 round socket + 703 round header (Rundpin), 704 spring socket (Originalpins). */
    private const POSITIONS = [701 => 0, 702 => self::ROUND, 703 => self::ROUND, 704 => self::ORIGINAL];

    public function testWithoutAChoiceTheFirstVariantIsBuilt(): void
    {
        self::assertSame([704], Variants::leftOut(self::POSITIONS, [self::ROUND, self::ORIGINAL], 0));
    }

    public function testTheChosenVariantIsBuilt(): void
    {
        self::assertSame([702, 703], Variants::leftOut(self::POSITIONS, [self::ROUND, self::ORIGINAL], self::ORIGINAL));
    }

    public function testAnotherChoiceShownBeforeSavingSwapsTheLeftOutPositions(): void
    {
        $variants = [self::ROUND, self::ORIGINAL];
        // 799: packaging of another art of order (D-1618) — stays out whatever variant is shown.
        $saved    = new Assembly(600, 305, [], [], variantOut: [...Variants::leftOut(self::POSITIONS, $variants, 0), 799], variant: self::ROUND);
        $shown    = Variants::rechosen($saved, self::POSITIONS, $variants, self::ORIGINAL);

        self::assertSame(self::ORIGINAL, $shown->variant);
        self::assertEqualsCanonicalizing([702, 703, 799], $shown->variantOut);
        self::assertSame($saved, Variants::rechosen($saved, self::POSITIONS, $variants, self::ROUND));
        self::assertEqualsCanonicalizing([704, 799], Variants::rechosen($shown, self::POSITIONS, $variants, 0)->variantOut);
    }

    public function testTheOrderShowsTheChosenVariantOnlyForItsAssembly(): void
    {
        $named = [305 => ['variants' => [self::ROUND, self::ORIGINAL], 'positions' => self::POSITIONS]];
        $order = new BuildOrder(500, 'A', 1, 1, 'order_planned', null, null, null, [
            new Assembly(600, 305, [], [], variantOut: [704], variant: self::ROUND),
            new Assembly(601, 306, [], []),
        ]);
        $shown = $order->withVariants([600 => self::ORIGINAL, 601 => self::ORIGINAL], $named);

        self::assertSame([702, 703], $shown->assemblies[0]->variantOut);
        self::assertSame($order->assemblies[1], $shown->assemblies[1]);
    }

    public function testARevisionWithoutVariantsBuildsEverything(): void
    {
        self::assertSame([], Variants::leftOut([701 => 0, 702 => 0], [], 0));
    }

    public function testAVariantOfAnotherRevisionFallsBackToTheDefaultAndIsRefused(): void
    {
        self::assertSame(self::ROUND, Variants::effective([self::ROUND, self::ORIGINAL], 4711));
        Variants::assertOffered([self::ROUND, self::ORIGINAL], 0);
        Variants::assertOffered([self::ROUND, self::ORIGINAL], self::ORIGINAL);

        $this->expectException(ManufacturingError::class);
        Variants::assertOffered([self::ROUND, self::ORIGINAL], 4711);
    }

    public function testTheDemandCountsOnlyTheChosenVariant(): void
    {
        $out      = Variants::leftOut(self::POSITIONS, [self::ROUND, self::ORIGINAL], self::ORIGINAL);
        $assembly = new Assembly(600, 305, [], [], variantOut: $out);
        $list     = [];

        foreach (array_keys(self::POSITIONS) as $position) {
            $list[] = ['id' => $position, 'thing' => 50000 + $position, 'count' => 2.0, 'fitting' => '', 'ref' => 'A1'];
        }

        $rows   = Demand::of([$assembly], [305 => $list], 1, [])[600];
        $needed = array_column($rows, 'needed', 'position');

        self::assertSame([701 => 2.0, 704 => 2.0], $needed);
        self::assertArrayNotHasKey(702, $needed);
        self::assertArrayNotHasKey(703, $needed);
    }

    private function structure(): Structure
    {
        return Structure::fromArray([
            'nodes'  => ['project' => 1, 'board' => 2, 'board_revision' => 3, 'bom_position' => 4, 'order' => 5, 'assembly' => 6, 'fitting' => 7, 'variant' => 8],
            'fields' => [
                'label' => 10, 'project_boards' => 11, 'board_revisions' => 12, 'revision_positions' => 13, 'position_part' => 14, 'position_count' => 15,
                'order_project' => 20, 'order_count' => 21, 'order_status' => 22, 'order_assemblies' => 23,
                'assembly_revision' => 30, 'assembly_unused' => 32, 'assembly_fitted' => 34, 'fitting_position' => 35, 'fitting_pieces' => 36,
                'assembly_variant' => 39,
            ],
            'values' => ['order_planned' => 40, 'order_staging' => 44, 'order_building' => 41, 'order_done' => 42, 'order_cancelled' => 43, 'order_failed' => 46],
        ]);
    }

    public function testAnOrderReadsTheChosenVariantAndLeavesTheOthersOut(): void
    {
        $orders     = new Table([500 => [20 => ['100'], 21 => ['1'], 22 => ['40'], 23 => ['600']]]);
        $assemblies = new Table([600 => [30 => ['305'], 39 => [(string) self::ORIGINAL]]]);
        $variants   = [305 => ['variants' => [self::ROUND, self::ORIGINAL], 'positions' => self::POSITIONS]];
        $part       = (new BuildOrders($this->structure()))->one(500, $orders, $assemblies, new Table([]), [], [], $variants)->assemblies[0];

        self::assertSame(self::ORIGINAL, $part->variant);
        self::assertSame([702, 703], $part->variantOut);
        self::assertSame([], $part->unused);
    }

    public function testChoosingStoresOnlyAChangeAndTheDefaultAsEmpty(): void
    {
        $changes = new OrderChanges($this->structure());
        $order   = new BuildOrder(500, 'A', 100, 1, 'order_planned', null, null, null, []);
        $default = new Assembly(600, 305, [], [], variant: self::ROUND);
        $chosen  = new Assembly(600, 305, [], [], variant: self::ORIGINAL);
        $named   = [self::ROUND, self::ORIGINAL];

        self::assertSame([], $changes->setVariant($order, $default, 0, $named));
        self::assertSame([['op' => 'set_values', 'record' => '600', 'values' => ['39' => (string) self::ORIGINAL]]], $changes->setVariant($order, $default, self::ORIGINAL, $named));
        self::assertSame([['op' => 'set_values', 'record' => '600', 'values' => ['39' => '']]], $changes->setVariant($order, $chosen, self::ROUND, $named));

        $this->expectException(ManufacturingError::class);
        $changes->setVariant($order, $default, 4711, $named);
    }

    public function testTheVariantIsFixedOnceTheBuildHasStarted(): void
    {
        $this->expectException(ManufacturingError::class);
        (new OrderChanges($this->structure()))->setVariant(new BuildOrder(500, 'A', 100, 1, 'order_building', null, null, null, []), new Assembly(600, 305, [], []), 9002, [9001, 9002]);
    }
    /** D-1644 S3: reading only the positions of variant revisions gives what the whole parts-list node gives. */
    public function testOnlyThePositionsOfVariantRevisionsAreReadAndTheAnswerIsTheSame(): void
    {
        [$variantsField, $positionsField, $variantField] = [41, 42, 43];
        $revisions = new Table([
            305 => [$variantsField => [(string) self::ROUND, (string) self::ORIGINAL], $positionsField => ['701', '702', '703', '704']],
            306 => [$positionsField => ['801', '802']],
        ]);
        $rows  = [
            701 => [], 702 => [$variantField => [(string) self::ROUND]], 703 => [$variantField => [(string) self::ROUND]],
            704 => [$variantField => [(string) self::ORIGINAL]], 801 => [$variantField => ['77']], 802 => [],
        ];
        $whole = new Table($rows);
        $read  = Variants::positionsToRead($revisions, $variantsField, $positionsField);
        $only  = new Table(array_intersect_key($rows, array_flip($read)));

        self::assertSame([701, 702, 703, 704], $read, 'the revision without variants is not read');
        self::assertSame(
            Variants::ofRevisions($revisions, $whole, $variantsField, $positionsField, $variantField),
            Variants::ofRevisions($revisions, $only, $variantsField, $positionsField, $variantField)
        );
        self::assertSame([305 => ['variants' => [self::ROUND, self::ORIGINAL], 'positions' => self::POSITIONS]],
            Variants::ofRevisions($revisions, $only, $variantsField, $positionsField, $variantField));
    }
}
