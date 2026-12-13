<?php declare(strict_types=1);
/**
 * D-1763 at the boundary (Prüftor 13.12., PR-9): the counts stored as whole boards become parts once — a position with 3 per
 * board and the old value 2 holds 6 after the migration; a second run writes nothing; one undo of its act plus the option
 * deleted brings back 2.
 *
 *     php scripts/dev/pieces-migration-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller and this module active and a project whose board revision has a position with more than one
 * part per board, and a box — on a test WordPress run scripts/dev/seed-manufacturing.php once first. Uses the modeller's
 * no-write bracket: nothing survives the run.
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
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$service = new ManufacturingService();
$today   = current_time('Y-m-d');
$order   = 0;
$found   = null;

try {
    $projects = array_keys($service->projects());
    $fixture  = (int) (((array) get_option('taxmod_mf_check_fixture', []))['project'] ?? 0);
    $projects = array_values(array_unique(in_array($fixture, $projects, true) ? [$fixture, ...$projects] : $projects));
} catch (\Throwable $e) {
    echo 'pieces-migration-check: übersprungen, kein Fertigungsmodell (' . $e->getMessage() . ")\n";
    exit(0);
}

// An order of a project with a box whose list has a position of more than one part per board, as the page takes it.
foreach ($projects as $project) {
    $box = array_key_first($service->boxesOf($project));

    if ($box === null) {
        continue;
    }

    try {
        $order = $service->create($project, '1', (int) $box, '__pieces-migration');
    } catch (\Throwable) {
        continue;
    }

    $built = $service->order($order);
    $part  = $built->assemblies[0] ?? null;
    $list  = $part === null ? [] : ($service->assignedLists($built, $service->partsLists([$part->revision]))[$part->revision] ?? []);

    foreach ($list as $position) {
        if ((float) $position['count'] >= 2.0 && $position['fitting'] === '') {
            $found = ['part' => $part->id, 'position' => (int) $position['id'], 'count' => (float) $position['count']];
            break 2;
        }
    }
}

if ($found === null) {
    echo "pieces-migration-check: übersprungen, kein Projekt mit Gebinde und einer Position mit mehr als einem Teil je Platine\n";
    exit(0);
}

$fitted = static fn (): float => (new ManufacturingService())->order($order)->assembly($found['part'])->fittedPieces($found['position']);

foreach (['order_staging', 'order_building'] as $step) {
    if ($step === 'order_building' || $service->structure()->hasValue($step)) {
        $service->setStep($order, $step, $today);
    }
}

// The old value as 0.0.225 stored it: 2 boards.
$service->updateAssembly($order, $found['part'], [$found['position'] => 2.0], $service->order($order)->assembly($found['part'])->unused, null, null, null, $today);
$pruefe(abs($fitted() - 2.0) < 1e-9, 'the old value stands: 2');

$before = get_option(ManufacturingService::PIECES_OPTION, '');
delete_option(ManufacturingService::PIECES_OPTION);
$first  = (new ManufacturingService())->migrateFittedToPieces();
$pruefe($first['act'] > 0 && $first['records'] >= 1, 'the migration is one act: ' . $first['act'] . ', ' . $first['records'] . ' records');
$pruefe(abs($fitted() - 2.0 * $found['count']) < 1e-9, sprintf('2 boards × %s per board = %s parts: %s', $found['count'], 2.0 * $found['count'], $fitted()));
$pruefe(get_option(ManufacturingService::PIECES_OPTION, '') === (string) $first['act'], 'the option holds the act');

$second = (new ManufacturingService())->migrateFittedToPieces();
$pruefe($second === ['act' => 0, 'records' => 0], 'a second run writes nothing');
$pruefe(abs($fitted() - 2.0 * $found['count']) < 1e-9, 'the parts stay after the second run');

if ($first['act'] > 0) {
    (new ModelDoor())->undo($first['act']);
    delete_option(ManufacturingService::PIECES_OPTION);
    $pruefe(abs($fitted() - 2.0) < 1e-9, 'undo of the act and the option deleted bring back 2: ' . $fitted());
}

$before === '' ? delete_option(ManufacturingService::PIECES_OPTION) : update_option(ManufacturingService::PIECES_OPTION, $before, false);

echo $bad === 0 ? "pieces-migration-check: green\n" : "pieces-migration-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
