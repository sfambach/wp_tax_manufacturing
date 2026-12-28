<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\Structure;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\Plugin;

/** The menu under Fertigung and the arrows of the process bar are one list (architecture 2026-11-14). */
final class MenuViewsTest extends TestCase
{
    public function testEveryStepOfTheProcessHasItsMenuPoint(): void
    {
        $views = array_keys(OrdersPage::VIEWS);

        self::assertSame('boxes', $views[0]);

        foreach (Structure::PROCESS as $step) {
            self::assertContains($step === 'order_cancelled' ? 'cancelled' : $step, $views);
        }
    }

    public function testSlugsAreUniqueAndTheFirstKeepsTheOldAddress(): void
    {
        self::assertSame(Plugin::ORDERS_PAGE, OrdersPage::VIEWS['boxes']);
        self::assertCount(count(OrdersPage::VIEWS), array_unique(OrdersPage::VIEWS));

        foreach (OrdersPage::VIEWS as $view => $slug) {
            self::assertStringStartsWith(Plugin::ORDERS_PAGE, $slug);
            self::assertContains($view, OrdersPage::TABS);
        }
    }

    public function testEveryArrowLinksToItsMenuPoint(): void
    {
        if (! function_exists('add_query_arg')) {
            eval('function add_query_arg(array $args, string $url): string { return $url . "?" . http_build_query($args); }');
            eval('function admin_url(string $path): string { return $path; }');
        }

        $page = new \ReflectionClass(OrdersPage::class);
        $url  = $page->getMethod('url');

        foreach (OrdersPage::VIEWS as $view => $slug) {
            parse_str((string) parse_url($url->invoke($page->newInstanceWithoutConstructor(), ['tab' => $view]), PHP_URL_QUERY), $query);
            self::assertSame($slug, $query['module']);
        }
    }

    /** Stefan 28.12.2026: «Entwicklung › Projekte, Revisionen», «Fertigung › Planung … Endkontrolle (Test, Nacharbeit), Abgeschlossen (…)». */
    public function testTheMenuGroupsFollowStefansOrder(): void
    {
        if (! function_exists('__')) {
            eval('function __(string $text, string $domain = ""): string { return $text; }');
        }

        $paths = OrdersPage::menuPaths();

        self::assertSame(array_keys(OrdersPage::VIEWS), array_values(array_intersect(array_keys(OrdersPage::VIEWS), array_keys($paths))));
        self::assertSame(['Development'], $paths['boxes']);
        self::assertSame(['Development'], $paths['revisions']);

        foreach (['order_planned', 'order_staging', 'order_building', 'all'] as $view) {
            self::assertSame(['Manufacturing'], $paths[$view]);
        }

        foreach (OrdersPage::GROUPS as $head => $members) {
            self::assertContains($head, OrdersPage::HEADS);

            foreach ($members as $member) {
                self::assertSame($paths[$head], $paths[$member], $member . ' stands in the group of ' . $head);
            }
        }

        self::assertSame(['Manufacturing', 'Final check'], $paths['final_check']);
        self::assertSame(['Manufacturing', 'Completed'], $paths['ended']);
        // A head names its group: its label is the last part of its path.
        $labels = OrdersPage::viewLabels();

        foreach (OrdersPage::HEADS as $head) {
            self::assertSame(end($paths[$head]), $labels[$head]);
        }
    }
}
