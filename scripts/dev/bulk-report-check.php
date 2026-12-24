<?php declare(strict_types=1);
/**
 * 2.0 item 6 (Stefan 22.12.2026 «popup mit fehlerprotokoll bei massenaktion»): a bulk action of the manufacturing names every order
 * it left behind with its reason in the modeller's error log, once, on the page it returns to — not only the order numbers.
 *
 *     php scripts/dev/bulk-report-check.php [path/to/wordpress]
 *
 * Writes nothing to the model: the bulk action meets an order that does not exist; only the user's report transient comes and
 * goes (WP_ROOT overrides the path).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);
define('WP_ADMIN', true);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodManufacturing\WordPress\Admin\BulkReport;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;

wp_set_current_user(1);
// Held back so the handler can still send its redirect headers, as in a real request.
ob_start();

$bad    = 0;
$pruefe = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

BulkReport::remember('__Titel', [11 => 'first reason', 12 => 'second reason']);
$html = BulkReport::take(static fn (int $id): array => ['label' => '__Auftrag ' . $id, 'url' => 'https://example.org/?auftrag=' . $id]);
$pruefe(str_contains($html, '__Titel') && str_contains($html, '__Auftrag 11') && str_contains($html, 'first reason') && str_contains($html, 'second reason'), 'the error log names each order with its reason', substr(wp_strip_all_tags($html), 0, 200));
$pruefe(str_contains($html, 'auftrag=12'), 'each order is linked');
$pruefe(BulkReport::take(static fn (int $id): array => ['label' => '', 'url' => '']) === '', 'shown once');
BulkReport::remember('__Leer', []);
$pruefe(BulkReport::take(static fn (int $id): array => ['label' => '', 'url' => '']) === '', 'nothing left behind, no error log');

// The handler ends the request with its redirect; the checks on the page it goes back to run on the way out.
$to = '';
add_filter('wp_redirect', static function (string $location) use (&$to): string {
    $to = $to !== '' ? $to : $location;

    return $location;
}, 1);

$source = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/OrderActions.php');
$pruefe(preg_match('/catch \(ManufacturingError\) \{\s*\$(refused|short)\[\] =/', $source) === 0, 'no bulk action keeps only the number of an order it left behind');

register_shutdown_function(static function () use (&$to, $pruefe): void {
    global $bad;
    parse_str((string) parse_url($to, PHP_URL_QUERY), $query);
    $pruefe(($query['msg'] ?? '') === 'reopen_refused' && ($query['short'] ?? '') === '999999901', 'a refused «Wieder aufnehmen» goes back with the order named', $to);
    $_POST = $_REQUEST = [];
    $_GET  = $query;
    $page  = (new OrdersPage())->render();
    $pruefe(str_contains($page, 'taxmod-report') && str_contains($page, '#999999901'), 'that page brings the error log with the order and its reason');
    echo $bad === 0 ? "bulk-report-check: green\n" : "bulk-report-check: $bad red\n";
    exit($bad === 0 ? 0 : 1);
});

$_POST = $_REQUEST = ['action' => OrdersPage::BULK_REOPEN, '_wpnonce' => wp_create_nonce(OrdersPage::NONCE), 'tab' => 'order_done', 'selected' => ['999999901']];
(new OrdersPage())->handle(OrdersPage::BULK_REOPEN);

// The handler did not end the request.
$pruefe(false, 'the bulk action ends with its redirect');
exit(1);
