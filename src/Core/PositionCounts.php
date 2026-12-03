<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * How many of its part a parts-list position needs — the one reader of «Anzahl» at the position, a plain number before the model
 * act and a unit value after it (D-1667).
 *
 * ```mermaid
 * flowchart LR
 *   V["position: «Anzahl»"] -->|plain| N["the number"]
 *   V -->|unit value| P["part id"] --> M["number · prefix (modeller)"] --> N
 *   E["empty"] --> O["1"]
 * ```
 *
 * ⚠️ *A part that holds no single number counts nothing — never its id as a count. A prefix (milli-, kilo-) is folded into the
 * unit by its factor; the unit itself is not converted (INFERRED: every value stood in «Stück» when the act ran, Stefan 03.12.).*
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1667
 */
final class PositionCounts
{
    /**
     * @param array<int, ?string>                                       $values   position → what «Anzahl» holds; null when empty
     * @param bool                                                      $amount   whether «Anzahl» holds unit values
     * @param array<int, array{number: string, prefix: int, unit: int}> $parts    part id → what it holds, as the modeller reads it
     * @param array<int, float>                                         $factors  prefix → factor to its unit
     * @return array<int, float> position → how many
     */
    public static function of(array $values, bool $amount, array $parts = [], array $factors = []): array
    {
        $out = [];

        foreach ($values as $position => $value) {
            if ($value === null || $value === '') {
                $out[$position] = 1.0;
                continue;
            }

            if (! $amount) {
                $out[$position] = (float) $value;
                continue;
            }

            $part = $parts[(int) $value] ?? null;

            $out[$position] = $part === null ? 0.0 : (float) $part['number'] * ($part['prefix'] > 0 ? ($factors[$part['prefix']] ?? 1.0) : 1.0);
        }

        return $out;
    }

    /**
     * The part ids among these values — what the modeller is asked about in one read.
     *
     * @param array<int, ?string> $values
     * @return list<int>
     */
    public static function partsIn(array $values): array
    {
        return array_values(array_unique(array_filter(array_map(static fn (?string $value): int => (int) $value, $values))));
    }

    /**
     * The prefixes these parts name.
     *
     * @param array<int, array{number: string, prefix: int, unit: int}> $parts
     * @return list<int>
     */
    public static function prefixesIn(array $parts): array
    {
        return array_values(array_unique(array_filter(array_column($parts, 'prefix'))));
    }
}
