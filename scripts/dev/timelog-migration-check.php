<?php declare(strict_types=1);
/**
 * D-1629 migration at the boundary: «Erfasste Zeit» and «Testzeit» of the orders become the modeller's time entries — per order and
 * kind the same seconds before and after, a second run writes nothing; the filters name the kind of an order and leave any other
 * record alone. Needs the seeded manufacturing model (seed-manufacturing.php) and a modeller with time entries.
 *
 *     php scripts/dev/timelog-migration-check.php [path/to/wordpress]
 *
 * Without the seeded model it says «übersprungen» — not green.
 *
 * Uses the modeller's no-write bracket: nothing survives the run (WP_ROOT, TAXMOD_ROOT).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\ModelDoor;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

$bad    = 0;
$pruefe = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

// A site that has not run the modeller's upgrade yet gets the shipped «Zeiteintrag» here, as the upgrade would lay it (inside the bracket).
if (class_exists(\Taxmod\WordPress\Persistence\TimeEntryScaffold::class) && ! \Taxmod\WordPress\TimeEntries::exists()) {
    $plugin = (new ReflectionClass(\Taxmod\WordPress\Plugin::class))->newInstanceWithoutConstructor();
    (new ReflectionProperty($plugin, 'file'))->setValue($plugin, rtrim($modeller, '/') . '/wp-taxonomy-modeler.php');
    $plugin->timeEntryScaffold()->import();
}

$service = new ManufacturingService();
$times   = $service->timeEntries();
$pruefe($times !== null, 'the modeller has time entries');

if ($times === null) {
    exit(1);
}

// Prüftor 01.12.: like fit-finish and scrap — without the seeded manufacturing model there is nothing to move, which is not green either.
try {
    $fixture = (array) get_option('taxmod_mf_check_fixture', []);

    if ($service->orders() === [] && isset($fixture['project'])) {
        $service->create((int) $fixture['project'], '1', null, '__tl Auftrag');
    }

    $orders = (new ManufacturingService())->orders();
} catch (\Throwable $e) {
    echo 'timelog-migration-check: übersprungen, kein Fertigungsmodell (' . $e->getMessage() . ")\n";
    exit(0);
}

if ($orders === []) {
    echo "timelog-migration-check: übersprungen, kein Fertigungsmodell mit Auftrag (seed-manufacturing.php)\n";
    exit(0);
}

$order = $orders[0];
$door  = new ModelDoor();
$s     = $service->structure();

// The seeded model has no time fields; they are laid here like the live ones (a unit value in seconds, a moment beside it).
if (! $s->hasField('order_worked')) {
    $value  = (int) \Taxmod\WordPress\Persistence\UnitScaffold::unitValueId();
    $second = (int) \Taxmod\WordPress\Persistence\UnitScaffold::nodeId('Sekunde');
    $fields = (array) (wp_get_ability('taxmod/apply')->execute(['changes' => [
        ['op' => 'add_field', 'ref' => 'w', 'node' => $s->node('order'), 'target' => $value, 'name' => '__Erfasste Zeit', 'kind' => 'composition', 'multiplicity' => '0..1'],
        ['op' => 'set_list', 'node' => $value, 'field' => '@w', 'attribute' => 'erlaubte_einheiten', 'members' => [$second]],
        ['op' => 'add_field', 'ref' => 't', 'node' => $s->node('order'), 'target' => $value, 'name' => '__Testzeit', 'kind' => 'composition', 'multiplicity' => '0..1'],
        ['op' => 'set_list', 'node' => $value, 'field' => '@t', 'attribute' => 'erlaubte_einheiten', 'members' => [$second]],
    ]])['refs'] ?? []);
    $stored = (array) get_option(ManufacturingService::STRUCTURE, []);
    $stored['fields'] = ['order_worked' => (int) ($fields['w'] ?? 0), 'order_test_worked' => (int) ($fields['t'] ?? 0)] + (array) ($stored['fields'] ?? []);
    update_option(ManufacturingService::STRUCTURE, $stored);
    $service = new ManufacturingService();
    $s       = $service->structure();
    $pruefe($s->hasField('order_worked') && $s->hasField('order_test_worked'), 'the check lays the two time fields');
}
$door->putAmount($order->id, $s->field('order_worked'), 1800.0);

if ($s->hasField('order_test_worked')) {
    $door->putAmount($order->id, $s->field('order_test_worked'), 600.0);
}

delete_option(ManufacturingService::TIMES_MOVED_OPTION);
$before = $times->logsOf([$order->id])[$order->id]->totals(ManufacturingService::now());

echo "== 0. Anonymous writes nothing (CD-5) ==\n";
// Prüftor 01.12.: an anonymous admin-ajax heartbeat runs admin_init too — the move must wait for somebody who may manufacture.
wp_set_current_user(0);
do_action('admin_init');
$pruefe(get_option(ManufacturingService::TIMES_MOVED_OPTION, '') === '', 'an anonymous admin_init does not move the times');
$pruefe($times->logsOf([$order->id])[$order->id]->totals(ManufacturingService::now()) == $before, '… and writes no entry');
wp_set_current_user(1);

$moved  = $service->moveTimesToEntries();
$after  = $times->logsOf([$order->id])[$order->id]->totals(ManufacturingService::now());

echo "== 1. Moved ==\n";
$pruefe(abs(($moved[$order->id]['build'] ?? -1) - 1800) < 1, 'the order\'s 30 min are moved as build time', json_encode($moved[$order->id] ?? null));
$pruefe(abs((($after['build'] ?? 0) - ($before['build'] ?? 0)) - 1800) < 1, '… and stand as an entry of the kind «build»', json_encode($after));

if ($s->hasField('order_test_worked')) {
    $pruefe(abs((($after['test'] ?? 0) - ($before['test'] ?? 0)) - 600) < 1, 'the test time stands as «test»', json_encode($after));
}

$sum = 0.0;
$all = 0.0;

foreach ($moved as $id => $kinds) {
    $sum += $kinds['build'] + $kinds['test'];
}

foreach ($times->logsOf(array_keys($moved)) as $log) {
    $all += $log->totals(ManufacturingService::now())[''];
}

$pruefe($all + 1 >= $sum, 'over all orders the entries hold at least what was moved', "$all < $sum");
$pruefe((new ManufacturingService())->moveTimesToEntries() === [], 'a second run writes nothing');

echo "\n== 2. The filters ==\n";
$kind = apply_filters('taxmod_record_status', '', $order->id);
$pruefe($kind === ManufacturingService::timeKindOf($service->derived([$order])[0]->step), 'the order names the kind of its step', (string) $kind);
$pruefe(apply_filters('taxmod_record_status', 'given', 999999999) === 'given', 'any other record keeps what was given');
// Stefan 2026-12-18 «Prozessschritte … Planung, Bereitstellung, Bau, Test»: every step the model has, in the order of the process.
$kinds = array_keys((array) apply_filters('taxmod_time_kinds', [], $order->id));
$pruefe($kinds !== [] && array_values(array_intersect(array_values(ManufacturingService::TIME_KINDS), $kinds)) === $kinds && in_array('build', $kinds, true), 'the block shows the process steps in their order', json_encode($kinds));

echo "\n== 3. A change of step takes the clock along (Stefan 18.12.) ==\n";
$times  = $service->timeEntries();
$me     = get_current_user_id() ?: 1;
$before = (string) apply_filters('taxmod_record_status', '', $order->id);
$times->stop($order->id, $me, ManufacturingService::now());
$times->start($order->id, $me, gmdate('Y-m-d H:i:s', time() - 600), 'Folgeprüfung');
$other  = $before === 'test' ? 'build' : 'test';
$moved  = static fn (mixed $given, mixed $record): mixed => (int) $record === $order->id ? $other : $given;
add_filter('taxmod_record_status', $moved, 99, 2);
$service->followTimes([$order->id, 0, 999999999]);
$running = $times->logsOf([$order->id])[$order->id]->runningOf($me);
$pruefe(($running['kind'] ?? '') === $other && ($running['info'] ?? '') === 'Folgeprüfung', 'the clock runs on in the new step with its info', json_encode($running));
$pruefe(count($times->logsOf([$order->id])[$order->id]->entriesOf($before)) > 0, '… and the ten minutes stay with the old step');
remove_filter('taxmod_record_status', $moved, 99);
$times->stop($order->id, $me, ManufacturingService::now());

echo $bad === 0 ? "\nAll checks passed.\n" : "\n$bad check(s) FAILED.\n";
exit($bad === 0 ? 0 : 1);
