<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

use Taxmod\Core\Rules\RuleBook;

/**
 * D-1761/D-1762, Stefan 13.12.2026 «die großen SMD-Teile zuerst … nach Bauteilhöhe», 08:33 «wir wenden einfach nur die Regel, die
 * es schon für andere Sachen gibt, hier auch an»: the order in which parts are fitted, from the one rule book (D-1541) — the
 * «Bestückregeln». A material's rank is the position of the first rule that holds for it; a material no rule holds for comes
 * after all ranked ones; without any rule the parts list's order stays as it is. Staging, the fitting list and the printed pick
 * list sort with this one function.
 *
 * ```mermaid
 * flowchart LR
 *   R["Bestückregeln + filters"] --> B["RuleBook::first per material"]
 *   P["material → nodes above it (read once)"] --> B
 *   B --> K["rank = position of the rule"]
 *   K --> S["stable sort: ranked first, by rank; the rest after, as before"]
 * ```
 */
final class AssemblyOrder
{
    /** The one condition of a rule: the node it holds for, with everything below. */
    public const NODE = 1;

    /**
     * @param list<array{id: int, position: int, conditions: array<int, int>, filters?: list<array{field: int, value: string, operator?: string}>}> $rules
     * @param array<int, list<int>>                    $paths  material → its node and every node above it
     * @param array<int, array<int, list<string>>>     $values material → field → its values, for the filters
     * @param array<string, list<string>>              $above  value → the nodes above it, for «liegt unter»
     * @return array<int, int> material → rank; a material no rule holds for is left out
     */
    public static function ranks(array $rules, array $paths, array $values = [], array $above = []): array
    {
        if ($rules === []) {
            return [];
        }

        $book     = new RuleBook($rules);
        $position = array_column($rules, 'position', 'id');
        $out      = [];

        foreach ($paths as $thing => $path) {
            $found = $book->first([self::NODE => $path], $values[$thing] ?? [], null, $above);

            if ($found !== null) {
                $out[(int) $thing] = (int) ($position[$found] ?? 0);
            }
        }

        return $out;
    }

    /**
     * Stable: ranked items first by rank, then the others; equal ranks keep their order. An item whose material is null (the
     * board itself) stays in front.
     *
     * @template T
     * @param list<T>                $items
     * @param \Closure(T): ?int      $thingOf
     * @param array<int, int>        $ranks {@see self::ranks()}
     * @return list<T>
     */
    public static function sort(array $items, \Closure $thingOf, array $ranks): array
    {
        if ($ranks === []) {
            return array_values($items);
        }

        $keyed = [];

        foreach (array_values($items) as $i => $item) {
            $thing   = $thingOf($item);
            $keyed[] = [$thing === null ? -1 : (isset($ranks[$thing]) ? 0 : 1), $thing === null ? 0 : ($ranks[$thing] ?? 0), $i, $item];
        }

        usort($keyed, static fn (array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);

        return array_column($keyed, 3);
    }
}
