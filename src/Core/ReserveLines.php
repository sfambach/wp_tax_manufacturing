<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * «Aus Bestand wählen» over MCP (Stefan 05.12.2026): the ability's lines [{thing, place, quantity, position}] as the page's
 * reservation lines for ManufacturingService::reserve — a material reserved where it lies is consumed there (D-1302).
 */
final class ReserveLines
{
    /**
     * @param array<mixed> $lines
     * @return list<array{thing: int, from: int, qty: float, position?: int}>|null null when a line lacks thing, place or a quantity above 0
     */
    public static function of(array $lines): ?array
    {
        $out = [];

        foreach ($lines as $line) {
            $line     = is_array($line) ? $line : [];
            $thing    = (int) ($line['thing'] ?? 0);
            $place    = (int) ($line['place'] ?? 0);
            $qty      = is_numeric($line['quantity'] ?? null) ? (float) $line['quantity'] : 0.0;
            $position = (int) ($line['position'] ?? 0);

            if ($thing <= 0 || $place <= 0 || $qty <= 0.0) {
                return null;
            }

            $out[] = ['thing' => $thing, 'from' => $place, 'qty' => $qty] + ($position > 0 ? ['position' => $position] : []);
        }

        return $out === [] ? null : $out;
    }
}
