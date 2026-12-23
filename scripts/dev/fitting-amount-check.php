<?php declare(strict_types=1);

/**
 * N21 (2.0, act akt-2-0-n21.json): «Menge» of a fitting as a unit value — the page reads each part as its number, a new
 * fitting is written as a part with the unit «Stück», a changed one keeps its part. Before the act: plain numbers, as before.
 * Writes nothing that stays (lib/no-write.php).
 *
 *     TAXMOD_ROOT=… php scripts/dev/fitting-amount-check.php [path/to/wordpress]
 */

$root = $argv[1] ?? getenv('WP_ROOT') ?: '';

if ($root === '' || ! is_readable($root . '/wp-load.php')) {
    fwrite(STDERR, "Pass the WordPress folder as the first argument or WP_ROOT.\n");
    exit(2);
}

define('WP_USE_THEMES', false);
require $root . '/wp-load.php';

$modeller = getenv('TAXMOD_ROOT') ?: WP_PLUGIN_DIR . '/wp-taxonomy-modeler';
require $modeller . '/scripts/dev/lib/no-write.php';

use Taxmod\WordPress\ModelDoor;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);
$bad   = 0;
$check = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

$service = new ManufacturingService();
$s       = $service->structure();
$field   = $s->field('fitting_pieces');
$amount  = (new ModelDoor())->amountFields([$field]) !== [];

if (! $amount) {
    $changes = $service->orderChanges();
    $check(! (new ReflectionProperty($changes, 'amount'))->getValue($changes), 'before the act «Menge» is written as a plain number');
    echo $bad === 0 ? "all green (before the act)\n" : "$bad FAIL\n";
    exit($bad === 0 ? 0 : 1);
}

$door           = new ModelDoor();
[$number, $unit] = $door->unitValueFields();
// «Stück» as the stock names it; a stock without the value leaves the unit the fittings already hold.
$piece          = (int) apply_filters('taxmod_stock_piece_unit', 0) ?: 4062;

// A fitting as the act leaves it: one part with the number and «Stück».
$made = (int) ($door->write([
    ['op' => 'create_record', 'ref' => 'f', 'node' => (string) $s->node('fitting')],
    ['op' => 'set_values', 'record' => '@f', 'values' => [(string) $s->field('fitting_position') => '1', (string) $field => ['0' => [(string) $number => '2.5', (string) $unit => (string) ($piece ?: 4062)]]]],
])['refs']['f'] ?? 0);
$service = new ManufacturingService();
$check($service->table('fitting')->first($made, $field) === '2.5', 'the page reads the part as its number', (string) $service->table('fitting')->first($made, $field));

$writer = $service->orderChanges();
$pieces = new ReflectionMethod($writer, 'pieces');
$new    = $pieces->invoke($writer, '3', true);
$check(is_array($new) && ($new['0'][(string) $unit] ?? '') === (string) $piece && ($new['0'][(string) $number] ?? '') === '3', 'a new fitting is written as a part with «Stück»', wp_json_encode($new));

$door->write([['op' => 'set_values', 'record' => (string) $made, 'values' => [(string) $field => $pieces->invoke($writer, '4', false)]]]);
$service = new ManufacturingService();
$parts   = $door->unitValueParts(array_map('intval', (new ModelDoor())->records($s->node('fitting'))[$made][$field] ?? []));
$part    = array_values($parts)[0] ?? [];
$check($service->table('fitting')->first($made, $field) === '4' && (int) ($part['unit'] ?? 0) === ($piece ?: 4062), 'a changed count keeps its part and its unit', wp_json_encode($part));

$door->write([['op' => 'remove_record', 'record' => (string) $made]]);

echo $bad === 0 ? "all green\n" : "$bad FAIL\n";
exit($bad === 0 ? 0 : 1);
