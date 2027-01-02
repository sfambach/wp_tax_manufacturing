<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\Core\ProductionSettings;

final class ProductionSettingsTest extends TestCase
{
    public function testNothingStoredGivesEbayTwoDays(): void
    {
        self::assertSame(['eBay' => 2], ProductionSettings::fromArray([])->deadlines);
        self::assertSame([], ProductionSettings::fromArray(['deadlines' => []])->deadlines);
    }

    public function testRowsWithoutChannelAreDroppedAndDaysMustBeWhole(): void
    {
        $settings = ProductionSettings::fromRows(['eBay', ' Shop ', ''], ['3', '0', '']);

        self::assertSame(['deadlines' => ['eBay' => 3, 'Shop' => 0], 'label' => 0, 'wage' => 15.0, 'setup' => 0.5, 'joint_rate' => 0.01, 'joint_minimum' => 0.5,
            'consumables' => ProductionSettings::DEFAULT_CONSUMABLES, 'skip_planning' => true, 'clear_on_delete' => false, 'board_order' => 0.5], $settings->toArray());
        self::assertSame(0.02, ProductionSettings::fromArray(ProductionSettings::fromRows(['eBay'], ['2'], 0, '', '', '0.02', '1', 'Lötzinn')->toArray())->jointRate);
        self::assertSame(49037, ProductionSettings::fromArray(ProductionSettings::fromRows(['eBay'], ['2'], 49037)->toArray())->label);
        self::assertSame($settings->deadlines, ProductionSettings::fromArray($settings->toArray())->deadlines);

        $this->expectException(ManufacturingError::class);
        ProductionSettings::fromRows(['eBay'], ['1,5']);
    }

    /** Stefan 13.12.2026: «Planung überspringen» is on until he switches it off. */
    public function testSkipPlanningIsOnByDefaultAndSwitchable(): void
    {
        self::assertTrue(ProductionSettings::fromArray([])->skipPlanning);
        self::assertFalse(ProductionSettings::fromArray(ProductionSettings::fromRows(['eBay'], ['2'], 0, '', '', '', '', null, false)->toArray())->skipPlanning);
        self::assertTrue(ProductionSettings::fromArray(['skip_planning' => true, 'clear_on_delete' => false])->skipPlanning);
    }

    /** Stefan 02.01.2027 (card): half an hour of work per purchase order of bare boards until he sets otherwise; 0 switches it off. */
    public function testBoardOrderHoursDefaultToHalfAnHourAndCanBeSwitchedOff(): void
    {
        self::assertSame(0.5, ProductionSettings::fromArray([])->boardOrderHours);
        self::assertSame(1.0, ProductionSettings::fromArray(ProductionSettings::fromRows([], [], 0, '', '', '', '', null, true, false, '1')->toArray())->boardOrderHours);
        self::assertSame(0.0, ProductionSettings::fromArray(ProductionSettings::fromRows([], [], 0, '', '', '', '', null, true, false, '0')->toArray())->boardOrderHours);
    }
}
