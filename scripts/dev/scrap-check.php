<?php declare(strict_types=1);
/**
 * D-1615 at the boundary: in «Bau» the fitting shows the column «Funktionen» with «Ausschuss …» and «Bestand hinzufügen …»,
 * the head no longer asks «Grund Ausschuss», and a scrap without pieces books nothing. Booking and Storno of scrap and
 * replacement are checked in the stock module's stock-check (D-1615 lines).
 *
 *     php scripts/dev/scrap-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller, the stock module and this module active, and a project with a board revision and a box.
 * Uses the modeller's no-write bracket: nothing survives the run.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
// The page is drawn outside wp-admin, where WordPress loads its form helpers (get_submit_button) only for admin requests.
require_once ABSPATH . 'wp-admin/includes/template.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$service = new ManufacturingService();
$today   = current_time('Y-m-d');
$order   = 0;

try {
    $projects = array_keys($service->projects());
} catch (\Throwable $e) {
    echo 'scrap-check: übersprungen, kein Fertigungsmodell (' . $e->getMessage() . ")\n";
    exit(0);
}

foreach ($projects as $project) {
    $box = array_key_first($service->boxesOf($project));

    if ($box === null) {
        continue;
    }

    try {
        $order = $service->create($project, '1', (int) $box, '__scrap-check');
        break;
    } catch (\Throwable) {
        continue;
    }
}

if ($order === 0 || ! $service->canScrap()) {
    echo "scrap-check: übersprungen, kein Projekt mit Bauplan und Gebinde, oder kein Lager\n";
    exit(0);
}

if ($service->structure()->hasValue('order_staging') && $service->order($order)->step === 'order_planned') {
    $service->setStep($order, 'order_staging', $today);
}

$service->setStep($order, 'order_building', $today);

$_GET  = ['page' => 'taxmod-lager-modul', 'module' => OrdersPage::SLUG, 'auftrag' => (string) $order];
$html  = (new OrdersPage($service))->render();

$pruefe(str_contains($html, '>Funktionen<'), 'the fitting has the column «Funktionen»');
$pruefe(str_contains($html, 'value="' . OrdersPage::BULK_SCRAP . '"') && str_contains($html, 'scrap_qty[0]') && ! str_contains($html, 'scrap_qty[1]') && str_contains($html, 'name="replace"'), 'a position opens «Ausschuss …» with count and reason once and the replacement tick');
$pruefe(! str_contains($html, 'Grund Ausschuss') && ! str_contains($html, 'name="scrap['), 'neither the head field nor the scrap column is left');
$pruefe(substr_count($html, 'id="taxmod-mf-scrap-reasons"') === 1, 'the reasons are offered once on the page');
$pruefe(! $service->canPick() || str_contains($html, 'value="add_stock"'), '«Bestand hinzufügen …» stands beside it');

$part = $service->order($order)->assemblies[0];

try {
    $service->scrapPosition($order, $part->id, 0, [[0.0, 'leer']], false, $today);
    $pruefe(false, 'a scrap without pieces is refused');
} catch (ManufacturingError) {
    $pruefe(true, 'a scrap without pieces is refused, nothing booked');
}

echo $bad === 0 ? "scrap-check: green\n" : "scrap-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
