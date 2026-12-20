<?php declare(strict_types=1);
/**
 * D-1763 at the boundary (Prüftor 13.12., PR-9): the counts stored as whole boards become parts once — a position with 3 per
 * board and the old value 2 holds 6 after the migration; a second run writes nothing; one undo of its act plus the option
 * deleted brings back 2.
 *
 *     php scripts/dev/pieces-migration-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller and this module active on a local test WordPress, an empty one too: inside the modeller's
 * no-write bracket it seeds the model and its own check project (lib/seed.php — R2 with 2 parts per board) and writes an
 * order with the old value straight through the model. Nothing survives the run.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/lib/seed.php';

use Taxmod\WordPress\ModelDoor;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

// Live 20.12.: with «Planung überspringen» an order needs a box at create; this check makes orders without one in «Planung».
update_option(\TaxmodManufacturing\WordPress\Admin\SettingsTab::OPTION, ['skip_planning' => false] + (array) get_option(\TaxmodManufacturing\WordPress\Admin\SettingsTab::OPTION, []), false);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

// Its own data (Prüftor 13.12.: a check that only skips is no guard): the model and a fresh check project, in the bracket.
taxmod_seed_guard();

// A site with the model already (the Grenzlauf DB) keeps it: the seed refuses to offer other roles, the model stays as it is.
try {
    taxmod_mf_seed_model();
} catch (SeedRefused $e) {
    echo '  ..   model kept: ' . strtok($e->getMessage(), ';') . "\n";
}

$kept = [];
taxmod_mf_seed_project($kept);

$service = new ManufacturingService();
$today   = current_time('Y-m-d');
$order   = $service->create((int) $kept['project'], '1', null, '__pieces-migration');
$built   = $service->order($order);
$part    = $built->assemblies[0];
$list    = $service->assignedLists($built, $service->partsLists([$part->revision]))[$part->revision] ?? [];
$found   = null;

foreach ($list as $position) {
    if ((float) $position['count'] >= 2.0) {
        $found = ['part' => $part->id, 'position' => (int) $position['id'], 'count' => (float) $position['count']];
        break;
    }
}

$pruefe($found !== null, 'the check project has a position with more than one part per board');

if ($found === null) {
    echo "pieces-migration-check: 1 failed\n";
    exit(1);
}

$fitted = static fn (): float => (new ManufacturingService())->order($order)->assembly($found['part'])->fittedPieces($found['position']);

// The old value as 0.0.225 stored it: 2 boards — written straight through the model, as the old code did.
(new ModelDoor())->write((new \TaxmodManufacturing\Core\OrderChanges($service->structure()))->updateAssembly($built, $part->id, [$found['position'] => 2.0], [], array_column($list, 'id'), [], null, null, null, $today, [$found['position'] => $found['count']]));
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
