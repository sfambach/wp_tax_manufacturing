<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\BoardPictures;

/** Platinen-Regel (Stefan 2026-12-22): revision and bare board offer each other in the picture mask. */
final class BoardPicturesTest extends TestCase
{
    private const BOARDS = [501 => 901, 502 => 902];

    public function testARevisionOffersItsBareBoard(): void
    {
        self::assertSame(['record' => 901, 'isBoard' => true], BoardPictures::partner(self::BOARDS, 501));
    }

    public function testABareBoardOffersItsRevision(): void
    {
        self::assertSame(['record' => 502, 'isBoard' => false], BoardPictures::partner(self::BOARDS, 902));
    }

    public function testAnyOtherRecordOffersNothing(): void
    {
        self::assertNull(BoardPictures::partner(self::BOARDS, 777));
        self::assertNull(BoardPictures::partner(self::BOARDS, 0));
        self::assertNull(BoardPictures::partner([], 501));
    }
}
