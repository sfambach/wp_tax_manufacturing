<?php declare(strict_types=1);
/**
 * D-1611 at the boundary (Prüftor 01.12.): the bulk way back out of «Bau» for two orders, one of them fitted — the other goes
 * back, the fitted one is refused and named, both in one act that one undo takes back (PR-9). E22: an order without a box does
 * not go into «Bau» — the row says why, the bulk leaves it out and names it.
 *
 *     php scripts/dev/back-bulk-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller and this module active, and a project with a board revision and a box — on a test WordPress run
 * scripts/dev/seed-manufacturing.php once first (WP_ROOT, TAXMOD_ROOT override the paths). Uses the modeller's no-write bracket: nothing survives the run.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\ModelDoor;
use TaxmodManufacturing\WordPress\Admin\OrderActions;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

// Live 20.12.: with «Planung überspringen» an order needs a box at create; this check makes orders without one in «Planung».
update_option(\TaxmodManufacturing\WordPress\Admin\SettingsTab::OPTION, ['skip_planning' => false] + (array) get_option(\TaxmodManufacturing\WordPress\Admin\SettingsTab::OPTION, []), false);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$service = new ManufacturingService();
$today   = current_time('Y-m-d');
$orders  = [];
$boxless = 0;

// Two orders of the first project that has a board revision. ⚠️ *Prüftor 01.12.: a test WordPress without the manufacturing
// model ended here in a fatal («No node …»); without a project the run says so and stops, it is not counted as green.*
try {
    $projects = array_keys($service->projects());
    // The project scripts/dev/seed-manufacturing.php seeded comes first, found by its option, never by its name.
    $fixture  = (int) (((array) get_option('taxmod_mf_check_fixture', []))['project'] ?? 0);
    $projects = array_values(array_unique(in_array($fixture, $projects, true) ? [$fixture, ...$projects] : $projects));
} catch (\Throwable $e) {
    echo 'back-bulk-check: übersprungen, kein Fertigungsmodell (' . $e->getMessage() . ")\n";
    exit(0);
}

// E22: «In Bau» needs a box, so both orders get one of their project's boxes.
foreach ($projects as $project) {
    $box = array_key_first($service->boxesOf($project));

    if ($box === null) {
        continue;
    }

    try {
        $orders = [$service->create($project, '1', (int) $box, '__back-bulk A'), $service->create($project, '1', (int) $box, '__back-bulk B')];
        $boxless = $service->create($project, '1', null, '__back-bulk ohne Gebinde');
        break;
    } catch (\Throwable) {
        continue;
    }
}

if (count(array_filter($orders)) !== 2) {
    echo "back-bulk-check: übersprungen, kein Projekt mit Bauplan und Gebinde\n";
    exit(0);
}

[$fitted, $free] = $orders;

foreach ($orders as $order) {
    if ($service->structure()->hasValue('order_staging') && $service->order($order)->step === 'order_planned') {
        $service->setStep($order, 'order_staging', $today);
    }

    $service->setStep($order, 'order_building', $today);
}

// Fit one position of the first order.
$part     = $service->order($fitted)->assemblies[0];
$position = array_key_first(array_column($service->partsLists([$part->revision])[$part->revision] ?? [], 'count', 'id'));
$pruefe($position !== null, 'the check order has a position to fit');
$service->updateAssembly($fitted, $part->id, [(int) $position => 1.0], $part->unused, null, null, null, $today);
$pruefe(OrdersPage::isFitted($service->order($fitted)), 'the first order counts as fitted');

$back    = ['tab' => 'order_building'];
$actions = new OrderActions(new OrdersPage($service), $service);
$message = (new ReflectionMethod(OrderActions::class, 'stepBulk'))->invokeArgs($actions, [OrdersPage::BULK_BACK, $orders, $today, &$back]);
$back    = (array) $back;

$pruefe($message === 'stepped_back_fitted', 'the answer names a refusal: ' . $message);
$pruefe(($back['short'] ?? '') === (string) $fitted, 'the fitted order is the one named');
$pruefe($service->order($fitted)->step === 'order_building', 'the fitted order stays in «Bau»');
$pruefe($service->order($free)->step !== 'order_building', 'the other order went back');
$pruefe(is_int($back['act'] ?? null), 'the bulk is one act with a number');

if (is_int($back['act'] ?? null)) {
    (new ModelDoor())->undo($back['act']);
    // The undo goes past this service, whose reads are cached; a fresh one reads what the model now holds.
    $pruefe((new ManufacturingService())->order($free)->step === 'order_building', 'one undo takes it back');
}

// Stage 1.4 (Variante A): where the stock builds without a box, the order without one goes into «Bau».
if (ManufacturingService::buildsWithoutBox()) {
    if ((new ManufacturingService())->order($boxless)->step === 'order_planned') {
        try {
            $service->setStep($boxless, 'order_staging', $today);
        } catch (\TaxmodManufacturing\Core\ManufacturingError) {
            // A model without «Bereitstellung» goes from planning straight into build.
        }
    }

    $service->setStep($boxless, 'order_building', $today);
    $pruefe((new ManufacturingService())->order($boxless)->step === 'order_building', 'stage 1.4: without a box «In Bau» goes on (the stock builds without a box)');

    echo $bad === 0 ? "back-bulk-check: green\n" : "back-bulk-check: {$bad} failed\n";
    exit($bad === 0 ? 0 : 1);
}

// E22: the row refuses with the reason, the bulk leaves the order without a box where it is and names it.
try {
    $service->setStep($boxless, 'order_building', $today);
    $pruefe(false, 'the row refuses «In Bau» without a box');
} catch (\TaxmodManufacturing\Core\ManufacturingError $e) {
    $pruefe($e->reason === 'stock_refused' && str_contains($e->detail, 'Gebinde'), 'the row refuses «In Bau» without a box: ' . $e->detail);
}

$back    = ['tab' => 'order_planned'];
$message = (new ReflectionMethod(OrderActions::class, 'stepBulk'))->invokeArgs($actions, [OrdersPage::BULK_BUILDING, [$boxless], $today, &$back]);
$back    = (array) $back;
$pruefe($message === 'stepped_short', 'the bulk answer names a refusal: ' . $message);
$pruefe(($back['short'] ?? '') === (string) $boxless, 'the order without a box is the one named');
$pruefe((new ManufacturingService())->order($boxless)->step !== 'order_building', 'the order without a box stays out of «Bau»');

echo $bad === 0 ? "back-bulk-check: green\n" : "back-bulk-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
