<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\NameFind;

/** Stefan 02.01.2027: «isa blaster» in the head finds the project and its revisions, not only materials. */
final class NameFindTest extends TestCase
{
    private const PROJECTS = [10 => 'ISA Blaster', 20 => 'PicoPOST'];

    private const PLANS = [10 => [['revision' => 11, 'name' => 'ISA Blasters 0.1'], ['revision' => 12, 'name' => 'ISA Blasters 0.2']], 20 => [['revision' => 21, 'name' => 'PicoPOST 1.1']]];

    public function testFindsProjectAndRevisionsIgnoringCase(): void
    {
        $found = NameFind::of(self::PROJECTS, self::PLANS, 'isa blaster', 10);

        self::assertSame([10 => 'ISA Blaster'], $found['projects']);
        self::assertSame([11, 12], array_column($found['revisions'], 'revision'));
        self::assertSame('ISA Blaster', $found['revisions'][0]['project']);
    }

    public function testRevisionFoundByItsNumberAlone(): void
    {
        self::assertSame([21], array_column(NameFind::of(self::PROJECTS, self::PLANS, 'post 1.1', 10)['revisions'], 'revision'));
    }

    public function testKeepsTheLimitAndSkipsEmptyText(): void
    {
        self::assertCount(1, NameFind::of(self::PROJECTS, self::PLANS, 'blasters', 1)['revisions']);
        self::assertSame(['projects' => [], 'revisions' => []], NameFind::of(self::PROJECTS, self::PLANS, '  ', 10));
    }
}
