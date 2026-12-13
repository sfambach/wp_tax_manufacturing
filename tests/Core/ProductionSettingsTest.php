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
            'consumables' => ProductionSettings::DEFAULT_CONSUMABLES, 'skip_planning' => false], $settings->toArray());
        self::assertTrue(ProductionSettings::fromArray(ProductionSettings::fromRows([], [], 0, '', '', '', '', null, true)->toArray())->skipPlanning);
        self::assertFalse(ProductionSettings::fromArray([])->skipPlanning);
        self::assertSame(0.02, ProductionSettings::fromArray(ProductionSettings::fromRows(['eBay'], ['2'], 0, '', '', '0.02', '1', 'Lötzinn')->toArray())->jointRate);
        self::assertSame(49037, ProductionSettings::fromArray(ProductionSettings::fromRows(['eBay'], ['2'], 49037)->toArray())->label);
        self::assertSame($settings->deadlines, ProductionSettings::fromArray($settings->toArray())->deadlines);

        $this->expectException(ManufacturingError::class);
        ProductionSettings::fromRows(['eBay'], ['1,5']);
    }
}
