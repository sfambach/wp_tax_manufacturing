<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;

/** Stefan 02.01.2027: «Anlegen: Fertigungsauftrag» preselected «#94225» — a revision the dialog does not offer (not released). */
final class OfferedRevisionTest extends TestCase
{
    #[Test]
    public function the_newest_revision_is_preselected_only_when_offered(): void
    {
        $tree = [['depth' => 0, 'name' => 'ISA Blaster', 'records' => [90001 => 'ISA Blaster · Rev 0.1', 90002 => 'ISA Blaster · Rev 0.2']]];

        self::assertSame(90002, OrdersPage::offeredRevision($tree, 90002));
        self::assertSame(90002, OrdersPage::offeredRevision($tree, 94225), 'not offered: the newest offered one of the single plan');
        self::assertNull(OrdersPage::offeredRevision([], 94225), 'nothing offered: nothing preselected, no «#94225»');
        self::assertNull(OrdersPage::offeredRevision([...$tree, ['depth' => 0, 'name' => 'Other', 'records' => [1 => 'x']]], 94225), 'two plans: no guess');
    }
}
