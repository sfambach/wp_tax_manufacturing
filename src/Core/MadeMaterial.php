<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Stefan 01.01.2027 (ESP32 BT2PS2, card «Ja, Story + Bau»): a revision with assembly variants (D-1598) has one finished
 * material per variant, so pieces with the D1 mini and with the WROOM are told apart in the stock. The material names its
 * variant in the field «Bestückungsvariante»; one without a variant is the revision's material from before the split.
 */
final class MadeMaterial
{
    /**
     * Earth r136: the variant a new material can store — 0 when the node it is made in does not carry the variant field.
     *
     * @param list<int> $carried the relation ids the node carries, inherited ones included
     */
    public static function storable(int $variant, array $carried, int $field): int
    {
        return $variant > 0 && in_array($field, $carried, true) ? $variant : 0;
    }

    /**
     * Earth r130 (S11 A2): the variant goes after the whole name — «ESP32 · Rev 1, bestückt · D1 mini», never before «, bestückt».
     */
    public static function named(string $made, string $variant): string
    {
        return $variant === '' ? $made : $made . ' · ' . $variant;
    }

    /**
     * Stefan 01.01.2027 (Nomenklatur): «ESP32 BT2PS2 (SMD) · Rev 1, bestückt · B1 · WROOM» — the revision's number stands once;
     * where the material's name already carries it, the variant's code drops its «1-».
     */
    public static function withoutKnownVersion(string $variantName, string $base, string $version): string
    {
        $short = trim(preg_replace('/^(rev(ision)?\.?|v)\s*/iu', '', trim($version)) ?? $version);

        if ($short === '' || ! str_starts_with($variantName, $short . '-')
            || preg_match('/(?<![\p{L}\p{N}.])' . preg_quote($short, '/') . '(?![\p{L}\p{N}]|\.\p{N})/iu', $base) !== 1) {
            return $variantName;
        }

        return substr($variantName, strlen($short) + 1);
    }

    /**
     * The material of this variant among the revision's materials of one art (thing → its variant, 0 = none): the one naming
     * the variant; while none of them names any variant, the revision's one material (the state before the split); else none,
     * so the variant gets its own. Variant 0 (a revision without variants) takes one without a variant, else the lowest.
     *
     * @param array<int, int> $candidates thing → its variant
     */
    public static function choose(array $candidates, int $variant): ?int
    {
        if ($candidates === []) {
            return null;
        }

        $named = array_filter($candidates, static fn (int $of): bool => $of > 0);

        if ($variant > 0 && $named !== []) {
            $mine = array_keys(array_filter($candidates, static fn (int $of): bool => $of === $variant));

            return $mine === [] ? null : min($mine);
        }

        $plain = array_keys(array_diff_key($candidates, $named));

        return min($plain === [] ? array_keys($candidates) : $plain);
    }
}
