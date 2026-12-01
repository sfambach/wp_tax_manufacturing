<?php declare(strict_types=1);
/**
 * D-1624 «Testzeit bei Bestanden» at the boundary: the «Bestanden» dialog asks the test time (all boards or one, preset with
 * the last one) and names the parts still without price; without the stock's recalculation it asks nothing.
 *
 *     php scripts/dev/test-time-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller active (WP_ROOT, TAXMOD_ROOT override the paths). Writes nothing. The price itself — test
 * time in the calculation, taken back with «Zurück in Test» (D-1611) — is checked in the stock's recalculate-cost-check.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodManufacturing\WordPress\Admin\TestSection;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$section = new TestSection(new ManufacturingService(), 'taxmod_mf_nonce', 'test');

remove_all_filters(ManufacturingService::RECALCULATE_FILTER);
remove_all_filters(ManufacturingService::COST_FILTER);
add_filter(ManufacturingService::RECALCULATE_FILTER, static fn (mixed $previous): mixed => $previous, 10, 2);
add_filter(ManufacturingService::COST_FILTER, static fn (mixed $previous, array $args): ?array => isset($args['thing'])
    ? ['test' => ['minutes' => 6.0]]
    : ['complete' => false, 'parts' => [['thing' => 777001, 'unit_price' => null]]], 10, 2);

$html = $section->testTime('f-1', [], 4711, true);
$pruefe(str_contains($html, 'name="test_minutes"') && str_contains($html, 'form="f-1"'), 'the dialog asks the test time, in the act\'s form');
$pruefe(str_contains($html, 'name="time_for"') && str_contains($html, 'value="all"') && str_contains($html, 'value="one"'), 'for all boards or for one, like the build time');
$pruefe(str_contains($html, 'value="6"'), 'preset with the last test time per board');
$pruefe(! str_contains($html, 'notice-warning'), 'no boards, no missing prices');

remove_all_filters(ManufacturingService::RECALCULATE_FILTER);
$pruefe($section->testTime('f-1', [4712], 4711, false) === '', 'without the stock\'s recalculation the dialog asks nothing');

echo $bad === 0 ? "test-time-check: green\n" : "test-time-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
