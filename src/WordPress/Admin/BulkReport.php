<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\WordPress\Admin\ListPage;

/**
 * 2.0 item 6 (Stefan 22.12.2026 «popup mit fehlerprotokoll bei massenaktion»): the orders a bulk action of the manufacturing left
 * behind, each with its reason, kept for this user and shown once on the page it returns to as the modeller's error log.
 */
final class BulkReport
{
    private const KEY = 'taxmod_manufacturing_bulk_report_';

    /** @param array<int, string> $reasons order → why it was left behind */
    public static function remember(string $title, array $reasons): void
    {
        if ($reasons === []) {
            return;
        }

        set_transient(self::KEY . get_current_user_id(), ['title' => $title, 'reasons' => $reasons], 60);
    }

    /**
     * The remembered error log, once; empty without one.
     *
     * @param callable(int): array{label: string, url: string} $order
     */
    public static function take(callable $order): string
    {
        $report = get_transient(self::KEY . get_current_user_id());

        if (! is_array($report) || ! is_array($report['reasons'] ?? null) || $report['reasons'] === []) {
            return '';
        }

        delete_transient(self::KEY . get_current_user_id());
        $rows = [];

        foreach ($report['reasons'] as $id => $reason) {
            $rows[] = $order((int) $id) + ['reason' => (string) $reason];
        }

        /* translators: %d: number of orders left behind */
        return ListPage::reportDialog((string) ($report['title'] ?? ''), sprintf(_n('%d order was left as it was:', '%d orders were left as they were:', count($rows), 'taxmod-manufacturing'), count($rows)), $rows);
    }
}
