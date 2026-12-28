<?php declare(strict_types=1);
/**
 * E43 (e2e 12.12., ATF16V8B) at the boundary: a position of 2 with 1 original in the order's box and 1 stand-in of the same
 * group assigned to it («Als Ersatz zuweisen») is covered — nothing missing, the stand-in mixed in (D-1737).
 *
 *     php scripts/dev/standin-check.php [path/to/wordpress]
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

use TaxmodManufacturing\Core\Demand;
use TaxmodManufacturing\Core\Staging;
use TaxmodManufacturing\WordPress\Admin\StagingSection;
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

// Own fixture: an original and a stand-in in one group, a revision with one position of 2, its board and project.
$refs = taxmod_seed_apply([
    ['op' => 'create_record', 'ref' => 'orig', 'node' => $node, 'values' => [$label => '__E43 Original']],
    ['op' => 'create_record', 'ref' => 'alt', 'node' => $node, 'values' => [$label => '__E43 Ersatz']],
    ['op' => 'create_record', 'ref' => 'revision', 'node' => $s->node('board_revision'), 'values' => [
        $label                                   => '__E43 Revision',
        (string) $s->field('revision_positions') => ['U1' => [
            (string) $s->field('position_part')  => '@orig',
            (string) $s->field('position_count') => '2',
            (string) $s->field('position_ref')   => 'U1',
        ]],
    ]],
    ['op' => 'create_record', 'ref' => 'board', 'node' => $s->node('board'), 'values' => [$label => '__E43 Platine', (string) $s->field('board_revisions') => ['values' => ['@revision']]]],
    ['op' => 'create_record', 'ref' => 'project', 'node' => $s->node('project'), 'values' => [$label => '__E43 Projekt', (string) $s->field('project_boards') => ['values' => ['@board']]]],
]);
[$orig, $alt, $revision, $project] = [$refs['orig'], $refs['alt'], $refs['revision'], $refs['project']];

// D-1582: the stock gives from a project box only to an order of a project it knows. A seeded test stock names no node
// «project» (optional there, Prüftor 12.12.), so it is pointed at the manufacturing's projects, inside the no-write bracket.
$roles = (array) get_option(StockService::OPTION, []);

if ((int) ($roles['nodes']['project'] ?? 0) !== (int) $s->node('project')) {
    $roles['nodes']['project'] = (int) $s->node('project');
    update_option(StockService::OPTION, $roles);
}

// D-1387: a reservation names its position in the field «line_position»; the seeded test stock has none (live has it), so
// without it every assignment came back without its position. Added on the line node, inside the no-write bracket.
$lineNode = (int) (new StockService())->structure()->node('line');

if (! (new StockService())->structure()->hasField('line_position')) {
    $added = taxmod_seed_apply([['op' => 'add_field', 'ref' => 'pos', 'node' => $lineNode, 'name' => '__E43 Stücklistenposition', 'target' => taxmod_seed_type('IntType'), 'kind' => 'composition', 'multiplicity' => '0..1']]);
    $roles = (array) get_option(StockService::OPTION, []);
    $roles['fields']['line_position'] = (int) ($added['pos'] ?? 0);
    update_option(StockService::OPTION, $roles);
}

$stock = new StockService();
$pruefe($stock->structure()->hasNode('project') && $stock->structure()->node('project') === (int) $s->node('project'), 'fixture: the stock reads the manufacturing\'s projects');
$pruefe($stock->structure()->hasField('line_position'), 'fixture: the stock keeps a reservation\'s position');
$home  = $stock->structure()->value('location_default');
$box   = (int) ($stock->createPlace('__E43 Gebinde', $home, true, $project, true)['refs']['ort'] ?? 0);
$stock->bookInventory([new InventoryRow($orig, null, '__E43 Original', '1', null, ''), new InventoryRow($alt, null, '__E43 Ersatz', '1', null, '')], $today, '__E43 Bestand');

foreach ([$orig, $alt] as $thing) {
    $stock = new StockService();
    $lot   = (int) ($stock->ledger()->lotsOf($thing)[0] ?? 0);
    $stock->moveLot($lot, (int) array_key_first($stock->ledger()->placesOf($lot)), $box, '1', $today, '__E43 ins Gebinde');
}

$service = new ManufacturingService();
$order   = $service->create($project, '1', $box, '__E43 Auftrag');

if ($service->structure()->hasValue('order_staging') && $service->order($order)->step === 'order_planned') {
    $service->setStep($order, 'order_staging', $today);
}

$position = (int) ($service->partsLists([$revision])[$revision][0]['id'] ?? 0);
$pruefe($position > 0 && $box > 0, 'fixture: one position of 2 and the box with 1 original and 1 stand-in');

$built  = $service->order($order);
$before = Demand::of($built->assemblies, $service->assignedLists($built, $service->partsLists([$revision])), $built->count, $service->available($built));
$pruefe(($before[$built->assemblies[0]->id][0]['missing'] ?? 0.0) === 1.0, 'without the stand-in 1 is missing');

// Prüftor 28.12. (Earth 20261228-194913-s3): the row says yellow «fehlt 1 · Ersatz möglich» and the head does not count it
// as missing while the stand-in lies ready; green only once it is assigned.
// The seeded catalog node has no key fields, so the model finds no stand-in by key values; the section is told the stand-in
// as the position's alternative (D-1737) only for its offer. The demand stays the position's own, as a same-node stand-in
// found by key values leaves it.
$staging = static function (ManufacturingService $service, int $order, int $revision, int $alt): array {
    $built   = $service->order($order);
    $plain   = $service->partsLists([$revision]);
    $share   = $service->presentIn($built->box);
    $held    = $service->reservationRows($order);
    $demand  = Demand::of($built->assemblies, $service->assignedLists($built, $plain, $service->assignments([$order])[$order] ?? []), $built->count, Staging::available($share, $held, $built->box));
    $plain[$revision][0]['alternatives'] = [$alt];
    $section = new StagingSection($service, 'taxmod_mf_nonce', 'taxmod_mf_action', 'staging');
    $html    = $section->render($built, $demand, $plain, $share, $held, $service->labelsOf([$revision]));

    return [$html, $section->standInPossible(), Staging::missingSplit($demand, $section->standInPossible())];
};
[$html, $possible, $split] = $staging($service, $order, $revision, $alt);

if (! isset($possible[$orig])) {
    $built = $service->order($order);
    echo '  info html=' . strlen($html) . ' step=' . $built->step . ' canReserve=' . (int) $service->canReserve() . ' box=' . wp_json_encode($service->presentIn($built->box))
        . ' subs=' . wp_json_encode($service->substitutesInBox([$orig => 1.0], [$orig], $built->box, [$orig => [$alt]])) . ' split=' . wp_json_encode($split) . "\n";
}
$pruefe(isset($possible[$orig]), 'the original with its stand-in in the box counts as «Ersatz möglich»');
$pruefe(str_contains($html, 'taxmod-mf-status-maybe'), 'the row is yellow «fehlt · Ersatz möglich»');
$pruefe($split === [0, 1], 'the head counts it apart: 0 missing, 1 with replacement possible');

// «Als Ersatz zuweisen»: the stand-in reserved for the position.
$service->reserve($order, [['thing' => $alt, 'from' => $box, 'qty' => 1.0, 'position' => $position]], $today);

$service = new ManufacturingService();
$built   = $service->order($order);
$after   = Demand::of($built->assemblies, $service->assignedLists($built, $service->partsLists([$revision])), $built->count, $service->available($built));
$row     = $after[$built->assemblies[0]->id][0] ?? [];
$pruefe(($service->assignments([$order])[$order][$position][0]['thing'] ?? 0) === $alt, 'the reservation names the position with the stand-in');
$pruefe(($row['thing'] ?? 0) === $orig, 'the original stays the position\'s own material');
$pruefe(($row['missing'] ?? 1.0) === 0.0, 'E43: original in the box + stand-in assigned cover the position, nothing missing');
$pruefe(($row['mixed'] ?? []) === [$alt => 1.0], 'the stand-in is mixed in with its one piece');

[$html, $possible, $split] = $staging($service, $order, $revision, $alt);
$pruefe($possible === [] && ! str_contains($html, 'taxmod-mf-status-maybe'), 'assigned: no longer yellow');
$pruefe($split === [0, 0], 'assigned: nothing missing, nothing «Ersatz möglich»');

echo $bad === 0 ? "standin-check: green\n" : "standin-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
