<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Stefan 01.01.2027 («Schalter nur neueste Revision anzeigen … soll aktiv sein»): of each build plan only its newest revision,
 * and besides it the newest released one while the newest is not released yet — so the revision that may be built stays in sight.
 *
 * Newest = the highest version (natural order, «1.10» after «1.9»); equal or empty versions go by their place in the plan,
 * the later one being newer.
 */
final class LatestRevisions
{
    /**
     * @template T of array{board: int, revision: int, version?: string}
     * @param list<T>               $rows     the revisions of one or more plans, in the order of their plans
     * @param array<int, bool>|null $released revision → released; null without the module «Entwicklung» (then no release counts)
     * @return list<T> the rows kept, in their given order
     */
    public static function keep(array $rows, ?array $released = null): array
    {
        $byBoard = [];

        foreach ($rows as $i => $row) {
            $byBoard[(int) $row['board']][] = $i;
        }

        $kept = [];

        foreach ($byBoard as $indexes) {
            $newest        = self::newest($rows, $indexes);
            $kept[$newest] = true;

            if ($released !== null && ! ($released[(int) $rows[$newest]['revision']] ?? false)) {
                $free = array_values(array_filter($indexes, static fn (int $i): bool => $released[(int) $rows[$i]['revision']] ?? false));
                $free === [] || $kept[self::newest($rows, $free)] = true;
            }
        }

        return array_values(array_filter($rows, static fn (int $i): bool => isset($kept[$i]), ARRAY_FILTER_USE_KEY));
    }

    /**
     * @param list<array{board: int, revision: int, version?: string}> $rows
     * @param non-empty-list<int> $indexes
     */
    private static function newest(array $rows, array $indexes): int
    {
        $best = $indexes[0];

        foreach ($indexes as $i) {
            if (strnatcasecmp(self::version($rows[$i]), self::version($rows[$best])) >= 0) {
                $best = $i;
            }
        }

        return $best;
    }

    /** @param array{version?: string} $row */
    private static function version(array $row): string
    {
        return ltrim(trim((string) ($row['version'] ?? '')), 'vV');
    }
}
