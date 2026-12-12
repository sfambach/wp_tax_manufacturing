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
    /** E47 (e2e 12.12.): a cut — the strip out, its pieces in, in one consumption — is no «Zurück ins Gebinde». */
    public const CUT      = 'cut';

    /**
     * e2e 08.12. (D-1701): a Vorgang a Storno took back is netted apart and comes out with `cancelled` — the head strikes it
     * through instead of showing it as if it still held.
     *
     * @param list<array{date: string, kind: string, lines: array<int, float>, cancelled?: bool}> $bookings kind: consumption | receipt (a consumption of mixed signs is a cut)
     * @return list<array{date: string, kind: string, lines: array<int, float>, cancelled: bool}> kind: one of the constants; quantities as booked (signed)
     */
    public static function summary(array $bookings): array
    {
        $net = [];

        foreach ($bookings as $booking) {
            $signs = array_map(static fn (float $q): int => $q <=> 0.0, array_map('floatval', $booking['lines']));
            // E47: a consumption that takes one material and brings another in is a cut (Ablängen, D-1328), named as one.
            $kind  = $booking['kind'] === 'consumption' && in_array(-1, $signs, true) && in_array(1, $signs, true) ? 'cut' : $booking['kind'];

            foreach ($booking['lines'] as $thing => $quantity) {
                $key                         = $booking['date'] . (($booking['cancelled'] ?? false) ? '|x' : '');
                $net[$key][$kind][$thing]    = ($net[$key][$kind][$thing] ?? 0.0) + $quantity;
            }
        }

        ksort($net);
        $out = [];

        foreach ($net as $key => $kinds) {
            [$date, $cancelled] = [explode('|', (string) $key)[0], str_ends_with((string) $key, '|x')];

            $cut = array_filter($kinds['cut'] ?? [], static fn (float $q): bool => abs($q) >= 1e-9);

            if ($cut !== []) {
                $out[] = ['date' => $date, 'kind' => self::CUT, 'lines' => $cut, 'cancelled' => $cancelled];
            }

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
                        $out[] = ['date' => $date, 'kind' => $word, 'lines' => $split[$word], 'cancelled' => $cancelled];
                    }
                }
            }
        }

        return $out;
    }
}
