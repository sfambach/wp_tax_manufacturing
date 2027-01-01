<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\RevisionPlans;

/** Stefan 24.12.: schematic and assembly plan of a revision as links in production. */
final class RevisionPlansTest extends TestCase
{
    private const CATEGORIES = ['11' => RevisionPlans::SCHEMATIC, '12' => RevisionPlans::ASSEMBLY];

    private static function resolve(string $v): string
    {
        return preg_match('/^(?:media:)?(\d+)$/', $v, $m) === 1 ? 'https://www.fambach.net/wp-content/uploads/' . $m[1] . '.pdf' : $v;
    }

    public function testSchematicFirstOtherCategoriesLeftOut(): void
    {
        $plans = RevisionPlans::of([
            ['category' => '12', 'website' => 'https://sfambach.github.io/x/bestueckung.html', 'file' => ''],
            ['category' => '99', 'website' => 'https://example.org/datenblatt.pdf', 'file' => ''],
            ['category' => '11', 'website' => '', 'file' => 'media:42'],
        ], self::CATEGORIES, self::resolve(...));

        self::assertSame([
            ['kind' => 'schematic', 'url' => 'https://www.fambach.net/wp-content/uploads/42.pdf'],
            ['kind' => 'assembly', 'url' => 'https://sfambach.github.io/x/bestueckung.html'],
        ], $plans);
    }

    public function testGerberComesLast(): void
    {
        $plans = RevisionPlans::of([
            ['category' => '13', 'website' => 'https://sfambach.github.io/x/gerber.zip', 'file' => ''],
            ['category' => '11', 'website' => 'https://sfambach.github.io/x/schaltplan.pdf', 'file' => ''],
        ], self::CATEGORIES + ['13' => RevisionPlans::GERBER], self::resolve(...));

        self::assertSame([
            ['kind' => 'schematic', 'url' => 'https://sfambach.github.io/x/schaltplan.pdf'],
            ['kind' => 'gerber', 'url' => 'https://sfambach.github.io/x/gerber.zip'],
        ], $plans, 'Stefan 01.01.2027: the Gerber zip of the revision');
    }

    public function testFileWinsEmptyAndDoubleLeftOut(): void
    {
        $plans = RevisionPlans::of([
            ['category' => '11', 'website' => 'https://a.org/s.pdf', 'file' => '7'],
            ['category' => '11', 'website' => 'https://www.fambach.net/wp-content/uploads/7.pdf', 'file' => ''],
            ['category' => '12', 'website' => ' ', 'file' => ''],
        ], self::CATEGORIES, self::resolve(...));

        self::assertSame([['kind' => 'schematic', 'url' => 'https://www.fambach.net/wp-content/uploads/7.pdf']], $plans);
    }
}
