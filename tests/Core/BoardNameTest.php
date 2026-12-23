<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\BoardName;

final class BoardNameTest extends TestCase
{
    private const REVISIONS = [
        ['board_label' => 'Silly Sound Bastard', 'revision_label' => 'V1.0'],
        ['board_label' => 'Silly Sound Bastard', 'revision_label' => 'V1.1'],
        ['board_label' => 'Voltage Blaster', 'revision_label' => 'Voltage Blaster Rev 2'],
    ];

    public function testTheNamedRevisionOnly(): void
    {
        self::assertSame([1], BoardName::matches('Leiterplatte silly-sound-bastard_v1.1', self::REVISIONS));
        self::assertSame([2], BoardName::matches('Leiterplatte voltage_blaster_rev2', self::REVISIONS));
    }

    public function testEveryRevisionWhenTheTitleNamesNone(): void
    {
        self::assertSame([0, 1], BoardName::matches('Leiterplatte Silly Sound Bastard', self::REVISIONS));
    }

    public function testNoBoardNoProposal(): void
    {
        self::assertSame([], BoardName::matches('Leiterplatte atari-cart-reader', self::REVISIONS));
    }

    public function testALongerNumberIsNotTheRevision(): void
    {
        self::assertSame([0, 1], BoardName::matches('Leiterplatte silly sound bastard v1.12', self::REVISIONS));
    }
}
