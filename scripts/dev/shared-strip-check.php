<?php declare(strict_types=1);
/**
 * Stefan 02.01.2027 (CPLD-Zusatzplatine: J2 2×10 + J3 2×5 from one 2×40 showed «fehlt 2») at the boundary: pieces cut from
 * one strip share whole strips — J2 holds the one strip, J3 takes none and is neither missing nor blocking; reserving the one
 * strip covers both; finishing takes one whole strip; with J2 left out J3 takes a strip of its own (Prüftor 02.01.2027).
 *
 *     php scripts/dev/shared-strip-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller, the stock module and this module active with their seeded models (seed-stock.php,
 * seed-manufacturing.php). Adds its own strip fields, material, revision, project, box and stock, all inside the modeller's
 * no-write bracket.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/lib/seed-model.php';

use TaxmodManufacturing\Core\Assembly;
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
$posNode = $door->targetOf($s->field('revision_positions'));
$money   = (int) $st->node('money');
$amount  = (int) $st->field('money_amount');
$field   = static fn (string $ref, int|string $on, string $name, int|string $target, string $kind, string $mult): array
    => ['op' => 'add_field', 'ref' => $ref, 'node' => $on, 'name' => $name, 'target' => $target, 'kind' => $kind, 'multiplicity' => $mult];

// Own strip fields: poles and rows at the material, poles per piece at the position, all amounts (unit values).
$f = taxmod_seed_apply([
    $field('pole', $node, '__SS Polzahl', $money, 'composition', '0..1'),
    $field('reihen', $node, '__SS Reihen', $money, 'composition', '0..1'),
    $field('stueck', $posNode, '__SS Polzahl je Stück', $money, 'composition', '0..1'),
]);

$mf           = (array) get_option(ManufacturingService::STRUCTURE, []);
$mf['fields'] = ['part_poles' => $f['pole'], 'part_rows' => $f['reihen'], 'position_poles' => $f['stueck'], 'unit_amount' => $amount] + (array) ($mf['fields'] ?? []);
update_option(ManufacturingService::STRUCTURE, $mf);

$teil = static fn (string $n): array => ['neu' => [(string) $amount => $n]];
$pos  = static fn (string $ref, string $pins): array => [
    (string) $s->field('position_part')  => '@leiste',
    (string) $s->field('position_count') => '1',
    (string) $s->field('position_ref')   => $ref,
    (string) $f['stueck']                => $teil($pins),
];
$refs = taxmod_seed_apply([
    ['op' => 'create_record', 'ref' => 'leiste', 'node' => $node, 'values' => [
        $label => '__SS Stiftleiste 2×40 gerade', (string) $f['pole'] => $teil('80'), (string) $f['reihen'] => $teil('2'),
    ]],
    ['op' => 'create_record', 'ref' => 'revision', 'node' => $s->node('board_revision'), 'values' => [
        $label                                   => '__SS Revision',
        (string) $s->field('revision_positions') => ['J2' => $pos('J2', '20'), 'J3' => $pos('J3', '10')],
    ]],
    ['op' => 'create_record', 'ref' => 'board', 'node' => $s->node('board'), 'values' => [$label => '__SS Platine', (string) $s->field('board_revisions') => ['values' => ['@revision']]]],
    ['op' => 'create_record', 'ref' => 'project', 'node' => $s->node('project'), 'values' => [$label => '__SS Projekt', (string) $s->field('project_boards') => ['values' => ['@board']]]],
]);
[$leiste, $revision, $project] = [$refs['leiste'], $refs['revision'], $refs['project']];

$service = new ManufacturingService();
$list    = $service->partsLists([$revision])[$revision] ?? [];
$byRef   = array_column($list, null, 'ref');
$j2      = (int) ($byRef['J2']['id'] ?? 0);
$j3      = (int) ($byRef['J3']['id'] ?? 0);
$pruefe($j2 > 0 && $j3 > 0, 'fixture: J2 and J3 in the parts list');
$pruefe((float) ($byRef['J2']['count'] ?? -1) === 1.0 && (float) ($byRef['J3']['count'] ?? -1) === 0.0, 'J2 holds the one 2×40, J3 takes none (whole strips only)');
$pruefe((int) ($byRef['J3']['cut_in'] ?? 0) === $j2 && (int) ($byRef['J3']['cut'] ?? 0) === 10, 'J3 is cut from the strip of J2, 10 pins');

// Two whole strips in the stock outside the box; the box holds nothing yet.
$stock = new StockService();
$home  = (int) $stock->structure()->value('location_default');
$box   = (int) ($stock->createPlace('__SS Gebinde', $home, true, $project, true)['refs']['ort'] ?? 0);
$stock->bookInventory([new InventoryRow($leiste, null, '__SS Stiftleiste 2×40 gerade', '2', null, '')], $today, '__SS Bestand');

$service = new ManufacturingService();
$order   = $service->create($project, '1', $box, '__SS Auftrag');

if ($service->structure()->hasValue('order_staging') && $service->order($order)->step === 'order_planned') {
    $service->setStep($order, 'order_staging', $today);
}

$service  = new ManufacturingService();
$built    = $service->order($order);
$part     = $built->assemblies[0];
$missing  = static fn (array $rows): float => array_sum(array_column(array_filter($rows, static fn (array $r): bool => $r['position'] > 0), 'missing'));
$before   = Demand::of($built->assemblies, $service->assignedLists($built, $service->partsLists([$revision])), $built->count, $service->available($built))[$part->id] ?? [];
$pruefe($missing($before) === 1.0, 'one strip is missing, not two: ' . $missing($before));

try {
    $service->reserve($order, [['thing' => $leiste, 'from' => $home, 'qty' => 1.0, 'position' => $j2]], $today);
    $pruefe(true, 'one whole strip reserved for J2');
} catch (\Throwable $e) {
    $pruefe(false, 'reserving one strip refused: ' . $e->getMessage());
}

$service = new ManufacturingService();
$built   = $service->order($order);
$after   = Demand::of($built->assemblies, $service->assignedLists($built, $service->partsLists([$revision])), $built->count, $service->available($built))[$part->id] ?? [];
$byPos   = array_column($after, null, 'position');
$pruefe($missing($after) === 0.0, 'the one strip covers J2 and J3');
$pruefe(($byPos[$j3]['missing'] ?? 1.0) === 0.0 && ($byPos[$j3]['needed'] ?? 1.0) === 0.0, 'J3 is neither missing nor needed on its own');

// A seed without the stock's position field keeps the line without position (see round-check.php): count both kinds.
$held = array_sum(array_map(static fn (array $l): float => $l['quantity'], array_merge(...array_values($service->assignments([$order])[$order] ?? []) ?: [[]])))
    + array_sum(array_map(static fn (array $l): float => $l['quantity'], $service->looseReservations($order)[$leiste] ?? []));
$pruefe($held === 1.0, 'the reservation is one whole strip: ' . $held);

// Finishing takes one whole strip, nothing for J3.
$lists = $service->assignedLists($built, $service->partsLists([$revision]))[$revision] ?? [];
$take  = Demand::finished($part, 1, \TaxmodManufacturing\Core\StripCuts::forBuild($lists, []), []);
$pruefe(($take[$leiste] ?? 0.0) === 1.0, 'finishing one board takes one whole strip');

// Fitted J2 fits the board; J3 does not block «Fertig ≤ voll bestückt».
$fitted = new Assembly($part->id, $revision, [$j2 => ['part' => 0, 'pieces' => 1.0]], []);
$rows   = Demand::of([$fitted], [$revision => $lists], 1, [])[$part->id] ?? [];
$pruefe(Demand::boardsFitted($rows) === 1, 'with J2 fitted the board counts as fitted');

// J2 left out: J3 takes a strip of its own, and finishing takes it.
$alone = Demand::of([new Assembly($part->id, $revision, [], [$j2])], [$revision => $lists], 1, [])[$part->id] ?? [];
$byPos = array_column($alone, null, 'position');
$pruefe(($byPos[$j3]['needed'] ?? 0.0) === 1.0, 'with J2 left out J3 needs a whole strip of its own');
$take  = Demand::finished(new Assembly($part->id, $revision, [], [$j2]), 1, \TaxmodManufacturing\Core\StripCuts::forBuild($lists, [$j2]), [$j2]);
$pruefe(($take[$leiste] ?? 0.0) === 1.0, 'and finishing takes that one whole strip');

echo $bad === 0 ? "shared-strip-check: green\n" : "shared-strip-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
