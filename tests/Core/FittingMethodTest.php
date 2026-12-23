<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\FittingMethod;

final class FittingMethodTest extends TestCase
{
    #[Test]
    public function smd_is_preset_to_reflow_and_through_hole_to_hand(): void
    {
        self::assertSame('reflow', FittingMethod::preset(['Widerstand 10k · 0805', 'Widerstände', 'Passive']));
        self::assertSame('reflow', FittingMethod::preset(['NE555', 'SOIC-8']));
        self::assertSame('reflow', FittingMethod::preset(['BC847', 'SOT-23']));
        self::assertSame('reflow', FittingMethod::preset(['Kondensator', 'SMD Kondensatoren']));
        self::assertSame('hand', FittingMethod::preset(['NE555 · DIP-8', 'Timer']));
        self::assertSame('hand', FittingMethod::preset(['Stiftleiste 2,54 mm', 'Steckverbinder']));
    }

    #[Test]
    public function the_stored_value_wins_and_reflow_comes_first(): void
    {
        self::assertSame('hand', FittingMethod::of('hand', ['SOIC-8']));
        self::assertSame('reflow', FittingMethod::of('', ['SOIC-8']));
        self::assertSame('none', FittingMethod::of('none', ['SOIC-8']));
        self::assertSame(['b', 'a', 'c'], array_column(FittingMethod::sort([['id' => 'a', 'method' => 'hand'], ['id' => 'b', 'method' => 'reflow'], ['id' => 'c', 'method' => 'hand']]), 'id'));
    }
}
