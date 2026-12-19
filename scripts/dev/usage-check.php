<?php declare(strict_types=1);
/**
 * Stock questions (Stefan 19.12.2026): the stock asks `taxmod_manufacturing_usage_of` where the projects' parts lists use a
 * material; the answer names each project and revision with the count per board and the revision's address.
 *
 *     php scripts/dev/usage-check.php [path/to/wordpress]
 *
 * Needs this module, the stock module and the Taxonomy Modeller active and the seed (seed-manufacturing.php). Reads only.
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';
require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/lib/booted.php';

taxmod_mf_require_booted('usage-check');

use TaxmodManufacturing\WordPress\ManufacturingService;

$admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
wp_set_current_user((int) ($admin[0] ?? 1));
$bad = 0;

$service   = new ManufacturingService();
$plans     = $service->revisionsOfProjects(array_keys($service->projects()));
$revisions = array_values(array_unique(array_merge(...array_map(static fn (array $l): array => array_column($l, 'revision'), array_values($plans)) ?: [[]])));
$lists     = $revisions === [] ? [] : $service->partsLists($revisions);
$position  = null;

foreach ($lists as $revision => $list) {
    foreach ($list as $line) {
        if ($line['thing'] > 0 && ($line['fitting'] ?? '') !== 'no') {
            $position ??= ['revision' => $revision] + $line;
        }
    }
}

$answer = $position === null ? null : apply_filters('taxmod_manufacturing_usage_of', null, ['things' => [$position['thing']]]);
$uses   = is_array($answer) ? ($answer[$position['thing']] ?? []) : [];
$there  = array_values(array_filter($uses, static fn (array $u): bool => $u['revision'] === $position['revision']))[0] ?? null;
$passed = $position !== null && $there !== null && $there['count'] >= $position['count'] && $there['project'] > 0 && str_contains($there['url'], 'revision=' . $position['revision']);
echo ($passed ? '  OK   ' : '  FAIL ') . 'the stock learns where the projects\' parts lists use a material, with project, revision, count and address' . ($passed ? '' : ' — ' . wp_json_encode([$position, $answer])) . "\n";
$bad += $passed ? 0 : 1;

$none   = apply_filters('taxmod_manufacturing_usage_of', null, ['things' => [999999999]]);
$passed = $none === [];
echo ($passed ? '  OK   ' : '  FAIL ') . "a material no parts list uses has no use\n";
$bad += $passed ? 0 : 1;

echo $bad === 0 ? "usage-check: green\n" : "usage-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
