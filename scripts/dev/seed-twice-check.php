<?php declare(strict_types=1);
/**
 * The manufacturing seed run twice writes nothing the second time (Prüftor 01.12., condition 3): counted before and after.
 *
 *     php scripts/dev/seed-twice-check.php [path/to/wordpress]
 *
 * Seeds a local test WordPress if it is not seeded yet, then runs the seed again and expects 0 changes, the same number of
 * nodes, fields and records, and both options unchanged. Refuses any site that is not localhost or 127.0.0.1.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/lib/seed.php';

use TaxmodManufacturing\WordPress\ManufacturingService;

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$count = static function (): array {
    global $wpdb;

    $out = [];
    foreach (['taxmod_nodes', 'taxmod_relations', 'taxmod_node_records', 'taxmod_relation_records'] as $table) {
        $out[$table] = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}{$table}");
    }

    return $out;
};

try {
    taxmod_mf_seed();
} catch (ManufacturingSeedRefused $e) {
    echo 'seed-twice-check: ' . $e->getMessage() . "\n";
    exit(1);
}

$before    = $count();
$options   = [get_option(ManufacturingService::STRUCTURE), get_option(TAXMOD_MF_FIXTURE_OPTION)];
$second    = taxmod_mf_seed();
$after     = $count();

$pruefe($second === ['model' => 0, 'fixture' => 0], 'the second run writes nothing: ' . json_encode($second));
$pruefe($before === $after, 'nodes, fields and records stay as many: ' . json_encode($after));
$pruefe($options === [get_option(ManufacturingService::STRUCTURE), get_option(TAXMOD_MF_FIXTURE_OPTION)], 'both options point at the same ids');
$pruefe((new ManufacturingService())->structure()->missing() === [], 'the module finds every key it needs');

// Condition 1: a site that is not this machine is refused before anything is read or written.
$live = static fn (): string => 'https://www.example.org';
add_filter('pre_option_siteurl', $live);
try {
    taxmod_mf_seed();
    $pruefe(false, 'a site that is not local is refused');
} catch (ManufacturingSeedRefused) {
    $pruefe($count() === $after, 'a site that is not local is refused, nothing written');
}
remove_filter('pre_option_siteurl', $live);

echo $bad === 0 ? "seed-twice-check: green\n" : "seed-twice-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
