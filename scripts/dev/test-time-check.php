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
$pruefe(str_contains($html, 'value="0:06:00"'), 'preset with the last test time per board, as h:mm:ss');
$pruefe(! str_contains($html, 'notice-warning'), 'no boards, no missing prices');

remove_all_filters(ManufacturingService::RECALCULATE_FILTER);
$pruefe($section->testTime('f-1', [4712], 4711, false) === '', 'without the stock\'s recalculation the dialog asks nothing');

// D-1625: «Fertig» always prices again — after retest or rework too —, each completion once; back in test the time leaves.
$calls = [];
remove_all_filters(ManufacturingService::RECALCULATE_FILTER);
remove_all_filters(ManufacturingService::COST_FILTER);
add_filter(ManufacturingService::COST_FILTER, static fn (mixed $previous, array $args): array => array_intersect_key([
    501 => ['order' => 900, 'deal' => 71, 'test' => ['minutes' => null]],
    502 => ['order' => 900, 'deal' => 71, 'test' => ['minutes' => null]],
    503 => ['order' => 900, 'deal' => 72, 'test' => ['minutes' => 4.0]],
    504 => ['order' => 901, 'deal' => 73, 'test' => ['minutes' => 4.0]],
    505 => ['order' => 900, 'deal' => 72, 'test' => ['minutes' => 4.0]],
], array_flip($args['lots'])), 10, 2);
add_filter(ManufacturingService::RECALCULATE_FILTER, static function (mixed $previous, array $args) use (&$calls): array {
    $calls[] = $args;

    return ['act' => 1];
}, 10, 2);
$price = static function (?float $minutes, bool $clear, array $kept = []) use (&$calls): array {
    $calls = [];
    (new ReflectionMethod(ManufacturingService::class, 'priceTest'))->invoke(new ManufacturingService(), 900, [501, 502, 503, 504], $minutes, $clear, $kept);

    return $calls;
};

$plain = $price(null, false);
$pruefe(count($plain) === 2 && ! array_key_exists('test_minutes', $plain[0]) && ! array_key_exists('test_minutes', $plain[1]),
    'passed without a time: each completion of the order priced again, its frozen test time kept (retest, rework)');
$timed = $price(2.5, false);
$pruefe(count($timed) === 2 && $timed[0]['test_minutes'] === 2.5 && $timed[1]['test_minutes'] === 2.5, 'passed with a time: it goes to each completion once');
$back = $price(null, true);
$pruefe(count($back) === 1 && $back[0]['lot'] === 503 && $back[0]['test_minutes'] === null, 'back in test: only a completion with a test time, cleared (D-1611)');
$pruefe(! in_array(504, array_column([...$plain, ...$timed, ...$back], 'lot'), true), 'another order\'s board is never priced');
// E13b (e2e): board 505 shares the completion of 503 and stays passed — taking 503 back, or passing it again, leaves the shared
// test time, and so the price of 505, as it is.
$kept = $price(null, true, [505]);
$pruefe($kept === [], 'E13b: back in test, a completion whose other board stays passed keeps its test time');
$again = $price(2.5, false, [505]);
$pruefe(count($again) === 2 && $again[0]['test_minutes'] === 2.5 && $again[1]['lot'] === 503 && ! array_key_exists('test_minutes', $again[1]),
    'E13b: passed again, the completion of a board still passed is priced again with its own test time');

echo $bad === 0 ? "test-time-check: green\n" : "test-time-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
