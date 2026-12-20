<?php declare(strict_types=1);
/**
 * Stefan 20.12.2026: «Verlust je Schnitt» hangs at the material's group; the Fertigung takes the stock's answer from
 * `taxmod_stock_cut_losses` (group field first, then the Lager record) and reads the Lager record itself only without it.
 *
 *     php scripts/dev/cut-loss-filter-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller and the stock module active. Uses the modeller's no-write bracket.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$filter = ManufacturingService::CUT_LOSSES_FILTER;
$pruefe($filter === 'taxmod_stock_cut_losses', 'the Fertigung asks the stock\'s filter taxmod_stock_cut_losses');
// The stock's side comes with wp_tax_stock#618 (released together); a stock from before it only gets a note.
if (has_filter($filter) !== false) {
    $pruefe(is_array(apply_filters($filter, null, ['things' => [999901]])), 'the stock module answers taxmod_stock_cut_losses');
} else {
    echo "  NOTE the stock module here is older than wp_tax_stock#618 and does not answer yet; the stub below stands for it\n";
}

$cutLoss    = new ReflectionMethod(ManufacturingService::class, 'cutLoss');
$stripStock = new ReflectionMethod(ManufacturingService::class, 'stripStock');
$asked      = new ReflectionMethod(ManufacturingService::class, 'stockCutLosses');
$things     = [999901, 999902];

// The stock's answer stands for the group's value: a stub ahead of the stock says 4 for one strip and nothing for the other.
$stub = static fn (mixed $previous, mixed $args): array => [999901 => 4, 999902 => 0];
add_filter($filter, $stub, 1, 2);
$pruefe($cutLoss->invoke(new ManufacturingService(), $things) === [999901 => 4], 'cutLoss takes the stock\'s answer, only above nothing');
$pruefe((((array) $stripStock->invoke(new ManufacturingService(), $things))[0] ?? null) === [999901 => 4], 'stripStock takes the stock\'s answer for the loss per cut');
remove_filter($filter, $stub, 1);

// Without the stock's answer the Fertigung keeps its own read of the Lager record.
$saved = $GLOBALS['wp_filter'][$filter] ?? null;
remove_all_filters($filter);
$service = new ManufacturingService();
$pruefe($asked->invoke($service, $things) === null, 'without the filter the stock\'s answer is null');

try {
    $own = $cutLoss->invoke($service, $things);
    $pruefe(is_array($own) && ! isset($own[999901]), 'without the filter cutLoss reads the Lager record (none for an unknown material)');
} catch (\Throwable $e) {
    $pruefe(false, 'without the filter cutLoss reads the Lager record: ' . $e->getMessage());
}

if ($saved !== null) {
    $GLOBALS['wp_filter'][$filter] = $saved;
}

echo $bad === 0 ? "cut-loss-filter-check: green\n" : "cut-loss-filter-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
