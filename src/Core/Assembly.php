<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * One board of a build order: the revision built, how many parts of each position are fitted (D-1763), the options left out, and
 * how many boards are tested and finished (D-1145, D-1146).
 */
final class Assembly
{
    /**
     * @param array<int, array{part: int, pieces: float}> $fitted position → the part record holding the count, and the fitted parts (D-1763)
     * @param list<int>                                  $unused optional positions this build leaves out
     * @param list<int>                                  $variantOut
     * @param list<int>                                  $later
     * @param list<int>                                  $notSupplied
     */
    public function __construct(
        public readonly int $id,
        public readonly int $revision,
        public readonly array $fitted,
        public readonly array $unused,
        public readonly int $tested = 0,
        public readonly int $done = 0,
        public readonly string $note = '',
        // D-1572: the bare board as a material of its own («Platinen» → «für Revision»); 0 while the revision has none.
        public readonly int $bareBoard = 0,
        // D-1598: positions of another variant than the one this assembly builds; derived, never stored as «unused».
        // D-1618: also the packaging lines meant for another art of order.
        public readonly array $variantOut = [],
        // D-1598: the variant this assembly builds (the chosen one or the revision's default); 0 when the revision names none.
        public readonly int $variant = 0,
        // D-1652: positions that belong to the board but are fitted later; open until refilled or, at the test's end, not supplied.
        public readonly array $later = [],
        // D-1653: positions the finished boards are delivered without; back to «later» with «Zurück in Test».
        public readonly array $notSupplied = [],
    ) {
    }

    /**
     * D-1384 and D-1598: left out by choice or by the variant built; D-1652/D-1653: nor does a position fitted later, or one the
     * boards go without, take anything at «Fertig».
     *
     * @return list<int>
     */
    public function leftOut(): array
    {
        return array_values(array_unique([...$this->unused, ...$this->variantOut, ...$this->later, ...$this->notSupplied]));
    }

    /**
     * D-1652: what still waits for its part — fitted later or, after the test, delivered without (D-1653).
     *
     * @return list<int>
     */
    public function deferred(): array
    {
        return array_values(array_unique([...$this->later, ...$this->notSupplied]));
    }

    /** D-1572: the bare board material of this assembly — its own record under «Platinen»; 0 while the revision has none. */
    public function boardThing(): int
    {
        return $this->bareBoard;
    }

    /** D-1763: the parts of a position fitted so far, over all boards of the assembly — stored as entered, one by one. */
    public function fittedPieces(int $position): float
    {
        return (float) ($this->fitted[$position]['pieces'] ?? 0.0);
    }

    /** D-1763: the boards on which a position is complete — derived from its parts, never stored (replaces D-1146's count). */
    public function fittedOn(int $position, float $count): int
    {
        return Demand::boardsOf($this->fittedPieces($position), $count);
    }
}
