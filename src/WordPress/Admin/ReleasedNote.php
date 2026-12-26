<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

/**
 * Stefan 26.12.2026 (D-1837, card «Behalten, Abgleich jetzt vor 1.0»): what a change in planning gave free is named on the page it
 * comes back to, never silently — kept for one page view, as {@see BulkReport} keeps its list.
 */
final class ReleasedNote
{
    private const KEY = 'taxmod_manufacturing_released_';

    /** @param list<string> $lines «2 × name» per line given free */
    public static function remember(array $lines): void
    {
        if ($lines === []) {
            return;
        }

        set_transient(self::KEY . get_current_user_id(), $lines, 60);
    }

    /** @return list<string> the remembered lines, once; empty without them */
    public static function take(): array
    {
        $lines = get_transient(self::KEY . get_current_user_id());
        delete_transient(self::KEY . get_current_user_id());

        return is_array($lines) ? array_values(array_map('strval', $lines)) : [];
    }
}
