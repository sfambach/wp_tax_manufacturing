<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\VariantName;

/** Stefan 01.01.2027 (card «Ja, so»): «<Revision>-B<n>[.k] · <Kurzname>». */
final class VariantNameTest extends TestCase
{
    public function testTheCodeJoinsRevisionAndNumber(): void
    {
        self::assertSame('1-B1', VariantName::code('1', 1));
        self::assertSame('1.0-B2', VariantName::code('1.0', 2));
        self::assertSame('5-B1', VariantName::code('Rev 5', 1));
        self::assertSame('0.1-B2', VariantName::code('v0.1', 2));
    }

    public function testACorrectionOfTheSameVariantGetsAPoint(): void
    {
        self::assertSame('1.0-B2.1', VariantName::code('1.0', 2, 1));
        self::assertSame('1.0-B2', VariantName::code('1.0', 2, 0));
    }

    public function testNoVersionIsMadeUp(): void
    {
        self::assertSame('B3', VariantName::code('', 3));
        self::assertSame('B3 · Dupont', VariantName::of('', 3, 0, 'Dupont'));
    }

    public function testTheShortNameFollowsTheCode(): void
    {
        self::assertSame('1-B1 · WROOM', VariantName::of('1', 1, 0, 'WROOM'));
        self::assertSame('1.0-B2.1 · MAX3232', VariantName::of('1.0', 2, 1, 'MAX3232'));
        self::assertSame('1-B2', VariantName::of('1', 2, 0, ''));
    }

    public function testACodeAlreadyInTheNameIsFormedAnew(): void
    {
        self::assertSame('1.0-B2 · MAX3232', VariantName::of('1.0', 2, 0, 'B2 · MAX3232'));
        self::assertSame('1.0-B2.1 · MAX3232', VariantName::of('1.0', 2, 1, '1.0-B2 MAX3232'));
        self::assertSame('1-B1 · Bauform B', VariantName::of('1', 1, 0, 'Bauform B'));
    }
}
