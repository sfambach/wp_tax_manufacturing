<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Stefan 24.12.: «Schaltplan an jeder Revision, damit man ihn bei der Fertigung in neuem Fenster anzeigen kann», dazu der
 * Bestückungsplan, «nur als Link die beiden Pläne erstmal». Read from the revision's «Quellen» (D-999: a source holds
 * «Webseite» and/or «Datei» and its category) — no field of its own (Feldkatalog).
 */
final class RevisionPlans
{
    public const SCHEMATIC = 'schematic';
    public const ASSEMBLY  = 'assembly';
    /** Stefan 01.01.2027: the Gerber zip a board is ordered with. */
    public const GERBER    = 'gerber';

    /**
     * @param list<array{category: string, website: string, file: string}> $sources the revision's sources in field order
     * @param array<string, string> $categories category value id → {@see SCHEMATIC}, {@see ASSEMBLY} or {@see GERBER}
     * @param callable(string): string $resolve a stored file («media:<id>», an id or an address) → its address, '' for none
     * @return list<array{kind: string, url: string}> schematics first, Gerber last, each address once; the file wins over the website
     */
    public static function of(array $sources, array $categories, callable $resolve): array
    {
        $out  = [self::SCHEMATIC => [], self::ASSEMBLY => [], self::GERBER => []];
        $seen = [];

        foreach ($sources as $source) {
            $kind = $categories[$source['category']] ?? null;

            if ($kind === null) {
                continue;
            }

            $url = $resolve(trim($source['file']));
            $url = $url !== '' ? $url : $resolve(trim($source['website']));

            if ($url === '' || isset($seen[$url])) {
                continue;
            }

            $seen[$url]   = true;
            $out[$kind][] = ['kind' => $kind, 'url' => $url];
        }

        return [...$out[self::SCHEMATIC], ...$out[self::ASSEMBLY], ...$out[self::GERBER]];
    }
}
