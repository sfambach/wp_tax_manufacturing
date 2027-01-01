<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\LatestRevisions;

/** Stefan 01.01.2027: «nur neueste Revision anzeigen», on by default. */
final class LatestRevisionsTest extends TestCase
{
    public function testNewestPerPlanByVersion(): void
    {
        $rows = [
            ['board' => 1, 'revision' => 10, 'version' => '1.9'],
            ['board' => 1, 'revision' => 11, 'version' => '1.10'],
            ['board' => 1, 'revision' => 12, 'version' => '1.2'],
            ['board' => 2, 'revision' => 20, 'version' => 'v2'],
        ];

        self::assertSame([11, 20], array_column(LatestRevisions::keep($rows), 'revision'));
    }

    public function testEqualOrEmptyVersionsGoByPlace(): void
    {
        $rows = [
            ['board' => 1, 'revision' => 10, 'version' => ''],
            ['board' => 1, 'revision' => 11, 'version' => ''],
        ];

        self::assertSame([11], array_column(LatestRevisions::keep($rows), 'revision'));
    }

    public function testNewestReleasedStaysWhileNewestIsNot(): void
    {
        $rows = [
            ['board' => 1, 'revision' => 10, 'version' => '1.0'],
            ['board' => 1, 'revision' => 11, 'version' => '2.0'],
            ['board' => 1, 'revision' => 12, 'version' => '3.0'],
        ];

        self::assertSame([11, 12], array_column(LatestRevisions::keep($rows, [10 => true, 11 => true]), 'revision'));
        self::assertSame([12], array_column(LatestRevisions::keep($rows, [12 => true]), 'revision'));
        self::assertSame([12], array_column(LatestRevisions::keep($rows, []), 'revision'));
    }
}
