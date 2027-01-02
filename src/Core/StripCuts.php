<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Pieces cut from a bought strip (D-1335, D-1724): the parts list names the long strip (2×40) and the pins of each piece at
 * the position («Polzahl»). Stefan 02.01.2027 (CPLD-Zusatzplatine, J2 2×10 + J3 2×5 from one 2×40 showed «fehlt 2»): the
 * pieces of all positions cut from the same strip share the strips — one cut plan per strip material and board, not a
 * whole strip per position — and the screen names the pieces, not only the strip.
 *
 * A strip is cut along its length only (D-1596); a piece of more rows than its strip takes that many single strips side by
 * side (D-1724: 2×N from 2 × 1×N).
 */
final class StripCuts
{
    /**
     * Stefan 30.11.2026: strips bought to be broken apart are kept as 1×40 and 2×40 (full length). A position on such a strip
     * without «Polzahl» would use the whole strip — almost always a forgotten «Polzahl» (Stefan 02.01.2027 «warum das immer
     * wieder passiert»), so it is pointed out; never blocked.
     */
    public const BREAKAWAY_COLUMNS = 40;

    /**
     * First fit decreasing: how many strips of `$length` columns the pieces need, `$loss` columns lost at each cut.
     *
     * @param list<int> $pieces columns of each piece
     */
    public static function strips(array $pieces, int $length, int $loss = 0): int
    {
        if ($length < 1) {
            return 0;
        }

        rsort($pieces);
        $left = [];

        foreach ($pieces as $piece) {
            if ($piece < 1) {
                continue;
            }

            if ($piece > $length) {
                return 0;
            }

            $placed = false;

            foreach ($left as $i => $free) {
                // A cut between two pieces loses `$loss`; the first piece of a strip needs none.
                $need = $free === $length ? $piece : $piece + $loss;

                if ($need <= $free) {
                    $left[$i] = $free - $need;
                    $placed   = true;
                    break;
                }
            }

            if (! $placed) {
                $left[] = $length - $piece;
            }
        }

        return count($left);
    }

    /**
     * The strips each position takes per board, sharing the strips of one material among its positions: per material the
     * whole strips of one cut plan of all its pieces. Prüftor 02.01.2027: never a part of a strip (D-1724 — a rest is its own
     * length material, and parts of one strip reserved on two lots would open two strips). The largest position takes them
     * all; the others take none and name it as the position whose strip they are cut from.
     *
     * @param array<int, array{part: int, pins: int, rows: int, count: float}> $cuts position → the strip, pins and rows of
     *        one piece, pieces per board
     * @param array<int, int> $partPins strip → its pins
     * @param array<int, int> $partRows strip → its rows (none: one)
     * @param array<int, int> $loss     strip → pins lost per cut
     * @return array{strips: array<int, float>, leader: array<int, int>} position → whole strips per board, only for the
     *         positions that can be cut; position taking none → the position holding its strip
     */
    public static function shared(array $cuts, array $partPins, array $partRows, array $loss = []): array
    {
        $groups = [];

        foreach ($cuts as $position => $cut) {
            $rs = max(1, $partRows[$cut['part']] ?? 1);
            $rp = max(1, $cut['rows']);
            $C  = intdiv($partPins[$cut['part']] ?? 0, $rs);

            if ($cut['pins'] < 1 || $C < 1 || $rp % $rs !== 0 || $cut['pins'] % $rp !== 0 || ($partPins[$cut['part']] ?? 0) % $rs !== 0) {
                continue;
            }

            $c = intdiv($cut['pins'], $rp);

            if ($c > $C) {
                continue;
            }

            // A piece of more rows takes rp ÷ rs single strips of its columns.
            $groups[$cut['part']][$position] = array_fill(0, (int) ceil($cut['count'] - 1e-9) * intdiv($rp, $rs), $c);
        }

        $strips = [];
        $leader = [];

        foreach ($groups as $part => $positions) {
            $C    = intdiv($partPins[$part], max(1, $partRows[$part] ?? 1));
            $need = self::strips(array_merge(...array_values($positions)), $C, max(0, $loss[$part] ?? 0));
            $size = array_map('array_sum', $positions);
            // The largest takes the strips; of equal ones the first in the parts list.
            $head = (int) array_search(max($size), $size, true);

            foreach (array_keys($positions) as $position) {
                $strips[$position] = $position === $head ? (float) $need : 0.0;

                if ($position !== $head) {
                    $leader[$position] = $head;
                }
            }
        }

        return ['strips' => $strips, 'leader' => $leader];
    }

    /**
     * The counts of one build: a position whose strip is held by a position this build leaves out (not used, fitted later,
     * another variant) takes its own whole strips again, so nothing cut from a shared strip is left without one.
     *
     * @param list<array<string, mixed>> $positions the parts list of a revision
     * @param list<int> $skipped positions this build leaves out
     * @return list<array<string, mixed>>
     */
    public static function forBuild(array $positions, array $skipped): array
    {
        foreach ($positions as $i => $position) {
            $head = (int) ($position['cut_in'] ?? 0);

            if ($head > 0 && in_array($head, $skipped, true)) {
                $positions[$i]['count']  = (float) ($position['cut_alone'] ?? $position['count']);
                $positions[$i]['cut_in'] = 0;
            }
        }

        return $positions;
    }

    /** A piece as the parts list names it: «2×10», rows × columns. */
    public static function label(int $pins, int $rows): string
    {
        $rows = max(1, $rows);

        return $rows . '×' . intdiv($pins, $rows);
    }

    /** Whether a position on this strip without «Polzahl» is worth a hint: a breakaway strip used whole. */
    public static function wholeStripHint(int $stripPins, int $stripRows, int $piecePins): bool
    {
        return $piecePins < 1 && $stripPins > 0 && intdiv($stripPins, max(1, $stripRows)) >= self::BREAKAWAY_COLUMNS;
    }
}
