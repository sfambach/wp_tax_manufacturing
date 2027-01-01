<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\RevisionName;

final class RevisionNameTest extends TestCase
{
    /** Stefan 01.01.2027: the name once, with the number — the picture showed «Arcade-Joystick Hauptplatine · Arcade-Joystick Hauptplatine». */
    public function testAWordThatRepeatsThePlanStandsOnceWithTheVersion(): void
    {
        self::assertSame('Arcade-Joystick Hauptplatine 0.4', RevisionName::of('Arcade-Joystick Hauptplatine', 'Arcade-Joystick Hauptplatine', '0.4'));
        self::assertSame('Arcade-Joystick Retro-Zusatzplatine CPLD 0.3', RevisionName::of('Arcade-Joystick Retro-Zusatzplatine', 'Arcade-Joystick Retro-Zusatzplatine CPLD', '0.3'));
    }

    public function testAVersionTheWordAlreadyCarriesIsNotAddedAgain(): void
    {
        self::assertSame('Cart - Nano-Platine 1.2', RevisionName::of('Cart - Nano-Platine', 'Cart - Nano-Platine 1.2', '1.2'));
        self::assertSame('Pi1541io Rev 5', RevisionName::of('Pi1541io', 'Pi1541io Rev 5', 'Rev 5'));
        self::assertSame('USB-2-232 Slim · 1.0', RevisionName::of('USB-2-232 Slim', 'USB-2-232 Slim · 1.0', '1.0'));
        self::assertSame('SIMM 1', RevisionName::of('SIMM', '1', '1'));
    }

    public function testANumberInsideThePlanOrAnotherNumberIsNotTheVersion(): void
    {
        self::assertSame('XT-AT-PC-RGB-LED v2 1.2', RevisionName::of('XT-AT-PC-RGB-LED v2', 'XT-AT-PC-RGB-LED v2', '1.2'));
        self::assertSame('Board 1.2 1', RevisionName::of('Board', 'Board 1.2', '1'));
        self::assertSame('Board 10', RevisionName::of('Board', 'Board', '10'));
    }

    public function testAWordOfItsOwnKeepsThePlanInFrontAndNoVersionIsMadeUp(): void
    {
        self::assertSame('ISA RAM · Extension 2.0', RevisionName::of('ISA RAM', 'Extension', '2.0'));
        self::assertSame('A500 HDD', RevisionName::of('A500 HDD', '', ''));
        self::assertSame('Fujitsu · A11', RevisionName::of('Fujitsu', 'A11', ''));
    }
}
