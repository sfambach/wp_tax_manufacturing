<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Stage 1.4, Frage 6 (Stefan 23.12. card «Ja, je Position»): how a position of a parts list is fitted — by hand or by reflow
 * («nicht bestücken» stays the column «Best.», D-954). Stored at the position where it differs; else preset from the
 * material's place in the tree and its name: SMD goes to reflow, everything else by hand.
 */
final class FittingMethod
{
    public const HAND   = 'hand';
    public const REFLOW = 'reflow';

    /** «nicht bestücken»: the position is left off the board — the same as «Best.: nein» (D-954). */
    public const NONE   = 'none';

    /** Package names of surface-mounted parts, read as whole words. */
    private const SMD = '/\b(smd|smt|0201|0402|0603|0805|1206|1210|2512|sot-?\d*|soic|sop|ssop|tssop|msop|qfn|dfn|qfp|lqfp|tqfp|sod-?\d*|melf|bga|plcc|to-?252|to-?263|dpak|d2pak)\b/i';

    /** @param list<string> $words the material's name and the names of its node and every node above it */
    public static function preset(array $words): string
    {
        foreach ($words as $word) {
            if (preg_match(self::SMD, $word) === 1) {
                return self::REFLOW;
            }
        }

        return self::HAND;
    }

    /** The stored value wins; without one, the preset. */
    public static function of(string $stored, array $words): string
    {
        return in_array($stored, [self::HAND, self::REFLOW, self::NONE], true) ? $stored : self::preset($words);
    }

    /**
     * The order of fitting by method: reflow first (paste, place, oven), then by hand — each kept in the order it came in
     * (the Bestückregeln and the height, D-1762).
     *
     * @template T of array{method: string}
     * @param list<T> $rows
     * @return list<T>
     */
    public static function sort(array $rows): array
    {
        $reflow = array_values(array_filter($rows, static fn (array $r): bool => $r['method'] === self::REFLOW));
        $hand   = array_values(array_filter($rows, static fn (array $r): bool => $r['method'] !== self::REFLOW));

        return [...$reflow, ...$hand];
    }
}
