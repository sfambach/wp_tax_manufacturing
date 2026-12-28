<?php declare(strict_types=1);
/**
 * Stefan 28.12.2026 (Auftrag 147524): a position unticked in «Planung» is saved by the head's 💾, then «Bereitstellung» needs
 * nothing of it and calls nothing missing, and back in «Planung» it stays unticked. The exact case: untick → 💾 → «In
 * Bereitstellung →» → «← In Planung». The form carries the left-out field the page script writes (`left_out`), so the 💾 wakes.
 *
 *     php scripts/dev/planning-left-out-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller, the stock module and this module active with their seeded models. Writes inside the modeller's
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

use TaxmodManufacturing\WordPress\Admin\OrderActions;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\ManufacturingService;
use TaxmodManufacturing\WordPress\OrderAbility;

wp_set_current_user(1);
update_option(\TaxmodManufacturing\WordPress\Admin\SettingsTab::OPTION, ['skip_planning' => false] + (array) get_option(\TaxmodManufacturing\WordPress\Admin\SettingsTab::OPTION, []), false);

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
$line    = static fn (string $ref, string $count): array => [
    (string) $s->field('position_part')  => '@' . strtolower($ref),
    (string) $s->field('position_count') => $count,
    (string) $s->field('position_ref')   => $ref,
];

// As 147524: U1 Buchsenleiste (4) and U1 D1 mini (1) are left out, U2 is built; nothing of them lies in stock.
$refs = taxmod_seed_apply([
    ['op' => 'create_record', 'ref' => 'u1', 'node' => $node, 'values' => [$label => '__links Buchsenleiste 1×10']],
    ['op' => 'create_record', 'ref' => 'u1b', 'node' => $node, 'values' => [$label => '__links D1 mini ESP32']],
    ['op' => 'create_record', 'ref' => 'u2', 'node' => $node, 'values' => [$label => '__links ESP32-WROOM']],
    ['op' => 'create_record', 'ref' => 'revision', 'node' => $s->node('board_revision'), 'values' => [
        $label                                   => '__links Revision',
        (string) $s->field('revision_positions') => ['U1' => $line('U1', '4'), 'U1B' => $line('U1B', '1'), 'U2' => $line('U2', '1')],
    ]],
    ['op' => 'create_record', 'ref' => 'board', 'node' => $s->node('board'), 'values' => [$label => '__links Platine', (string) $s->field('board_revisions') => ['values' => ['@revision']]]],
    ['op' => 'create_record', 'ref' => 'project', 'node' => $s->node('project'), 'values' => [$label => '__links Projekt', (string) $s->field('project_boards') => ['values' => ['@board']]]],
]);

$service  = new ManufacturingService();
$order    = $service->create($refs['project'], '1', null, '__links Auftrag');
$built    = $service->order($order);
$assembly = $built->assemblies[0];
[$lists]  = (new OrdersPage($service))->context([$built]);
$byThing  = array_column($lists[$assembly->revision] ?? [], 'id', 'thing');
[$pU1, $pU1b, $pU2] = [(int) ($byThing[$refs['u1']] ?? 0), (int) ($byThing[$refs['u1b']] ?? 0), (int) ($byThing[$refs['u2']] ?? 0)];
$pruefe($built->step === 'order_planned' && $pU1 > 0 && $pU1b > 0 && $pU2 > 0, 'fixture: an order in «Planung» with U1, U1 and U2');

// The page draws the left-out field beside the ticks, outside the check column.
$demand = \TaxmodManufacturing\Core\Demand::of($built->assemblies, $service->assignedLists($built, $lists), $built->count, []);
$html   = (string) (new ReflectionMethod(OrdersPage::class, 'optionsForm'))->invoke(new OrdersPage($service), $built, [], $demand)[0];
$pruefe(str_contains($html, 'name="left_out[' . $assembly->id . ']"') && str_contains($html, 'data-taxmod-mf-left-out="' . $assembly->id . '"'), 'the positions list carries the left-out field the 💾 watches');

// Untick both U1, 💾 (the head form sends optional[], build[] and the left-out field).
$_POST = ['optional' => [$assembly->id => [$pU1, $pU1b, $pU2]], 'build' => [$assembly->id => [$pU2]], 'left_out' => [$assembly->id => $pU1 . ',' . $pU1b]];
(new ReflectionMethod(OrderActions::class, 'saveOptions'))->invoke(new OrderActions(new OrdersPage($service), $service), $order, $today);
$_POST   = [];
$service = new ManufacturingService();
$unused  = $service->order($order)->assembly($assembly->id)->unused;
sort($unused);
$want = [$pU1, $pU1b];
sort($want);
$pruefe($unused === $want, 'the 💾 stores both U1 as left out');

$missing = static function (int $order): array {
    $read = (new ReflectionMethod(OrderAbility::class, 'read'))->invoke(new OrderAbility(), $order);

    return array_map('intval', array_column((array) ($read['missing'] ?? []), 'position'));
};

// «In Bereitstellung →»
(new ManufacturingService())->setStep($order, 'order_staging', $today);
$service = new ManufacturingService();
$short   = $missing($order);
$pruefe($service->order($order)->step === 'order_staging', 'the order is in «Bereitstellung»');
$pruefe(! in_array($pU1, $short, true) && ! in_array($pU1b, $short, true), '«Bereitstellung» calls neither U1 missing');
$pruefe(in_array($pU2, $short, true), 'U2, still built, is missing (nothing in stock)');

// «← In Planung»
$service->stepBack($order);
$service = new ManufacturingService();
$back    = $service->order($order);
$still   = $back->assembly($assembly->id)->unused;
sort($still);
$pruefe($back->step === 'order_planned' && $still === $want, 'back in «Planung» both U1 stay left out');

// And ticked again: the 💾 takes them back in.
$_POST = ['optional' => [$assembly->id => [$pU1, $pU1b, $pU2]], 'build' => [$assembly->id => [$pU1, $pU1b, $pU2]], 'left_out' => [$assembly->id => '']];
(new ReflectionMethod(OrderActions::class, 'saveOptions'))->invoke(new OrderActions(new OrdersPage($service), $service), $order, $today);
$_POST = [];
$pruefe((new ManufacturingService())->order($order)->assembly($assembly->id)->unused === [], 'ticked again, the 💾 takes both back (undoable)');

echo $bad === 0 ? "planning-left-out-check: green\n" : "planning-left-out-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
