<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\ProjectLinks;

/** Stefan 06.12.: the order jumps to the project's post and to GitHub. */
final class ProjectLinksTest extends TestCase
{
    private const HOME = 'https://www.fambach.net';

    public function testPostAndLinkInFieldOrder(): void
    {
        $links = ProjectLinks::of([[ProjectLinks::POST, 1], [ProjectLinks::LINK, 2]], [
            1 => ['url' => 'https://www.fambach.net/?p=12838', 'label' => 'Retro Projekt – PicoPOST'],
            2 => ['url' => 'https://github.com/sfambach/arduino-atari2600-cart-reader', 'label' => 'GitHub: sfambach/arduino-atari2600-cart-reader'],
        ], self::HOME);

        self::assertSame([
            ['kind' => 'post', 'label' => 'Retro Projekt – PicoPOST', 'url' => 'https://www.fambach.net/?p=12838', 'post' => 12838],
            ['kind' => 'link', 'label' => 'GitHub: sfambach/arduino-atari2600-cart-reader', 'url' => 'https://github.com/sfambach/arduino-atari2600-cart-reader', 'post' => 0],
        ], $links);
    }

    public function testSameAddressOnceAndEmptyLeftOut(): void
    {
        $links = ProjectLinks::of([[ProjectLinks::POST, 1], [ProjectLinks::POST, 2], [ProjectLinks::LINK, 3], [ProjectLinks::LINK, 4]], [
            1 => ['url' => 'https://www.fambach.net/?p=1', 'label' => 'A'],
            2 => ['url' => 'https://www.fambach.net/?p=1', 'label' => 'A'],
            3 => ['url' => ' ', 'label' => 'leer'],
        ], self::HOME);

        self::assertCount(1, $links);
    }

    public function testCaptionFallsBackToAddress(): void
    {
        self::assertSame('https://x.org/a', ProjectLinks::of([[ProjectLinks::LINK, 1]], [1 => ['url' => 'https://x.org/a', 'label' => '']], self::HOME)[0]['label']);
    }

    public function testPostIdOnlyOnThisSite(): void
    {
        self::assertSame(14934, ProjectLinks::postId('https://fambach.net/?p=14934', self::HOME));
        self::assertSame(77, ProjectLinks::postId('https://www.fambach.net/?page_id=77', self::HOME));
        self::assertSame(0, ProjectLinks::postId('https://example.org/?p=5', self::HOME));
        self::assertSame(0, ProjectLinks::postId('https://www.fambach.net/retro-projekt-picopost/', self::HOME));
    }
}
