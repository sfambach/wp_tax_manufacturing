<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\Core\Exception\NotADuration;
use Taxmod\Core\Service\Duration;
use TaxmodManufacturing\Core\ManufacturingError;

/**
 * A production or test time in the completion dialogs as a clock «1:30:00» (Stefan 01.12. 18:00: the dialog still asked minutes),
 * read back as minutes; a bare number stays minutes as before (12 or 7,5).
 *
 * @see docs/NewConcept/90-decision-log.md D-1629
 */
final class TimeText
{
    private const NOTATION = [Duration::SECONDS => 1.0, 'min' => 60.0, 'h' => 3600.0];

    public static function clock(float $minutes): string
    {
        return (new Duration(self::NOTATION))->shown(round($minutes * 60.0));
    }

    /** @return ?float minutes; null for nothing typed */
    public static function minutes(string $typed): ?float
    {
        try {
            $seconds = (new Duration(self::NOTATION))->parse($typed);
        } catch (NotADuration) {
            throw ManufacturingError::notADuration($typed);
        }

        return $seconds === null ? null : $seconds / 60.0;
    }

    public static function typed(string $key): ?float
    {
        return self::minutes(sanitize_text_field(wp_unslash((string) ($_POST[$key] ?? ''))));
    }
}
