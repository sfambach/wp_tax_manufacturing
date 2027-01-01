<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Stefan 01.01.2027 («Einmal würde reichen und die Revisionsnummer dazu … das ist ja was Generelles»): a revision is named
 * once, with its number — «Arcade-Joystick Hauptplatine 0.4», not «Arcade-Joystick Hauptplatine · Arcade-Joystick Hauptplatine».
 * The plan's name stands once; the revision's own word follows when it says more; the field «Version» follows unless the word
 * already carries it («Cart - Nano-Platine 1.2», «Pi1541io Rev 5»). No number is made up: an empty version adds nothing.
 */
final class RevisionName
{
    public const SEPARATOR = ' · ';

    public static function of(string $board, string $label, string $version): string
    {
        $board   = trim($board);
        $label   = trim($label);
        $version = trim($version);

        $plain   = self::plain($board);

        if ($label === '' || $label === $version || BoardName::key($label) === BoardName::key($board)) {
            $name = $board !== '' ? $board : $label;
        } elseif ($board === '' || str_starts_with($label, $board) || str_starts_with(BoardName::key($label), BoardName::key($board))
            || ($plain !== '' && $plain !== $board && str_starts_with($label, $plain))) {
            // Earth r119: «Nano-Platine (MCP23017)» and «… Nano-Platine MCP23017 1.2», «RGB-LED v1 (diskret)» and «RGB-LED v1 1»
            // name the same plan — brackets are no difference.
            $name = $label;
        } else {
            $name = $board . self::SEPARATOR . $label;
        }

        // Earth r119: «MCEBlaster (THT) Rev 0.1» with version «Rev 0.1» — a version the name ends with is there already.
        if ($version === '' || self::endsWith($name, $version) || self::names($board === '' ? $name : self::rest($name, $board, $plain), $version)) {
            return $name;
        }

        return $name === '' ? $version : $name . ' ' . $version;
    }

    /** What the name says beyond the plan's name — a number inside the plan's name («XT-AT-PC-RGB-LED v2») is not the version. */
    private static function rest(string $name, string $board, string $plain): string
    {
        foreach ([$board, $plain] as $front) {
            if ($front !== '' && str_starts_with($name, $front)) {
                return substr($name, strlen($front));
            }
        }

        return $name;
    }

    /** The plan's name without its bracketed parts: «XT-AT-PC-RGB-LED v1 (diskret)» → «XT-AT-PC-RGB-LED v1». */
    private static function plain(string $board): string
    {
        return trim(preg_replace('/\s+/u', ' ', preg_replace('/\([^)]*\)/u', '', $board) ?? $board) ?? $board);
    }

    /** Whether the name ends with the version as a whole word («… Rev 0.1» with «0.1» or «Rev 0.1»). */
    private static function endsWith(string $name, string $version): bool
    {
        return preg_match('/(?<![\p{L}\p{N}.])' . preg_quote($version, '/') . '$/iu', $name) === 1;
    }

    /** Whether the text carries the version as a whole word: «1.2» in «… 1.2» and «Rev 5» in «Pi1541io Rev 5», not «1» in «1.2». */
    private static function names(string $text, string $version): bool
    {
        return preg_match('/(?<![\p{L}\p{N}.])' . preg_quote($version, '/') . '(?![\p{L}\p{N}]|\.\p{N})/iu', $text) === 1;
    }
}
