<?php declare(strict_types=1);
/**
 * Stefan 20.12. (Auftrag 138338): «Ich kann das Gebinde in der Planung nicht zuweisen» — the project had no box, so the head's
 * choice held only «— no container —». While the container may be chosen, «+» right behind the choice (Stefan 20.12. «ein
 * Plus-Button hinter Gebinde zum Anlegen») opens the stock's «Neue Projektbox» (F49); its form stands after the head form and
 * comes back to the order. Once the container is fixed there is no «+».
 *
 *     php scripts/dev/planning-box-dialog-check.php [path/to/wordpress]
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

use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\Admin\SettingsTab;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);
update_option(SettingsTab::OPTION, ['skip_planning' => false] + (array) get_option(SettingsTab::OPTION, []), false);

$bad    = 0;
$pruefe = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : ' — ' . $detail) . "\n";
    $bad += $ok ? 0 : 1;
};

if (! has_filter('taxmod_stock_project_box_dialog')) {
    echo "planning-box-dialog-check: the stock module offers no project box dialog — skipped\n";
    exit(0);
}

$service = new ManufacturingService();
$order   = 0;

foreach (array_unique(array_column($service->projectBoxes(), 'project')) as $candidate) {
    try {
        $order = $service->create((int) $candidate, '1', null, '__planning-box');
        break;
    } catch (\Throwable) {
        continue;
    }
}

if ($order === 0) {
    echo "planning-box-dialog-check: skipped, no project with a build plan and a container\n";
    exit(0);
}

$built = (new ManufacturingService())->order($order);
$pruefe($built->step === 'order_planned', 'fixture: the order stands in «Planung»');

$head = static fn (BuildOrder $o): string => (string) (new ReflectionMethod(OrdersPage::class, 'headForm'))->invoke(new OrdersPage(new ManufacturingService()), $o, [], 0);
$dialog = 'taxmod-stock-project-box-';

// A select with one answer only is followed by a hidden field that sends it (D-1504); the «+» comes after that.
// Stage 2.0 item 61: with the stock, the container is the stock's tree chooser; the «+» follows its dialog.
$chooser = '(?:<select[^>]*name="box".*?</select>\s*(?:<input type="hidden"[^>]*>\s*)?|name="box".*?taxmod-dialog-cancel[^>]*>[^<]*</label>(?:</span>)*\s*)';
$plus   = static fn (string $html, int $project): bool => (bool) preg_match('#' . $chooser . '<label class="button taxmod-square" for="' . preg_quote($dialog . $project, '#') . '"#s', $html);

$with = $head($built);
$pruefe($plus($with, $built->project), 'a project with a box: «+» right behind the container choice', strip_tags($with));

// The same order of a project without any box (the order's own record is bound to no place).
$bare    = new BuildOrder($built->id, $built->label, $built->id, $built->count, $built->step, null, null, null, $built->assemblies);
$without = $head($bare);
$headEnd = strpos($without, '</form>');
$at      = strpos($without, 'id="' . $dialog . $built->id . '"');
$pruefe($plus($without, $built->id), 'a project without a box: «+» right behind the container choice');
$pruefe($at !== false && $headEnd !== false && $at > $headEnd, 'the dialog it opens stands after the head form, not inside it', strip_tags($without));
$pruefe(str_contains($without, 'value="' . esc_attr((new ReflectionMethod(OrdersPage::class, 'orderUrl'))->invoke(new OrdersPage(new ManufacturingService()), $bare)) . '"'), 'the dialog comes back to the order');

// Stefan 02.01.2027 «neue Projektbox im Fertigungsauftrag wird nicht gleich dem Gebinde zugeordnet»: the dialog names the
// order, and the box it creates becomes the order's box while the box may still be chosen.
// A stock before the action (wp_tax_stock #961) renders no context: the production side is still checked below.
if (defined('\\TaxmodStock\\WordPress\\Plugin::PROJECT_BOX_CREATED')) {
    $pruefe(str_contains($with, 'name="box_context" value="order:' . $built->id . '"'), 'the dialog names the order it was opened in');
} else {
    echo "  --   the stock sends no context yet (before wp_tax_stock #961)\n";
}
$box = 0;

foreach ($service->projectBoxes() as $place => $info) {
    if ($info['project'] === $built->project && $place !== (int) $built->box) {
        $box = (int) $place;
        break;
    }
}

if ($box > 0) {
    do_action('taxmod_stock_project_box_created', $box, $built->project, 'other:' . $built->id);
    $pruefe((int) (new ManufacturingService())->order($order)->box !== $box, 'a foreign context sets nothing');
    do_action('taxmod_stock_project_box_created', $box, $built->project + 1, 'order:' . $built->id);
    $pruefe((int) (new ManufacturingService())->order($order)->box !== $box, 'a box of another project is not taken');
    do_action('taxmod_stock_project_box_created', $box, $built->project, 'order:' . $built->id);
    $pruefe((int) (new ManufacturingService())->order($order)->box === $box, 'the new project box becomes the order\'s container at once');
} else {
    echo "  --   the project has a single box: taking a new one not tried\n";
}

// Gegenprobe: from «Bau» on the container is fixed — no «+», no dialog.
$fixed = new BuildOrder($built->id, $built->label, $built->id, $built->count, 'order_building', null, null, null, $built->assemblies);
$html  = $head($fixed);
$pruefe(! str_contains($html, $dialog), 'once the container is fixed: no «+», no dialog');

echo $bad === 0 ? "planning-box-dialog-check: green\n" : "planning-box-dialog-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
