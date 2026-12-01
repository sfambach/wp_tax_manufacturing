<?php declare(strict_types=1);
/**
 * Seeds a local test WordPress with the manufacturing model and one check project (Prüftor 01.12.). Refuses any site that
 * is not localhost or 127.0.0.1; a second run writes nothing.
 *
 *     php scripts/dev/seed-manufacturing.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller and this module active (WP_ROOT overrides the path). Runs once before the boundary checks,
 * outside their no-write bracket.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/lib/seed.php';

try {
    $written = taxmod_mf_seed();
} catch (ManufacturingSeedRefused $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}

printf("seed-manufacturing: model %d, fixture %d changes written\n", $written['model'], $written['fixture']);
exit(0);
