<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * D-1598: which positions of a parts list an assembly builds when its revision names assembly variants — the chosen
 * variant (or the revision's first, its default) and every position that belongs to none.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1598
 */
final class Variants
{
    /**
     * The variant an assembly builds: the chosen one while the revision names it, else the revision's first; 0 when the
     * revision names none. A variant of another revision is never taken (the field choice is not limited, D-1598).
     *
     * @param list<int> $variants the revision's variants, in their order
     */
    public static function effective(array $variants, int $chosen): int
    {
        if ($chosen > 0 && in_array($chosen, $variants, true)) {
            return $chosen;
        }

        return $variants[0] ?? 0;
    }

    /**
     * Refuses a chosen variant the revision does not name; 0 (back to the default) is always allowed.
     *
     * @param list<int> $variants
     */
    public static function assertOffered(array $variants, int $chosen): void
    {
        if ($chosen !== 0 && ! in_array($chosen, $variants, true)) {
            throw ManufacturingError::foreignVariant($chosen);
        }
    }

    /**
     * The positions that drop out of this assembly like a left-out position (D-1384): those of another variant.
     *
     * @param array<int, int> $positionVariant position → its variant, 0 or missing = always fitted
     * @param list<int>       $variants        the revision's variants, in their order
     * @return list<int>
     */
    public static function leftOut(array $positionVariant, array $variants, int $chosen): array
    {
        $built = self::effective($variants, $chosen);
        $out   = [];

        foreach ($positionVariant as $position => $variant) {
            if ($variant > 0 && $variant !== $built) {
                $out[] = (int) $position;
            }
        }

        return $out;
    }
    /**
     * Stefan 28.12.2026 («die Variantenauswahl … im Kopf, nicht in der Position unten»): the assembly as it would be with another
     * variant chosen — the positions of the variant it built come back, those of the new one's others drop out. A preview for the
     * page while the choice is not saved yet; packaging left out for the order's art (D-1618) stays out.
     *
     * @param array<int, int> $positions position → its variant, 0 = always fitted
     * @param list<int>       $variants  the revision's variants, in their order
     */
    public static function rechosen(Assembly $assembly, array $positions, array $variants, int $chosen): Assembly
    {
        if ($variants === []) {
            return $assembly;
        }

        $built = self::effective($variants, $chosen);

        if ($built === $assembly->variant) {
            return $assembly;
        }

        $out = array_values(array_diff($assembly->variantOut, self::leftOut($positions, $variants, $assembly->variant)));

        return new Assembly($assembly->id, $assembly->revision, $assembly->fitted, $assembly->unused, $assembly->tested, $assembly->done,
            $assembly->note, $assembly->bareBoard, array_values(array_unique([...$out, ...self::leftOut($positions, $variants, $built)])),
            $built, $assembly->later, $assembly->notSupplied);
    }

    /**
     * D-1644 S3: the parts-list positions {@see ofRevisions()} needs — those of the revisions that name variants, the only
     * ones it reads (an order page read all 5 043 for a handful of variant boards).
     *
     * @return list<int>
     */
    public static function positionsToRead(Table $revisions, int $variantsField, int $positionsField): array
    {
        $out = [];

        foreach (self::named($revisions, $variantsField) as $revision => $variants) {
            foreach ($revisions->all($revision, $positionsField) as $position) {
                $out[(int) $position] = (int) $position;
            }
        }

        return array_values($out);
    }

    /**
     * Each revision that names variants — its variants in their order and the variant of each of its positions (0 = always
     * fitted). `$positions` needs to hold only {@see positionsToRead()}.
     *
     * @return array<int, array{variants: list<int>, positions: array<int, int>}>
     */
    public static function ofRevisions(Table $revisions, Table $positions, int $variantsField, int $positionsField, int $variantField): array
    {
        $out = [];

        foreach (self::named($revisions, $variantsField) as $revision => $variants) {
            $of = [];

            foreach ($revisions->all($revision, $positionsField) as $position) {
                $of[(int) $position] = (int) ($positions->first((int) $position, $variantField) ?? 0);
            }

            $out[$revision] = ['variants' => $variants, 'positions' => $of];
        }

        return $out;
    }

    /** @return array<int, list<int>> revision → its variants, only the revisions that name some */
    private static function named(Table $revisions, int $variantsField): array
    {
        $out = [];

        foreach ($revisions->ids() as $revision) {
            $variants = array_values(array_filter(array_map('intval', $revisions->all($revision, $variantsField))));

            if ($variants !== []) {
                $out[$revision] = $variants;
            }
        }

        return $out;
    }
}
