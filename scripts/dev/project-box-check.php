<?php declare(strict_types=1);
/**
 * F49 (Stefan 19.12. «bei Projekten … Button neue Projektbox anlegen») at the boundary: a project's page lists its project boxes
 * and offers the stock's dialog «Neue Projektbox», which comes back to the project's page.
 *
 *     php scripts/dev/project-box-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller, the stock module (with taxmod_stock_project_box_dialog) and this module active, and a project.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\Admin\ProjectPages;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$service = new ManufacturingService();

try {
    $project = (int) array_key_first($service->projects());
} catch (\Throwable $e) {
    echo 'project-box-check: übersprungen, kein Fertigungsmodell (' . $e->getMessage() . ")\n";
    exit(0);
}

if ($project <= 0 || ! has_filter('taxmod_stock_project_box_dialog')) {
    echo "project-box-check: übersprungen, kein Projekt oder ein Lager ohne den Dialog «Neue Projektbox»\n";
    exit(0);
}

$page     = (new ProjectPages($service, new OrdersPage($service)))->project($project, '', '', '');
$section  = array_values(array_filter($page['sections'], static fn (array $s): bool => $s['title'] === __('Project boxes', 'taxmod-manufacturing')))[0]['html'] ?? null;
$boxes    = $service->boxesOf($project);

$pruefe(is_string($section), 'the project page has the section «Projektboxen»');
$pruefe(is_string($section) && str_contains($section, 'name="booking" value="ort"') && str_contains($section, 'name="project" value="' . $project . '"'), 'it offers the stock\'s dialog «Neue Projektbox» for this project');
$pruefe(is_string($section) && str_contains($section, 'name="origin" value="' . esc_attr(ProjectPages::projectUrl($project)) . '"'), 'the dialog comes back to the project page');
$pruefe(is_string($section) && array_filter(array_keys($boxes), static fn (int $b): bool => ! str_contains($section, esc_html($boxes[$b]))) === [], 'every project box of the project is listed (' . count($boxes) . ')');

echo $bad === 0 ? "project-box-check: green\n" : "project-box-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
