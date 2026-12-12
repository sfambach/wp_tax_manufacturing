<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\Booked;

/** Live-Check 72: the head «Gebucht» nets a day's bookings, so a consumption given back is not shown as a consumption. */
final class BookedTest extends TestCase
{
    public function testABalancedPairVanishesAndTheRestIsOneConsumption(): void
    {
        $day = static fn (array $lines): array => ['date' => '2026-11-17', 'kind' => 'consumption', 'lines' => $lines];

        self::assertSame([
            ['date' => '2026-11-17', 'kind' => Booked::CONSUMED, 'lines' => [1 => -9.0, 2 => -9.0], 'cancelled' => false],
            ['date' => '2026-11-17', 'kind' => Booked::RECEIVED, 'lines' => [5 => 9.0], 'cancelled' => false],
        ], Booked::summary([
            $day([1 => -9.0, 2 => -9.0]), $day([1 => 9.0, 2 => 9.0]), $day([1 => -9.0, 2 => -9.0]),
            ['date' => '2026-11-17', 'kind' => 'receipt', 'lines' => [5 => 9.0]],
        ]));
    }

    public function testATakenBackCompletionIsNamedByItsDirection(): void
    {
        self::assertSame([
            ['date' => '2026-12-01', 'kind' => Booked::RETURNED, 'lines' => [1 => 9.0], 'cancelled' => false],
            ['date' => '2026-12-01', 'kind' => Booked::REMOVED, 'lines' => [5 => -9.0], 'cancelled' => false],
        ], Booked::summary([
            ['date' => '2026-12-01', 'kind' => 'receipt', 'lines' => [5 => -9.0]],
            ['date' => '2026-12-01', 'kind' => 'consumption', 'lines' => [1 => 9.0]],
        ]));
    }

    /** E47 (e2e 12.12.): a cut — 1×40 out, three 1×12 in — is «Abgelängt», not a consumption and a «Zurück ins Gebinde». */
    public function testACutIsNamedAsOne(): void
    {
        self::assertSame([
            ['date' => '2026-12-12', 'kind' => Booked::CUT, 'lines' => [40 => -1.0, 12 => 3.0], 'cancelled' => false],
            ['date' => '2026-12-12', 'kind' => Booked::CONSUMED, 'lines' => [1 => -2.0], 'cancelled' => false],
        ], Booked::summary([
            ['date' => '2026-12-12', 'kind' => 'consumption', 'lines' => [40 => -1.0, 12 => 3.0]],
            ['date' => '2026-12-12', 'kind' => 'consumption', 'lines' => [1 => -2.0]],
        ]));
    }

    /** e2e 08.12. (D-1701): «Zurück in Bau» cancels the consumption by a Storno — it stays listed, marked, never netted with the rest. */
    public function testACancelledConsumptionIsMarkedAndKeptApart(): void
    {
        self::assertSame([
            ['date' => '2026-12-08', 'kind' => Booked::CONSUMED, 'lines' => [1 => -2.0], 'cancelled' => false],
            ['date' => '2026-12-08', 'kind' => Booked::CONSUMED, 'lines' => [1 => -9.0], 'cancelled' => true],
        ], Booked::summary([
            ['date' => '2026-12-08', 'kind' => 'consumption', 'lines' => [1 => -9.0], 'cancelled' => true],
            ['date' => '2026-12-08', 'kind' => 'consumption', 'lines' => [1 => -2.0], 'cancelled' => false],
        ]));
    }
}
