<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Stefan 26.12.2026 (card «Ja, Stückliste = Reihenfolge»): the parts list of a revision is kept in the order its parts are
 * fitted, and that is the only order — staging, the fitting list, step by step and the print show the positions as listed;
 * no view sorts by rules of its own. This is the one-off proposal a revision's parts list can be put into, which Stefan
 * checks and corrects before it is stored. It sorts by the «Bestückungsklasse» alone (Stefan 26.12. «nach dieser Nummer
 * sortieren» — not by height, «die werden wir nicht von jedem Teil bekommen»): reflow first, its highest class first, so the
 * large SMD ICs lead («am schwierigsten zu löten … wenn da was schief geht, ist die ganze Platine hin»); then by hand, the
 * lowest class first (wire and resistors, then ceramic capacitors … electrolytics, connectors, modules). A part without a
 * class follows the classed ones of its method; within one class the parts list's order stays.
 */
final class FittingSequence
{
    /**
     * @param list<array{id: int, method: string, class?: int|null}> $positions in the parts list's order
     * @return list<int> the positions' ids in the proposed order
     */
    public static function proposal(array $positions): array
    {
        $keyed = [];

        foreach (array_values($positions) as $i => $position) {
            $reflow  = $position['method'] === FittingMethod::REFLOW;
            $class   = $position['class'] ?? null;
            $keyed[] = [$reflow ? 0 : 1, $class === null ? 1 : 0, $class === null ? 0 : ($reflow ? -$class : $class), $i, (int) $position['id']];
        }

        usort($keyed, static fn (array $a, array $b): int => array_slice($a, 0, 4) <=> array_slice($b, 0, 4));

        return array_column($keyed, 4);
    }

    /**
     * The order from the numbers typed on the page: by number; an empty or equal number keeps the list's order; a position the
     * form did not carry stays at the end in its place, so a stale form never drops a position.
     *
     * @param list<int>               $current the positions in the stored order
     * @param array<int, float|null>  $numbers position → typed number
     * @return list<int>
     */
    public static function fromNumbers(array $current, array $numbers): array
    {
        $keyed = [];

        foreach (array_values($current) as $i => $position) {
            $number  = $numbers[$position] ?? null;
            $keyed[] = [$number === null ? 1 : 0, $number ?? 0.0, $i, $position];
        }

        usort($keyed, static fn (array $a, array $b): int => array_slice($a, 0, 3) <=> array_slice($b, 0, 3));

        return array_column($keyed, 3);
    }
}
