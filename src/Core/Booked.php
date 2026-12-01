<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * What the stock booked for an order, as the order's head shows it: per day and kind the net quantity of each material.
 *
 * ⚠️ *Live-Check 72 (ISA-Riser, 17.11.): a completion whose receipt failed gave its consumption back in a Vorgang of the same
 * kind — «−9», «+9», «−9» … read as five consumptions. Netted per day, a balanced pair vanishes; what is left over is named
 * by its direction: consumption or back into the box, receipt or taken back.*
 *
 * @see docs/NewConcept/90-decision-log.md D-1608
 */
final class Booked
{
    public const CONSUMED = 'consumed';
    public const RETURNED = 'returned';
    public const RECEIVED = 'received';
    public const REMOVED  = 'removed';

    /**
     * @param list<array{date: string, kind: string, lines: array<int, float>}> $bookings kind: consumption | receipt
     * @return list<array{date: string, kind: string, lines: array<int, float>}> kind: one of the constants; quantities as booked (signed)
     */
    public static function summary(array $bookings): array
    {
        $net = [];

        foreach ($bookings as $booking) {
            foreach ($booking['lines'] as $thing => $quantity) {
                $net[$booking['date']][$booking['kind']][$thing] = ($net[$booking['date']][$booking['kind']][$thing] ?? 0.0) + $quantity;
            }
        }

        ksort($net);
        $out = [];

        foreach ($net as $date => $kinds) {
            foreach (['consumption', 'receipt'] as $kind) {
                $split = [];

                foreach ($kinds[$kind] ?? [] as $thing => $quantity) {
                    if (abs($quantity) < 1e-9) {
                        continue;
                    }

                    $word                 = match ($kind) {
                        'consumption' => $quantity < 0 ? self::CONSUMED : self::RETURNED,
                        default       => $quantity > 0 ? self::RECEIVED : self::REMOVED,
                    };
                    $split[$word][$thing] = $quantity;
                }

                foreach ([self::CONSUMED, self::RETURNED, self::RECEIVED, self::REMOVED] as $word) {
                    if (isset($split[$word])) {
                        $out[] = ['date' => (string) $date, 'kind' => $word, 'lines' => $split[$word]];
                    }
                }
            }
        }

        return $out;
    }
}
