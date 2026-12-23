<?php declare(strict_types=1);
/**
 * Stage 2.0 item 62 at the boundary: «Bestücken Schritt für Schritt» — an order in «Bau» shows one open position large with
 * its form (do=fit_one); saving it changes that position's count only, and the next step follows.
 *
 *     php scripts/dev/fit-step-check.php [path/to/wordpress]
 *
 * Works on a real order in «Bau» inside the modeller's no-write bracket: nothing survives the run. Without such an order it
 * says «übersprungen» — not green (WP_ROOT, TAXMOD_ROOT override the paths).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/admin.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\WordPress\Admin\OrderActions;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$service = new ManufacturingService();

try {
    $orders = array_values(array_filter($service->orders(), static fn (BuildOrder $o): bool => $o->step === 'order_building' && ! $o->kit && ! $o->isClosed() && $o->assemblies !== []));
} catch (\Throwable $e) {
    echo 'fit-step-check: übersprungen, kein Fertigungsmodell (' . $e->getMessage() . ")\n";
    exit(0);
}

foreach ($orders as $order) {
    $assembly = $order->assemblies[0];
    $_GET     = ['page' => 'taxmod-fertigung', 'tab' => 'order_building', 'auftrag' => (string) $order->id, OrdersPage::FIT_STEP => (string) $assembly->id];
    $html     = (new OrdersPage($service))->render();

    if (! preg_match('#name="position" value="(\d+)"#', $html, $m)) {
        continue;
    }

    $position = (int) $m[1];
    $pruefe(str_contains($html, 'taxmod-mf-fitstep') && str_contains($html, 'name="do" value="fit_one"'), 'the step view of #' . $order->id . ' shows one position with its form');
    $pruefe(str_contains($html, OrdersPage::FIT_STEP . '=' . $assembly->id), 'the fitting offers «Schritt für Schritt» / the step links keep the board');
    // Zwischenlauf 5: the step's tab is the open one — it stood hidden behind «Bestückung» after the click and after each «weiter».
    $pruefe(preg_match('#data-taxmod-mf-panel="fit-step"(?! hidden)>#', $html) === 1 && preg_match('#data-taxmod-mf-panel="fitting" hidden>#', $html) === 1,
        'the step view opens on its own tab, «Bestückung» stays behind');

    $before = $assembly->fitted;
    $_POST  = ['order' => (string) $order->id, 'assembly' => (string) $assembly->id, 'position' => (string) $position, 'pieces' => '1', 'schritt' => '1'];
    $back   = [];
    $answer = (new ReflectionMethod(OrderActions::class, 'fitOne'))->invokeArgs(new OrderActions(new OrdersPage($service), $service), [$order->id, current_time('Y-m-d'), &$back]);
    $after  = (new ManufacturingService())->order($order->id)->assembly($assembly->id)?->fitted ?? [];

    $pruefe($answer === 'fitted_one' && (float) ($after[$position] ?? 0) === 1.0, 'fit_one saves the count of that position');
    $others = static fn (array $f): array => array_diff_key(array_map('floatval', $f), [$position => 0]);
    $pruefe($others($after) == $others($before), 'the other positions stay as stored');
    $pruefe(($back[OrdersPage::FIT_STEP] ?? 0) === $assembly->id && ($back['schritt'] ?? -1) === 1, 'back to the next step of the same board');

    $_POST['pieces'] = '';
    $back            = [];
    $pruefe((new ReflectionMethod(OrderActions::class, 'fitOne'))->invokeArgs(new OrderActions(new OrdersPage($service), $service), [$order->id, current_time('Y-m-d'), &$back]) === 'fit_one_empty', 'an empty count saves nothing');

    echo $bad === 0 ? "fit-step-check: green\n" : "fit-step-check: {$bad} failed\n";
    exit($bad === 0 ? 0 : 1);
}

echo "fit-step-check: übersprungen, kein Auftrag in Bau mit offener Position\n";
exit($bad === 0 ? 0 : 1);
