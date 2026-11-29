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
}
