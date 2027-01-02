<?php declare(strict_types=1);
/**
 * «Planung überspringen» at the boundary (Stefan 13.12.2026, Prüftor on PR #266): with the switch on a new order — by the
 * dialog's service call and by the ability's create — stands in «Bereitstellung», with it off in «Planung». D-1611: the way
 * back «← In Planung» stays at three places — the order page, the bulk action and the row of the overview list.
 *
 *     php scripts/dev/skip-planning-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller and this module active, and a project with a board revision — on a test WordPress run
 * scripts/dev/seed-manufacturing.php once first (WP_ROOT, TAXMOD_ROOT override the paths). Uses the modeller's no-write bracket.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\Admin\SettingsTab;
use TaxmodManufacturing\WordPress\ManufacturingService;
use TaxmodManufacturing\WordPress\OrderAbility;

wp_set_current_user(1);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$service = new ManufacturingService();

try {
    $fixture  = (int) (((array) get_option('taxmod_mf_check_fixture', []))['project'] ?? 0);
    $projects = array_keys($service->projects());
    $projects = array_values(array_unique(in_array($fixture, $projects, true) ? [$fixture, ...$projects] : $projects));
} catch (\Throwable $e) {
    echo 'skip-planning-check: übersprungen, kein Fertigungsmodell (' . $e->getMessage() . ")\n";
    exit(0);
}

if (! $service->structure()->hasValue('order_staging')) {
    echo "skip-planning-check: übersprungen, Modell ohne «In Bereitstellung»\n";
    exit(0);
}

$switch = static function (bool $on): void {
    $stored                  = (array) get_option(SettingsTab::OPTION, []);
    $stored['skip_planning'] = $on;
    update_option(SettingsTab::OPTION, $stored, false);
};

$project = 0;
$on      = 0;

$switch(true);
$pruefe(SettingsTab::settings()->skipPlanning, 'the switch reads as on');

$onBox = 0;

// Live 20.12. (Auftrag 138338): skipping planning needs a box — the order has no step left to get one in.
foreach ($projects as $candidate) {
    $candidateBoxes = $service->boxesOf($candidate);

    if ($candidateBoxes === []) {
        continue;
    }

    try {
        $onBox   = (int) array_key_first($candidateBoxes);
        $on      = $service->create($candidate, '1', $onBox, '__skip-planning an', null, false, '2027-01-15');
        $project = $candidate;
        break;
    } catch (\Throwable) {
        continue;
    }
}

if ($on === 0) {
    echo "skip-planning-check: übersprungen, kein Projekt mit Bauplan und Gebinde\n";
    exit(0);
}

try {
    $service->create($project, '1', null, '__skip-planning ohne Gebinde');
    $pruefe(false, 'switch on: an order without a box is refused');
} catch (\Throwable $e) {
    $pruefe(str_contains($e->getMessage(), 'box_needed_to_skip_planning'), 'switch on: an order without a box is refused');
}

$pruefe(! $service->structure()->hasField('order_due') || (string) (new ManufacturingService())->order($on)->due === '2027-01-15', 'the desired date given at create stands on the order');

$fresh = static fn (): ManufacturingService => new ManufacturingService();
$pruefe($fresh()->order($on)->step === 'order_staging', 'switch on: the dialog\'s order stands in «Bereitstellung»');

$ability = function_exists('wp_get_ability') ? wp_get_ability(OrderAbility::NAME) : null;

if ($ability !== null) {
    $answer = $ability->execute(['action' => 'create', 'project' => $project, 'count' => '1', 'box' => $onBox, 'title' => '__skip-planning Ability an']);
    $pruefe(is_array($answer) && $fresh()->order((int) ($answer['order'] ?? $answer['id'] ?? 0))->step === 'order_staging', 'switch on: the ability\'s order stands in «Bereitstellung»');
} else {
    $pruefe(false, 'the ability ' . OrderAbility::NAME . ' is registered');
}

// e2e 14.12. (D-1766): the order starts where the head is fixed, so the dialog chooses the box, the project's only one filled in.
$boxes  = $fresh()->boxesOf($project);
$dialog = (string) (new ReflectionMethod(OrdersPage::class, 'createAction'))->invoke(new OrdersPage($fresh()), $project);
// Stefan 02.01.2027: one box field per revision of the project (box_<project>_<revision>), each with «+ Neue Projektbox».
$boxName = preg_quote(OrdersPage::boxField($project), '/') . '(?:_\d+)?';
$pruefe((bool) preg_match('/name="' . $boxName . '"/', $dialog), 'dialog «Neuer Auftrag»: a box field for the project');

if (count($boxes) === 1) {
    $only = (int) array_key_first($boxes);
    $pruefe((bool) preg_match('/name="' . $boxName . '".*?value="' . $only . '"[^>]*selected/s', $dialog), 'dialog: the project\'s only box is filled in');

    if ($ability !== null) {
        $answer = $ability->execute(['action' => 'create', 'project' => $project, 'count' => '1', 'title' => '__skip-planning Ability Gebinde']);
        $pruefe(is_array($answer) && (int) ($answer['box'] ?? 0) === $only, 'ability create without box: the project\'s only box');
    }
} else {
    echo '       (project has ' . count($boxes) . " boxes: prefill not checked)\n";
}

$switch(false);
$off = $service->create($project, '1', null, '__skip-planning aus');
$pruefe($fresh()->order($off)->step === 'order_planned', 'switch off: the dialog\'s order stands in «Planung»');

if ($ability !== null) {
    $answer = $ability->execute(['action' => 'create', 'project' => $project, 'count' => '1', 'title' => '__skip-planning Ability aus']);
    $pruefe(is_array($answer) && $fresh()->order((int) ($answer['order'] ?? $answer['id'] ?? 0))->step === 'order_planned', 'switch off: the ability\'s order stands in «Planung»');
}

// D-1611: «← In Planung» out of a skipped order, at the three places.
$page   = new OrdersPage($fresh());
$order  = $fresh()->order($on);
$back   = '← ' . OrdersPage::viewLabels()['order_planned'];
$call   = static fn (string $method, array $args): string => (string) (new ReflectionMethod(OrdersPage::class, $method))->invokeArgs($page, $args);

$_GET['auftrag'] = (string) $on;
$call('detail', [[$order], $on]);
// D-1665/D-1675: the order page is the modeller's record page — detail() fills OrdersPage::$opened, its «bar» holds the step back.
$opened = (array) (new ReflectionProperty(OrdersPage::class, 'opened'))->getValue($page);
$detail = (string) ($opened['bar'] ?? '');
unset($_GET['auftrag']);
// The step's dialog carries its id «taxmod-mf-back-<order>» (OrdersPage::dialogForm), whatever the opener's markup.
$onPage = str_contains($detail, 'taxmod-mf-back-' . $on);
$pruefe($onPage, 'order page: «← In Planung» is there');

if (! $onPage) {
    echo '       page: ' . strlen($detail) . ' bytes, «Planung» at: ' . substr(strip_tags((string) preg_replace('/\s+/', ' ', $detail)), 0, 400) . "\n";
}

$bulk = (array) (new ReflectionMethod(OrdersPage::class, 'bulkChoices'))->invoke($page, 'order_staging');
$pruefe(isset($bulk[OrdersPage::BULK_BACK]) && str_contains((string) ((array) $bulk[OrdersPage::BULK_BACK])[0], OrdersPage::viewLabels()['order_planned']), 'bulk: «← In Planung» in the bar of «In Bereitstellung»');

$row = $call('rowButtons', [$order]);
$pruefe(str_contains($row, esc_html($back)) || str_contains($row, esc_attr($back)) || str_contains($row, $back), 'overview list: «← In Planung» at the row');

echo $bad === 0 ? "skip-planning-check: green\n" : "skip-planning-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
