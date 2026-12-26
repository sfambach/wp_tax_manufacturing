<?php declare(strict_types=1);
/**
 * Stefan 26.12.2026 (D-1837, card «Behalten, Abgleich jetzt vor 1.0») at the boundary: an order going back from «Bereitstellung» to
 * «Planung» keeps its reservations; a smaller count then gives free only the surplus line, named for the page; «Reservierungen
 * lösen» gives the rest free.
 *
 *     php scripts/dev/keep-reservations-check.php [path/to/wordpress]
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

use TaxmodManufacturing\WordPress\Admin\OrderActions;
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
    echo "keep-reservations-check: übersprungen, das Lager bietet kein Lösen von Reservierungen\n";
    exit(1);
}

// Own fixture: one part, a revision with one position of 1, its board and project.
$refs = taxmod_seed_apply([
    ['op' => 'create_record', 'ref' => 'part', 'node' => $node, 'values' => [$label => '__keep Teil']],
    ['op' => 'create_record', 'ref' => 'revision', 'node' => $s->node('board_revision'), 'values' => [
        $label                                   => '__keep Revision',
        (string) $s->field('revision_positions') => ['R1' => [
            (string) $s->field('position_part')  => '@part',
            (string) $s->field('position_count') => '1',
            (string) $s->field('position_ref')   => 'R1',
        ]],
    ]],
    ['op' => 'create_record', 'ref' => 'board', 'node' => $s->node('board'), 'values' => [$label => '__keep Platine', (string) $s->field('board_revisions') => ['values' => ['@revision']]]],
    ['op' => 'create_record', 'ref' => 'project', 'node' => $s->node('project'), 'values' => [$label => '__keep Projekt', (string) $s->field('project_boards') => ['values' => ['@board']]]],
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
$box   = (int) ($stock->createPlace('__keep Gebinde', $home, true, $project, true)['refs']['ort'] ?? 0);
$stock->bookInventory([new InventoryRow($part, null, '__keep Teil', '5', null, '')], $today, '__keep Bestand');
$stock = new StockService();
$lot   = (int) ($stock->ledger()->lotsOf($part)[0] ?? 0);
$shelf = (int) array_key_first($stock->ledger()->placesOf($lot));
$pruefe($box > 0 && $shelf > 0 && $shelf !== $box, 'fixture: 5 parts on a shelf, an empty box');

$service = new ManufacturingService();
$order   = $service->create($project, '2', $box, '__keep Auftrag');

if ($service->order($order)->step === 'order_planned') {
    $service->setStep($order, 'order_staging', $today);
}

// Two lines of one piece each, reserved where they lie (D-1302).
$service->reserve($order, [['thing' => $part, 'from' => $shelf, 'qty' => 1.0]], $today, false);
$service = new ManufacturingService();
$service->reserve($order, [['thing' => $part, 'from' => $shelf, 'qty' => 1.0]], $today, false);
$service = new ManufacturingService();
$pruefe(count($service->reservationRows($order)) === 2, 'fixture: two reservation lines in «Bereitstellung»');

$actions = new OrderActions(new OrdersPage($service), $service);
$back    = ['tab' => 'order_staging'];
(new ReflectionMethod(OrderActions::class, 'stepBack'))->invokeArgs($actions, [$order, &$back]);
$service = new ManufacturingService();
$pruefe($service->order($order)->step === 'order_planned', 'the order is back in «Planung»');
$pruefe(count($service->reservationRows($order)) === 2, 'back in «Planung» both reservations stay');
$pruefe(($service->reservationCounts([$order])[$order] ?? 0) === 2, 'the list counts «2 reserviert»');

// A smaller count: one piece is needed, one line is surplus and goes — named for the page.
$before = $service->order($order);
$service->setHead($order, '1', null);
$service = new ManufacturingService();
$actions = new OrderActions(new OrdersPage($service), $service);
$back    = [];
(new ReflectionMethod(OrderActions::class, 'releaseUnfitting'))->invokeArgs($actions, [$order, $before, &$back]);
$service = new ManufacturingService();
$pruefe(($back['unfit'] ?? 0) === 1, 'the smaller count releases one line and says so: ' . (string) ($back['unfit'] ?? 0));
$pruefe(count($service->reservationRows($order)) === 1, 'the line still needed stays');
$pruefe(\TaxmodManufacturing\WordPress\Admin\ReleasedNote::take() !== [], 'what went is named for the page');

// A 💾 that changes nothing that is built reads and releases nothing.
$before = $service->order($order);
$back   = [];
(new ReflectionMethod(OrderActions::class, 'releaseUnfitting'))->invokeArgs(new OrderActions(new OrdersPage($service), $service), [$order, $before, &$back]);
$pruefe(! isset($back['unfit']), 'an unchanged order releases nothing');

// «Reservierungen lösen»: the rest given free.
$back    = [];
$message = (new ReflectionMethod(OrderActions::class, 'releaseAll'))->invokeArgs(new OrderActions(new OrdersPage($service), $service), [$order, &$back]);
$service = new ManufacturingService();
$pruefe($message === 'released_all', 'the answer says the reservations are released');
$pruefe($service->reservationRows($order) === [], '«Reservierungen lösen» gives every reservation free');

echo $bad === 0 ? "keep-reservations-check: green\n" : "keep-reservations-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
