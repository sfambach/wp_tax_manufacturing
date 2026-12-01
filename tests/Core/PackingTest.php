<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\BuildOrders;
use TaxmodManufacturing\Core\Demand;
use TaxmodManufacturing\Core\Packing;
use TaxmodManufacturing\Core\Structure;
use TaxmodManufacturing\Core\Table;

/** D-1618: packaging lines of a revision count like positions; a line meant for another art of order drops out. */
final class PackingTest extends TestCase
{
    private const FITTING = 47;
    private const KIT     = 48;

    /** 801 bag for the board (both arts), 802 bag for the parts (kit only), 803 padding (fitting only). */
    private const LINES = [801 => [], 802 => [self::KIT], 803 => [self::FITTING]];

    public function testALineWithoutArtBelongsToEveryOrder(): void
    {
        self::assertSame([802], Packing::leftOut(self::LINES, self::FITTING));
        self::assertSame([803], Packing::leftOut(self::LINES, self::KIT));
    }

    public function testWithoutArtsInTheModelNothingDropsOut(): void
    {
        self::assertSame([], Packing::leftOut(self::LINES, 0));
    }

    public function testAnOrderWithoutArtIsFittingAndLeavesTheKitLinesOut(): void
    {
        $orders     = new Table([500 => [20 => ['100'], 21 => ['1'], 22 => ['40'], 23 => ['600']]]);
        $assemblies = new Table([600 => [30 => ['305']]]);
        $part       = (new BuildOrders($this->structure()))->one(500, $orders, $assemblies, new Table([]), [], [], [], [305 => self::LINES])->assemblies[0];

        self::assertSame([802], $part->variantOut);
        self::assertSame([], $part->unused);
    }

    public function testAKitOrderLeavesTheFittingLinesOut(): void
    {
        $orders     = new Table([500 => [20 => ['100'], 21 => ['1'], 22 => ['40'], 23 => ['600'], 25 => [(string) self::KIT]]]);
        $assemblies = new Table([600 => [30 => ['305']]]);
        $part       = (new BuildOrders($this->structure()))->one(500, $orders, $assemblies, new Table([]), [], [], [], [305 => self::LINES])->assemblies[0];

        self::assertSame([803], $part->variantOut);
    }

    public function testAPackagingLineIsNeededLikeAPosition(): void
    {
        $lists = [305 => [
            ['id' => 701, 'thing' => 9100, 'count' => 1.0, 'fitting' => ''],
            ['id' => 801, 'thing' => 9200, 'count' => 2.0, 'fitting' => ''],
            ['id' => 802, 'thing' => 9300, 'count' => 1.0, 'fitting' => ''],
        ]];
        $rows  = Demand::of([new Assembly(600, 305, [], [], variantOut: [802])], $lists, 3, [9200 => 4.0])[600];

        $bag = array_values(array_filter($rows, static fn (array $row): bool => $row['position'] === 801))[0];
        self::assertSame(6.0, $bag['needed']);
        self::assertSame(2.0, $bag['missing']);
        self::assertSame([701, 801], array_column($rows, 'position'));
    }

    private function structure(): Structure
    {
        return Structure::fromArray([
            'nodes'  => ['project' => 1, 'board' => 2, 'board_revision' => 3, 'bom_position' => 4, 'order' => 5, 'assembly' => 6, 'fitting' => 7],
            'fields' => [
                'label' => 10, 'project_boards' => 11, 'board_revisions' => 12, 'revision_positions' => 13, 'position_part' => 14, 'position_count' => 15,
                'order_project' => 20, 'order_count' => 21, 'order_status' => 22, 'order_assemblies' => 23, 'order_art' => 25,
                'assembly_revision' => 30, 'assembly_unused' => 32, 'assembly_fitted' => 34, 'fitting_position' => 35, 'fitting_boards' => 36,
            ],
            'values' => ['order_planned' => 40, 'order_staging' => 44, 'order_building' => 41, 'order_done' => 42, 'order_cancelled' => 43, 'order_failed' => 46, 'art_fitting' => self::FITTING, 'art_kit' => self::KIT],
        ]);
    }
}
