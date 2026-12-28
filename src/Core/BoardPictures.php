<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Platinen-Regel (Stefan 2026-12-22): a picture of the empty board hangs at the revision AND at its bare board material. Given the
 * bare boards (revision → bare board, D-1572) and the record a picture is added to, the other record of the pair — or none.
 */
final class BoardPictures
{
    /**
     * @param array<int, int> $boards revision → bare board
     * @return array{record: int, isBoard: bool}|null the other record; `isBoard` when that one is the bare board
     */
    public static function partner(array $boards, int $record): ?array
    {
        if ($record <= 0) {
            return null;
        }

        if (($boards[$record] ?? 0) > 0) {
            return ['record' => $boards[$record], 'isBoard' => true];
        }

        $revision = array_search($record, $boards, true);

        return $revision === false || (int) $revision <= 0 ? null : ['record' => (int) $revision, 'isBoard' => false];
    }
}
