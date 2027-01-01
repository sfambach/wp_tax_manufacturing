<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\MadeMaterial;

/** Stefan 01.01.2027: one finished material per assembly variant (ESP32 BT2PS2: WROOM 147554, D1 mini 147555). */
final class MadeMaterialTest extends TestCase
{
    private const WROOM = 147554;
    private const D1    = 147555;

    public function testEachVariantTakesItsOwnMaterial(): void
    {
        $candidates = [149058 => self::WROOM, 150001 => self::D1];

        self::assertSame(149058, MadeMaterial::choose($candidates, self::WROOM));
        self::assertSame(150001, MadeMaterial::choose($candidates, self::D1));
    }

    public function testAVariantWithoutItsOwnMaterialGetsANewOne(): void
    {
        self::assertNull(MadeMaterial::choose([149058 => self::WROOM], self::D1));
    }

    public function testBeforeTheSplitTheRevisionsOneMaterialServesEveryVariant(): void
    {
        self::assertSame(149058, MadeMaterial::choose([149058 => 0], self::D1));
        self::assertSame(149058, MadeMaterial::choose([149058 => 0], self::WROOM));
    }

    public function testARevisionWithoutVariantsTakesItsMaterial(): void
    {
        self::assertSame(149058, MadeMaterial::choose([149058 => 0, 150002 => 0], 0));
        self::assertSame(149058, MadeMaterial::choose([150001 => self::D1, 149058 => self::WROOM], 0));
        self::assertNull(MadeMaterial::choose([], 0));
    }

    public function testTheVariantFollowsTheWholeName(): void
    {
        self::assertSame('#33072, bestückt · D1 mini', MadeMaterial::named('#33072, bestückt', 'D1 mini'));
        self::assertSame('#33072, Kit · WROOM', MadeMaterial::named('#33072, Kit', 'WROOM'));
        self::assertSame('#33072, bestückt', MadeMaterial::named('#33072, bestückt', ''));
    }

    public function testANodeWithoutTheVariantFieldMakesTheMaterialWithoutVariant(): void
    {
        self::assertSame(self::D1, MadeMaterial::storable(self::D1, [149000110357, 149000112534], 149000112534));
        self::assertSame(0, MadeMaterial::storable(self::D1, [149000110357], 149000112534));
        self::assertSame(0, MadeMaterial::storable(0, [149000112534], 149000112534));
    }

    /** Nomenklatur 01.01.2027: the revision's number stands once in the material's name. */
    public function testTheVariantCodeDropsAVersionTheNameCarries(): void
    {
        self::assertSame('B1 · WROOM', MadeMaterial::withoutKnownVersion('1-B1 · WROOM', 'ESP32 BT2PS2 (SMD) · Rev 1', '1'));
        self::assertSame('1-B1 · WROOM', MadeMaterial::withoutKnownVersion('1-B1 · WROOM', '#33072', '1'));
        self::assertSame('1-B1 · WROOM', MadeMaterial::withoutKnownVersion('1-B1 · WROOM', 'Board 1.2', '1'));
        self::assertSame('B2 · Dupont', MadeMaterial::withoutKnownVersion('B2 · Dupont', 'Pi1541 Zero', ''));
    }
}
