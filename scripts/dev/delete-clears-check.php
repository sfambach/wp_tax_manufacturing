<?php declare(strict_types=1);
/**
 * Stefan 27.12.2026 (R9 finding G6): «Löschen» leaves the container as it is unless «Return the container on delete» is switched on
 * (off by default); on, the dialog lists the parts the order moved in and the delete books them back to their shelf first.
 *
 *     php scripts/dev/delete-clears-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller, the stock module and this module active with their seeded models (seed-stock.php,
 * seed-manufacturing.php). Builds its own project, revision, box and stock in the modeller's no-write bracket.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/lib/seed-model.php';

use TaxmodManufacturing\Core\ProductionSettings;
use TaxmodManufacturing\WordPress\Admin\OrderActions;
use TaxmodManufacturing\WordPress\Admin\SettingsTab;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\ManufacturingService;
use TaxmodStock\Core\InventoryRow;
use TaxmodStock\WordPress\StockService;

wp_set_current_user(1);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$service = new ManufacturingService();
$s       = $service->structure();
$today   = current_time('Y-m-d');
$label   = (string) $s->field('label');
$node    = (new \Taxmod\WordPress\ModelDoor())->targetOf($s->field('position_part'));

if (! $service->canRelease()) {
    echo "delete-clears-check: übersprungen, das Lager bietet kein Lösen von Reservierungen\n";
    exit(1);
}

// Own fixture: one part, a revision with one position of 1, its board and project.
$refs = taxmod_seed_apply([
    ['op' => 'create_record', 'ref' => 'part', 'node' => $node, 'values' => [$label => '__clear Teil']],
    ['op' => 'create_record', 'ref' => 'revision', 'node' => $s->node('board_revision'), 'values' => [
        $label                                   => '__clear Revision',
        (string) $s->field('revision_positions') => ['R1' => [
            (string) $s->field('position_part')  => '@part',
            (string) $s->field('position_count') => '1',
            (string) $s->field('position_ref')   => 'R1',
        ]],
    ]],
    ['op' => 'create_record', 'ref' => 'board', 'node' => $s->node('board'), 'values' => [$label => '__clear Platine', (string) $s->field('board_revisions') => ['values' => ['@revision']]]],
    ['op' => 'create_record', 'ref' => 'project', 'node' => $s->node('project'), 'values' => [$label => '__clear Projekt', (string) $s->field('project_boards') => ['values' => ['@board']]]],
]);
[$part, $project] = [$refs['part'], $refs['project']];

// D-1582: as in standin-check, the seeded test stock is pointed at the manufacturing's projects inside the no-write bracket.
$roles = (array) get_option(StockService::OPTION, []);

if ((int) ($roles['nodes']['project'] ?? 0) !== (int) $s->node('project')) {
    $roles['nodes']['project'] = (int) $s->node('project');
    update_option(StockService::OPTION, $roles);
}

$stock = new StockService();
$home  = $stock->structure()->value('location_default');
$box   = (int) ($stock->createPlace('__clear Gebinde', $home, true, $project, true)['refs']['ort'] ?? 0);
$stock->bookInventory([new InventoryRow($part, null, '__clear Teil', '5', null, '')], $today, '__clear Bestand');
$stock = new StockService();
$lot   = (int) ($stock->ledger()->lotsOf($part)[0] ?? 0);
$shelf = (int) array_key_first($stock->ledger()->placesOf($lot));
$pruefe($box > 0 && $shelf > 0 && $shelf !== $box, 'fixture: 5 parts on a shelf, an empty box');

$pruefe(ProductionSettings::fromArray([])->clearOnDelete === false, 'the setting is off by default');

$saved = get_option(SettingsTab::OPTION, null);
$set   = static function (bool $on) use ($saved): void {
    update_option(SettingsTab::OPTION, array_merge(is_array($saved) ? $saved : [], ['clear_on_delete' => $on]), false);
};
$at = static function (int $place) use ($part): float {
    $stock = new StockService();

    return (float) array_sum(array_map(static fn (int $lot): float => (float) ($stock->ledger()->placesOf($lot)[$place] ?? 0.0), $stock->ledger()->lotsOf($part)));
};
$order = static function (string $name) use ($project, $box, $today, $part, $shelf): int {
    $service = new ManufacturingService();
    $id      = $service->create($project, '2', $box, $name);

    if ($service->order($id)->step === 'order_planned') {
        $service->setStep($id, 'order_staging', $today);
    }

    (new ManufacturingService())->bookPick($id, [['thing' => $part, 'from' => $shelf, 'qty' => 2.0]], $today);

    return $id;
};
$delete = static function (int $id): string {
    $service = new ManufacturingService();
    $back    = [];

    return (string) (new ReflectionMethod(OrderActions::class, 'delete'))->invokeArgs(new OrderActions(new OrdersPage($service), $service), [$id, &$back]);
};

// Off: as before 2.0, the parts stay in the box.
$set(false);
$first = $order('__clear Auftrag aus');
$pruefe($at($box) === 2.0 && $at($shelf) === 3.0, 'fixture: the pick moved 2 into the box');
$pruefe($delete($first) === 'deleted', 'off: the order is deleted');
$pruefe($at($box) === 2.0, 'off: the 2 parts stay in the box');

// Back to the shelf by hand, so the second order starts from the same stock.
(new StockService())->bookReturn($box, 0, $today, '__clear zurück');
$pruefe($at($box) === 0.0 && $at($shelf) === 5.0, 'fixture: the box is empty again');

// On: the dialog lists the parts, the delete puts them back first.
$set(true);
$second  = $order('__clear Auftrag an');
$service = new ManufacturingService();
$page    = new OrdersPage($service);
$html    = (string) (new ReflectionMethod(OrdersPage::class, 'deleteDialog'))->invoke($page, $service->order($second), '', true);
$pruefe(str_contains($html, '__clear Teil') && str_contains($html, 'taxmod-mf-put-back'), 'on: the dialog lists the part that goes back');
$pruefe(count($service->openPicks($second)) === 1, 'on: one open pick to put back');
$pruefe($delete($second) === 'deleted', 'on: the order is deleted');
$pruefe($at($box) === 0.0 && $at($shelf) === 5.0, 'on: the 2 parts are back on the shelf, the box is empty');

echo $bad === 0 ? "delete-clears-check: green\n" : "delete-clears-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
