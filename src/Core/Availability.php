<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * N19a (2.0, provisional — the coordinator's choice after the recommendation, 23.12.): while an order is planned, its whole
 * parts list at a glance — per material what the order still needs, what lies free in the stock, what purchasing has ordered
 * and what is short then. Information only: nothing is reserved and nothing counts as missing (Stefan 21.11. 10:34: what is
 * missing matters from «Bereitstellung» on).
 */
final class Availability
{
    /**
     * @param array<int, list<array{thing: int, missing: float, unused?: bool}>> $demand assembly → rows from {@see Demand::of()}
     * @param array<int, float> $free thing → pieces free in the stock
     * @param array<int, float> $ordered thing → pieces ordered for the order and not yet received
     * @return list<array{thing: int, needed: float, free: float, ordered: float, short: float}> sorted short first
     */
    public static function rows(array $demand, array $free, array $ordered): array
    {
        $needed = [];

        foreach ($demand as $rows) {
            foreach ($rows as $row) {
                if (($row['unused'] ?? false) === true || (int) $row['thing'] <= 0) {
                    continue;
                }

                $needed[(int) $row['thing']] = ($needed[(int) $row['thing']] ?? 0.0) + max(0.0, (float) $row['missing']);
            }
        }

        $out = [];

        foreach ($needed as $thing => $pieces) {
            $have  = $free[$thing] ?? 0.0;
            $comes = $ordered[$thing] ?? 0.0;
            $out[] = ['thing' => $thing, 'needed' => $pieces, 'free' => $have, 'ordered' => $comes, 'short' => max(0.0, $pieces - $have - $comes)];
        }

        usort($out, static fn (array $a, array $b): int => [$b['short'] > 0.0, $a['thing']] <=> [$a['short'] > 0.0, $b['thing']]);

        return $out;
    }
}
