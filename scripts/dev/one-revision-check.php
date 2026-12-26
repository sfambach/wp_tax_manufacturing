<?php declare(strict_types=1);
/**
 * Stefan 26.12.2026: «wir produzieren kein Projekt, sondern eine Revision» — a new order chooses one revision, its project follows
 * from the revision and is only shown, and its name is the revision's, not the project's. More than one revision is refused.
 *
 *     php scripts/dev/one-revision-check.php [path/to/wordpress]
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

use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

// The check makes orders without a box: with «Planung überspringen» on, create() would want one.
update_option(\TaxmodManufacturing\WordPress\Admin\SettingsTab::OPTION, ['skip_planning' => false] + (array) get_option(\TaxmodManufacturing\WordPress\Admin\SettingsTab::OPTION, []), false);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$service = new ManufacturingService();
$fixture = (array) get_option('taxmod_mf_check_fixture', []);
$project = (int) ($fixture['project'] ?? 0);
$boards  = $project > 0 ? $service->boardsOf($project) : [];

if ($boards === []) {
    echo "one-revision-check: FAIL, kein Prüfprojekt mit Bauplan (seed-manufacturing.php zuerst)\n";
    exit(1);
}

$revision = (int) array_key_first($boards);
$pruefe($service->projectOfRevision($revision) === $project, 'the revision names its project (revision → plan → project)');

$order = $service->createForRevision($revision, '1', null);
$built = (new ManufacturingService())->order($order);
$pruefe($built->project === $project, 'an order made from a revision carries the revision\'s project');
$pruefe(count($built->assemblies) === 1 && $built->assemblies[0]->revision === $revision, 'the order builds exactly that one revision');
$pruefe(str_contains($built->label, $service->revisionName($revision)), 'the order is named after the revision: ' . $built->label);

try {
    $service->create($project, '1', null, '__zwei Revisionen', [$revision, $revision + 1]);
    $pruefe(false, 'two revisions in one order are refused');
} catch (ManufacturingError $e) {
    $pruefe($e->reason === 'one_revision_per_order', 'two revisions in one order are refused (' . $e->reason . ')');
}

$tree = $service->revisionTree([$project]);
$pruefe($tree !== [] && isset($tree[0]['records'][$revision]), 'the dialog\'s chooser offers the revision under its plan');

$page   = new OrdersPage(new ManufacturingService());
$dialog = (string) (new ReflectionMethod(OrdersPage::class, 'createAction'))->invoke($page, $project);
$pruefe(str_contains($dialog, 'name="revision"'), 'the dialog «Neuer Auftrag» chooses a revision');
$pruefe(! str_contains($dialog, 'name="boards[]"'), 'the dialog has no plan ticks any more');

echo $bad === 0 ? "one-revision-check: green\n" : "one-revision-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
