<?php declare(strict_types=1);
/**
 * Live 20.12. (Auftrag 138338): an order that skipped planning without a container stood in «Bereitstellung» with nothing below
 * the times — no list, no tabs, and the container fixed at «—». Now the head offers the container there until one is set, the
 * 💾 saves it, and the page says the way instead of staying empty.
 *
 *     php scripts/dev/staging-box-check.php [path/to/wordpress]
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

use TaxmodManufacturing\WordPress\Admin\OrderActions;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

// Live 20.12.: with «Planung überspringen» an order needs a box at create; this check makes orders without one in «Planung».
update_option(\TaxmodManufacturing\WordPress\Admin\SettingsTab::OPTION, ['skip_planning' => false] + (array) get_option(\TaxmodManufacturing\WordPress\Admin\SettingsTab::OPTION, []), false);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$service = new ManufacturingService();

if (! $service->structure()->hasValue('order_staging')) {
    echo "staging-box-check: the model has no «Bereitstellung» — skipped\n";
    exit(0);
}

$today   = current_time('Y-m-d');
$order   = 0;
$project = 0;
$box     = 0;

foreach (array_unique(array_column($service->projectBoxes(), 'project')) as $candidate) {
    $boxes = $service->boxesOf((int) $candidate);

    if ($boxes === []) {
        continue;
    }

    try {
        $order   = $service->create((int) $candidate, '1', null, '__staging-box');
        $project = (int) $candidate;
        $box     = (int) array_key_first($boxes);
        break;
    } catch (\Throwable) {
        continue;
    }
}

if ($order === 0) {
    echo "staging-box-check: skipped, no project with a build plan and a container\n";
    exit(0);
}

if ($service->order($order)->step === 'order_planned') {
    $service->setStep($order, 'order_staging', $today);
}

$built = (new ManufacturingService())->order($order);
$pruefe($built->step === 'order_staging' && $built->box === null, 'fixture: the order stands in «Bereitstellung» without a container');

$page = new OrdersPage(new ManufacturingService());
$head = (string) (new ReflectionMethod(OrdersPage::class, 'headForm'))->invoke($page, $built, [], 0);
$pruefe(str_contains($head, 'name="box"'), 'the head offers the container in «Bereitstellung» while none is set');

$_POST = ['box' => (string) $box];
(new ReflectionMethod(OrderActions::class, 'saveHead'))->invoke(new OrderActions($page, new ManufacturingService()), $order, $built, 0, false, $today);
$_POST = [];
$after = (new ManufacturingService())->order($order);
$pruefe($after->box === $box, 'the 💾 of the head sets the container in «Bereitstellung»');

$head = (string) (new ReflectionMethod(OrdersPage::class, 'headForm'))->invoke(new OrdersPage(new ManufacturingService()), $after, [], 0);
$pruefe(! str_contains($head, 'name="box"'), 'once set, the container is fixed in «Bereitstellung» again');

echo $bad === 0 ? "staging-box-check: green\n" : "staging-box-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
