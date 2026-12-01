<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * D-1618: the packaging a revision names («Verpackung») is used like any position of its parts list — reserved, put in
 * the box and consumed together with the parts. A line may say which art of order it is for («gilt für»: Bestücken, Kit;
 * empty = both); in an order of another art it drops out like a position of another variant (D-1598).
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1618
 */
final class Packing
{
    /**
     * The packaging lines that are not part of an order of this art.
     *
     * @param array<int, list<int>> $lineArts line → the arts it is for; empty = every art
     * @param int                   $orderArt the order's art value; 0 when the model has none (then nothing drops out)
     * @return list<int>
     */
    public static function leftOut(array $lineArts, int $orderArt): array
    {
        if ($orderArt <= 0) {
            return [];
        }

        $out = [];

        foreach ($lineArts as $line => $arts) {
            if ($arts !== [] && ! in_array($orderArt, $arts, true)) {
                $out[] = (int) $line;
            }
        }

        return $out;
    }
}
