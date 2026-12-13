<?php declare(strict_types=1);
/**
 * E40 (e2e 12.12.) at the boundary: «Rundkontakt statt eckig» for a plain 2×6 strip with only a longer round 2×20 in stock
 * reserves ⌈missing ÷ pieces per strip⌉ whole round strips for the position — no «bitte im Lager zerlegen» — and the
 * position then misses nothing (D-1535 P4, D-1724).
 *
 *     php scripts/dev/round-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller, the stock module and this module active with their seeded models (seed-stock.php,
 * seed-manufacturing.php). Assumes no strip kinds of the seed: it adds its own strip fields, contact kind, materials,
 * revision, project, box and stock, all inside the modeller's no-write bracket.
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
$st      = (new StockService())->structure();
$today   = current_time('Y-m-d');
$label   = (string) $s->field('label');
$door    = new \Taxmod\WordPress\ModelDoor();
$node    = $door->targetOf($s->field('position_part'));
$money   = (int) $st->node('money');
$amount  = (int) $st->field('money_amount');
$field   = static fn (string $ref, int|string $on, string $name, int|string $target, string $kind, string $mult): array
    => ['op' => 'add_field', 'ref' => $ref, 'node' => $on, 'name' => $name, 'target' => $target, 'kind' => $kind, 'multiplicity' => $mult];

// Own strip fields on the materials' node: poles, rows and pitch as amounts (unit values), orientation, «Kontaktart».
$f = taxmod_seed_apply([
    ['op' => 'create_node', 'ref' => 'kontakt', 'name' => '__E40 Kontaktart', 'parent' => $door->constantsRoot()],
    // A constant carries no «Bezeichnung» of the model branch (Prüftor 12.12.): the record alone is the kind, found by its id.
    ['op' => 'create_record', 'ref' => 'rund', 'node' => '@kontakt'],
    $field('pole', $node, '__E40 Polzahl', $money, 'composition', '0..1'),
    $field('reihen', $node, '__E40 Reihen', $money, 'composition', '0..1'),
    $field('raster', $node, '__E40 Raster', $money, 'composition', '0..1'),
    $field('lage', $node, '__E40 Ausrichtung', taxmod_seed_type('TextType'), 'composition', '0..1'),
    $field('art', $node, '__E40 Kontaktart', '@kontakt', 'aggregation', '0..1'),
]);

// The roles go in by key, over whatever the seeded structures name (inside the bracket, rolled back).
$roles = (array) get_option(StockService::OPTION, []);
$roles['nodes']['project'] = (int) $s->node('project');
$roles['fields']           = ['connector_poles' => $f['pole'], 'connector_rows' => $f['reihen'], 'connector_pitch' => $f['raster'],
    'connector_orientation' => $f['lage'], 'connector_contact' => $f['art']] + (array) ($roles['fields'] ?? []);
$roles['values']           = ['contact_round' => $f['rund']] + (array) ($roles['values'] ?? []);
update_option(StockService::OPTION, $roles);

if (! (new StockService())->structure()->hasField('line_position')) {
    $added = taxmod_seed_apply([$field('pos', (int) (new StockService())->structure()->node('line'), '__E40 Stücklistenposition', taxmod_seed_type('IntType'), 'composition', '0..1')]);
    $roles = (array) get_option(StockService::OPTION, []);
    $roles['fields']['line_position'] = (int) ($added['pos'] ?? 0);
    update_option(StockService::OPTION, $roles);
}

$mf           = (array) get_option(ManufacturingService::STRUCTURE, []);
$mf['fields'] = ['part_poles' => $f['pole'], 'part_rows' => $f['reihen'], 'unit_amount' => $amount] + (array) ($mf['fields'] ?? []);
update_option(ManufacturingService::STRUCTURE, $mf);

$teil = static fn (string $n): array => ['neu' => [(string) $amount => $n]];
$refs = taxmod_seed_apply([
    ['op' => 'create_record', 'ref' => 'eckig', 'node' => $node, 'values' => [
        $label => '__E40 Leiste 2×6 eckig', (string) $f['pole'] => $teil('12'), (string) $f['reihen'] => $teil('2'), (string) $f['raster'] => $teil('2.54'),
        (string) $f['lage'] => 'gerade',
    ]],
    ['op' => 'create_record', 'ref' => 'lang', 'node' => $node, 'values' => [
        $label => '__E40 Leiste 2×20 rund', (string) $f['pole'] => $teil('40'), (string) $f['reihen'] => $teil('2'), (string) $f['raster'] => $teil('2.54'),
        (string) $f['lage'] => 'gerade', (string) $f['art'] => (string) $f['rund'],
    ]],
    ['op' => 'create_record', 'ref' => 'revision', 'node' => $s->node('board_revision'), 'values' => [
        $label                                   => '__E40 Revision',
        (string) $s->field('revision_positions') => ['J1' => [
            (string) $s->field('position_part')  => '@eckig',
            (string) $s->field('position_count') => '4',
            (string) $s->field('position_ref')   => 'J1',
        ]],
    ]],
    ['op' => 'create_record', 'ref' => 'board', 'node' => $s->node('board'), 'values' => [$label => '__E40 Platine', (string) $s->field('board_revisions') => ['values' => ['@revision']]]],
    ['op' => 'create_record', 'ref' => 'project', 'node' => $s->node('project'), 'values' => [$label => '__E40 Projekt', (string) $s->field('project_boards') => ['values' => ['@board']]]],
]);
[$eckig, $lang, $revision, $project] = [$refs['eckig'], $refs['lang'], $refs['revision'], $refs['project']];

// Two round strips in the stock outside the box (the box holds nothing yet); no plain one anywhere.
$stock = new StockService();
$home  = $stock->structure()->value('location_default');
$box   = (int) ($stock->createPlace('__E40 Gebinde', $home, true, $project, true)['refs']['ort'] ?? 0);
$stock->bookInventory([new InventoryRow($lang, null, '__E40 Leiste 2×20 rund', '2', null, '')], $today, '__E40 Bestand');

$service = new ManufacturingService();
$order   = $service->create($project, '1', $box, '__E40 Auftrag');

if ($service->structure()->hasValue('order_staging') && $service->order($order)->step === 'order_planned') {
    $service->setStep($order, 'order_staging', $today);
}

$service  = new ManufacturingService();
$position = (int) ($service->partsLists([$revision])[$revision][0]['id'] ?? 0);
$pruefe($position > 0 && $box > 0 && $service->roundCounterparts([$eckig]) === [$eckig => $lang], 'fixture: the 2×20 round strip is the plain 2×6\'s counterpart');

$built  = $service->order($order);
$before = Demand::of($built->assemblies, $service->assignedLists($built, $service->partsLists([$revision])), $built->count, $service->available($built));
$pruefe(($before[$built->assemblies[0]->id][0]['missing'] ?? 0.0) === 4.0, 'without the round strips 4 pieces of 2×6 are missing');

// «Rundkontakt statt eckig»: was «Aus dieser Leiste kann hier nicht abgelängt werden: bitte im Lager zerlegen.»
try {
    $count = $service->reserveRound($order, [$position => ['thing' => $eckig, 'quantity' => 4.0]], $today);
    $pruefe($count === 1, 'E40: «Rundkontakt statt eckig» reserves for the position, no «bitte im Lager zerlegen»');
} catch (\Throwable $e) {
    $pruefe(false, 'E40: «Rundkontakt statt eckig» refused: ' . $e->getMessage());
}

$service  = new ManufacturingService();
$assigned = $service->assignments([$order])[$order][$position] ?? [];
$pruefe(count($assigned) === 1 && $assigned[0]['thing'] === $lang && $assigned[0]['quantity'] === 2.0, 'two whole 2×20 round strips are reserved: ⌈4 ÷ 3 pieces per strip⌉');

$built = $service->order($order);
$after = Demand::of($built->assemblies, $service->assignedLists($built, $service->partsLists([$revision])), $built->count, $service->available($built));
$pruefe(($after[$built->assemblies[0]->id][0]['missing'] ?? 1.0) === 0.0, 'the position misses nothing: two round strips give 6 pieces of 2×6');

echo $bad === 0 ? "round-check: green\n" : "round-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
