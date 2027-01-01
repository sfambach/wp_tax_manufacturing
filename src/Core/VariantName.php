<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Stefan 01.01.2027 (card «Ja, so»): an assembly variant is named «<Revision>-B<n>[.k] · <Kurzname>» — «1-B2 · MAX3232».
 * B1 is the revision's first (default) variant, the count starts again with each revision; «.k» is a correction of the same
 * variant once boards were built with the old state. No number is made up: without a version the code is «B2».
 */
final class VariantName
{
    public const SEPARATOR = ' · ';

    /** «1-B2.1»; the version without a leading «Rev»/«v» («Rev 5» → «5-B1»), the correction only when above 0. */
    public static function code(string $version, int $number, int $correction = 0): string
    {
        $version = trim(preg_replace('/^(rev(ision)?\.?|v)\s*/iu', '', trim($version)) ?? $version);
        $code    = 'B' . max(1, $number) . ($correction > 0 ? '.' . $correction : '');

        return $version === '' ? $code : $version . '-' . $code;
    }

    /** «1-B2 · MAX3232»; a name that already starts with a B code («B2 · MAX3232», «1-B2 MAX3232») loses it, the code is formed anew. */
    public static function of(string $version, int $number, int $correction, string $label): string
    {
        $code  = self::code($version, $number, $correction);
        $label = trim(preg_replace('/^(\S+-)?B\d+(\.\d+)?(\s*·\s*|\s+|$)/u', '', trim($label)) ?? $label);

        return $label === '' ? $code : $code . self::SEPARATOR . $label;
    }
}
