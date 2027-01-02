<?php declare(strict_types=1);
/**
 * Stefan 26.12.2026: a revision is released before it is built. The module «Entwicklung» answers `taxmod_dev_released_revisions`;
 * without an answer (no module, or its switch off) every revision is offered as before. A new order offers and takes only
 * released revisions; existing orders stay untouched.
 *
 *     php scripts/dev/released-revisions-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller, the stock module and this module active with their seeded models. Writes nothing.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\WordPress\Admin\OrderActions;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\ManufacturingService;
use TaxmodManufacturing\WordPress\Plugin;

wp_set_current_user(1);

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
    echo "released-revisions-check: FAIL, kein Prüfprojekt mit Bauplan (seed-manufacturing.php zuerst)\n";
    exit(1);
}

$revision = (int) array_key_first($boards);
$offered  = static function () use ($service, $project): array {
    $out = [];

    foreach ($service->revisionTree([$project]) as $row) {
        $out = [...$out, ...array_keys($row['records'])];
    }

    return array_map('intval', $out);
};

$pruefe(in_array($revision, $offered(), true), 'without an answer every revision is offered');
$pruefe($service->releasedOnly([$revision]) === [$revision], 'without an answer releasedOnly keeps every revision');

$none = static fn (): array => [];
add_filter(Plugin::RELEASED_FILTER, $none);
$pruefe(! in_array($revision, $offered(), true), 'an unreleased revision is not offered');

$refused = '';

// Refused before anything is written; the no-write bracket would turn a write red.
try {
    $service->createForRevision($revision, '1', null);
} catch (ManufacturingError $e) {
    $refused = $e->getMessage();
}

$pruefe(str_contains($refused, 'not_released'), 'a new order of an unreleased revision is refused');

// Stefan 02.01.2027: on the revision's page the refusal comes before the dialog — the button is greyed with its reason.
$page      = new OrdersPage($service);
$createFor = new ReflectionMethod(OrdersPage::class, 'createFor');
$button    = (string) $createFor->invoke($page, $project, $revision);
$pruefe(str_contains($button, 'disabled') && ! str_contains($button, '<form'), 'an unreleased revision greys «New order» on its page');

// … and a refusal after the dialog leads back to the revision's page, not to the list.
$_POST  = ['revision' => (string) $revision, 'choosing' => '1', 'count' => '1', 'from_revision' => (string) $revision];
$back   = ['tab' => 'revisions'];
$create = new ReflectionMethod(OrderActions::class, 'create');

try {
    $create->invokeArgs(new OrderActions($page, $service), [&$back]);
} catch (ManufacturingError) {
}

$pruefe(($back['revision'] ?? 0) === $revision && ($back['tab'] ?? '') === 'revisions', 'a refusal leads back to the revision\'s page');
$_POST = [];
remove_filter(Plugin::RELEASED_FILTER, $none);

add_filter(Plugin::RELEASED_FILTER, static fn (): array => [$revision]);
$pruefe(in_array($revision, $offered(), true), 'a released revision is offered');
$button = (string) $createFor->invoke($page, $project, $revision);
$pruefe(str_contains($button, 'name="from_revision" value="' . $revision . '"'), 'a released revision\'s page opens the dialog with the way back');

echo $bad === 0 ? "released-revisions-check: OK\n" : "released-revisions-check: FAIL ($bad)\n";
exit($bad === 0 ? 0 : 1);
