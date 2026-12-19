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
 *   K --> S["stable sort: ranked first, by rank; in a rank by height where filled; else as before"]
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
     * Stable: the bare board first (e2e 13.12.: «the board stays first» — it is fitted onto, not fitted), then ranked items by
     * rank, then the others. Within one rank (and among the unranked) a material with a height comes first, lowest first
     * (Stefan 13.12. «nach Bauteilhöhe»); without a height an item keeps its place in the parts list's order.
     *
     * @template T
     * @param list<T>            $items
     * @param \Closure(T): int   $thingOf
     * @param array<int, int>    $ranks   {@see self::ranks()}
     * @param array<int, float>  $heights material → height in the base unit, where filled
     * @param list<int>          $boards  the bare boards' materials — always in front
     * @return list<T>
     */
    public static function sort(array $items, \Closure $thingOf, array $ranks, array $heights = [], array $boards = []): array
    {
        $keyed = [];

        foreach (array_values($items) as $i => $item) {
            $thing   = $thingOf($item);
            $keyed[] = [in_array($thing, $boards, true) ? 0 : 1, isset($ranks[$thing]) ? 0 : 1, $ranks[$thing] ?? 0, isset($heights[$thing]) ? 0 : 1, $heights[$thing] ?? 0.0, $i, $item];
        }

        usort($keyed, static fn (array $a, array $b): int => array_slice($a, 0, 6) <=> array_slice($b, 0, 6));

        return array_column($keyed, 6);
    }
}
