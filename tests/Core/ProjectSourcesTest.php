<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\ProjectSources;

/** Stefan 2026-12-30: the project's original page and repository at a revision's sources, the repository at the version's tag. */
final class ProjectSourcesTest extends TestCase
{
    public function testAGitHubAddressNamesOwnerAndRepository(): void
    {
        self::assertSame(['sfambach', 'mceblaster'], ProjectSources::gitHub('https://github.com/sfambach/mceblaster'));
        self::assertSame(['sfambach', 'mceblaster'], ProjectSources::gitHub('https://github.com/sfambach/mceblaster.git'));
        self::assertSame(['sfambach', 'mceblaster'], ProjectSources::gitHub('https://github.com/sfambach/mceblaster/'));
        self::assertNull(ProjectSources::gitHub('https://github.com/sfambach/mceblaster/tree/v0.1'), 'schon ein Stand: bleibt wie er ist');
        self::assertNull(ProjectSources::gitHub('https://sfambach.github.io/mceblaster/'));
    }

    public function testTheTagOfAVersion(): void
    {
        self::assertSame('v0.1', ProjectSources::tagOf('0.1', ['v0.10', 'v0.1']));
        self::assertSame('Rev-2.0', ProjectSources::tagOf('2.0', ['Rev-2.0']));
        self::assertSame('1.2', ProjectSources::tagOf('v1.2', ['1.2']));
        self::assertSame('', ProjectSources::tagOf('0.1', ['v0.10', 'v0.1.1']), 'kein ähnlicher Tag');
        self::assertSame('', ProjectSources::tagOf('', ['v0.1']));
    }

    public function testRowsPointTheRepositoryAtTheTagAndLeaveTheOriginalAsItIs(): void
    {
        $sources = [
            ['label' => 'Scrapcomputing MCE Blaster', 'address' => 'https://example.org/mce', 'category' => 7, 'repository' => false],
            ['label' => '', 'address' => 'https://github.com/sfambach/mceblaster', 'category' => 8, 'repository' => true],
            ['label' => 'leer', 'address' => '', 'category' => 7, 'repository' => false],
        ];
        $asked = [];
        $tags  = static function (string $owner, string $name) use (&$asked): array {
            $asked[] = $owner . '/' . $name;

            return ['v0.1'];
        };

        self::assertSame([
            ['label' => 'Scrapcomputing MCE Blaster', 'address' => 'https://example.org/mce', 'category' => 7],
            ['label' => 'sfambach/mceblaster @ v0.1', 'address' => 'https://github.com/sfambach/mceblaster/tree/v0.1', 'category' => 8],
        ], ProjectSources::rows($sources, '0.1', $tags));
        self::assertSame(['sfambach/mceblaster'], $asked, 'Tags nur fürs Repository');
        self::assertSame('https://github.com/sfambach/mceblaster', ProjectSources::rows([$sources[1]], '0.2', $tags)[0]['address'], 'ohne Tag das Repository');
    }
}
