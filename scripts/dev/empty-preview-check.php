<?php declare(strict_types=1);
/**
 * Stage 1.2 / Earth 23.12. (K08): the window before a bulk «Empty the container» books. Every ticked order shows what goes back
 * or why it stays; when none of them has anything left, the window says so and offers no «Empty» — never only the general text.
 *
 *     php scripts/dev/empty-preview-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller, the stock module and this module active, seeded once with scripts/dev/seed-manufacturing.php
 * (WP_ROOT, TAXMOD_ROOT override the paths). Uses the modeller's no-write bracket: nothing survives the run.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);
define('WP_ADMIN', true);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

// Live 20.12.: with «Planung überspringen» an order needs a box at create; the open order of the mixed case has none.
update_option(\TaxmodManufacturing\WordPress\Admin\SettingsTab::OPTION, ['skip_planning' => false] + (array) get_option(\TaxmodManufacturing\WordPress\Admin\SettingsTab::OPTION, []), false);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$fixture = (array) get_option('taxmod_mf_check_fixture', []);
$order   = (int) ($fixture['order'] ?? 0);
$box     = (int) ($fixture['box'] ?? 0);
$part    = (int) ($fixture['part'] ?? 0);

if ($order === 0 || $box === 0 || $part === 0 || ! class_exists(\TaxmodStock\WordPress\StockService::class)) {
    echo "empty-preview-check: übersprungen, keine Saat (seed-manufacturing.php) oder kein Lager-Modul\n";
    exit(0);
}

$step = static function (array $args): mixed {
    $result = wp_get_ability('taxmod-manufacturing/order')->execute($args);

    if (is_wp_error($result)) {
        echo '  step ', json_encode($args), ': ', $result->get_error_message(), "\n";
    }

    return $result;
};
// The fixture order built and ended: fitting consumes what lay in its box, so the box is empty.
$step(['action' => 'fit_finish', 'order' => $order, 'minutes' => 1]);
$step(['action' => 'done', 'order' => $order]);
$pruefe((new ManufacturingService())->order($order)->isClosed(), 'the fixture order is ended (' . (new ManufacturingService())->order($order)->step . ')');

$fenster = static function (array $ids): string {
    $m = new ReflectionMethod(OrdersPage::class, 'emptyPreview');

    return (string) $m->invoke(new OrdersPage(), $ids);
};

// All empty: the window says so, names the reason and offers no «Empty».
$html = $fenster([$order]);
$pruefe(str_contains($html, 'notice-warning') && str_contains($html, 'Nichts zu räumen') && str_contains($html, 'nichts mehr im Gebinde')
    && ! str_contains($html, 'name="confirmed" value="1"'),
    'Earth 23.12. K08: all ticked containers empty — the window says «Nichts zu räumen», names «nichts mehr im Gebinde», offers no «Gebinde leer räumen»');

// Mixed: something put back into the ended order's box, and a second order not ended yet.
\TaxmodStock\WordPress\Plugin::booking(static fn () => (new \TaxmodStock\WordPress\StockService())->bookInventory([new \TaxmodStock\Core\InventoryRow($part, null, '__Leeren', '4', null, '')], current_time('Y-m-d'), 'Inventur'));
// The newest lot of the part that lies outside the box — the one just counted.
$stock = new \TaxmodStock\WordPress\StockService();
$lot   = 0;
$from  = 0;
foreach ($stock->ledger()->stockByPlace() as $one => $at) {
    foreach ($at as $where => $pieces) {
        if ($pieces >= 3.0 && $where !== $box && in_array($one, $stock->ledger()->lotsOf($part), true) && $one > $lot) {
            [$lot, $from] = [(int) $one, (int) $where];
        }
    }
}
$moved = wp_get_ability('taxmod-stock/book-transfer')->execute(['note' => '__empty-preview-check', 'rows' => [['lot' => $lot, 'from' => $from, 'to' => $box, 'quantity' => '3']]]);
$pruefe(! is_wp_error($moved), 'three pieces lie in the ended order\'s box again' . (is_wp_error($moved) ? ' (' . $moved->get_error_message() . ')' : ''));
$open = (new ManufacturingService())->create((int) $fixture['project'], '1', null, '__empty-preview offen');
$html = $fenster([$order, $open]);
$text = trim((string) preg_replace('/\s+/u', ' ', wp_strip_all_tags($html)));
$pruefe(str_contains($html, 'notice-info') && str_contains($html, 'name="confirmed" value="1"'), 'Earth 23.12. K08: mixed — «Gebinde leer räumen» is offered (' . mb_substr($text, 0, 300) . ')');
// The parts with their places come from the stock's return plan (Lager #694); a stock without it gets the general sentence.
$pruefe(has_filter(ManufacturingService::RETURN_PLAN_FILTER)
    ? preg_match('/<li>[^<]*: 3 [^<]*zurück nach [^<]*<\/li>/u', $html) === 1
    : str_contains($text, 'Alles, was im Gebinde liegt, geht zurück'),
    'mixed — the ended order shows its 3 pieces and where they go (' . (has_filter(ManufacturingService::RETURN_PLAN_FILTER) ? 'return plan' : 'stock without return plan: general sentence') . ')');
$pruefe(str_contains($html, 'Bleibt, wie es ist: noch nicht abgeschlossen'), 'mixed — the open order «Bleibt, wie es ist: noch nicht abgeschlossen …»');

wp_set_current_user(0);
echo $bad === 0 ? "empty-preview-check: green\n" : "empty-preview-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
