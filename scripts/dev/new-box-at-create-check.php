<?php declare(strict_types=1);
/**
 * Stefan 02.01.2027 «Anlage neuer Fertigungsauftrag, sollte es möglich sein, das Gebinde anzulegen»: the dialog «Anlegen:
 * Fertigungsauftrag» offers «+ Neue Projektbox» after the project's boxes, its fields (from the stock) in the dialog itself;
 * box and order are written in one act — the order takes the new box, and a refused box leaves neither.
 *
 *     php scripts/dev/new-box-at-create-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller, the stock module (taxmod_stock_new_box_changes) and this module active, and a project with a
 * released revision. Never prints. Writes inside the modeller's no-write bracket.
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

$bad    = 0;
$pruefe = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $bad += $ok ? 0 : 1;
};

if (! has_filter('taxmod_stock_new_box_changes') || ! has_filter('taxmod_stock_new_box_fields')) {
    echo "new-box-at-create-check: skipped, the stock module offers no new project box in another form (before wp_tax_stock «new box fields»)\n";
    exit(0);
}

// Never print: whatever asks the label module is answered here first.
add_filter('taxmod_label_render', static fn (): array => ['labels' => 0], 1);

$service  = new ManufacturingService();
$project  = 0;
$revision = 0;

foreach ($service->revisionsOfProjects(array_keys($service->projects())) as $owner => $list) {
    $released = $service->releasedOnly(array_map(static fn (array $r): int => (int) $r['revision'], $list));

    if ($released !== []) {
        [$project, $revision] = [(int) $owner, (int) $released[0]];
        break;
    }
}

if ($revision === 0) {
    echo "new-box-at-create-check: skipped, no project with a released revision\n";
    exit(0);
}

$dialog = (string) (new ReflectionMethod(OrdersPage::class, 'createAction'))->invoke(new OrdersPage(new ManufacturingService()), $project);
$field  = OrdersPage::boxField($project, $revision);
$prefix = OrdersPage::newBoxPrefix($project, $revision);
$pruefe((bool) preg_match('/name="' . preg_quote($field, '/') . '".*?value="' . OrdersPage::NEW_BOX . '"/s', $dialog), 'the box choice offers «+ Neue Projektbox»');
$pruefe(str_contains($dialog, 'data-taxmod-shown-by="' . $field . '" data-taxmod-shown-for="' . OrdersPage::NEW_BOX . '"'), 'its fields show only while it is chosen');
$pruefe(str_contains($dialog, 'name="' . $prefix . '_name"'), 'the box\'s name is asked in the dialog itself');
$pruefe(! str_contains($dialog, 'taxmod-stock-project-box-'), 'no dialog in the dialog');

$boxesBefore = array_keys($service->boxesOf($project));

// Refused: a box without a name — neither box nor order.
$_POST  = [$prefix . '_name' => '', $prefix . '_parent' => '0'];
$answer = apply_filters('taxmod_stock_new_box_changes', null, ['project' => $project, 'prefix' => $prefix]);
$pruefe($answer instanceof WP_Error, 'a box without a name is refused by the stock');
$pruefe(array_keys((new ManufacturingService())->boxesOf($project)) === $boxesBefore, 'nothing created');

// Made: the order takes the new box, written in one act.
$_POST  = [$prefix . '_name' => '__new-box-at-create', $prefix . '_parent' => '0', $prefix . '_print' => '1'];
$answer = apply_filters('taxmod_stock_new_box_changes', null, ['project' => $project, 'prefix' => $prefix]);
$pruefe(is_array($answer) && ($answer['changes'] ?? []) !== [] && ! empty($answer['print']), 'the stock answers the box\'s changes and the print tick');

if (is_array($answer) && ($answer['changes'] ?? []) !== []) {
    try {
        $order = $service->createForRevision($revision, '1', null, '__new-box-at-create', false, null, $answer['changes']);
        $made  = $service->madeBox();
        $built = (new ManufacturingService())->order($order);
        $pruefe($made > 0 && (int) $built->box === $made, 'the order\'s container is the new box', 'box ' . var_export($built->box, true) . ', made ' . $made);
        $pruefe(isset((new ManufacturingService())->boxesOf($project)[$made]), 'the new box belongs to the project');
        $printed = apply_filters('taxmod_stock_print_place_label', null, $made);
        $pruefe(is_array($printed) && isset($printed[0], $printed[1]), 'its label is asked of the stock and answered (never printed here)', var_export($printed, true));
    } catch (ManufacturingError $e) {
        $pruefe(false, 'order with a new box created', $e->getMessage());
    }
}

echo $bad === 0 ? "new-box-at-create-check: green\n" : "new-box-at-create-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
