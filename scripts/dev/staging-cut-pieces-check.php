<?php declare(strict_types=1);
/**
 * Earth r159 (#440): the staging's positions() wrote the label of a cut piece into its own list of pins per piece, and
 * render() then died on array_map('intval', …) — every staging with a piece cut from a strip showed only the red pop-up.
 * This check draws positions() and the pieces text with a cut strip, a strip counted in pins and a piece cut from the strip of
 * another position.
 *
 *     php scripts/dev/staging-cut-pieces-check.php [path/to/wordpress]
 *
 * Needs WordPress with this module; reads nothing from the model and writes nothing (runs on Earth's copy too).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodManufacturing\WordPress\Admin\StagingSection;

$bad   = 0;
$check = static function (string $what, bool $ok, string $seen = '') use (&$bad): void {
    echo ($ok ? '  ok   ' : '  FAIL ') . $what . ($ok || $seen === '' ? '' : ' — ' . $seen) . "\n";
    $bad += $ok ? 0 : 1;
};

// Strip 51848 (2×40): J2 2×10 holds it, J3 2×5 is cut from J2's strip; strip 51307 (1×40) counted in pins, 12 per piece.
$plain = [305 => [
    ['id' => 700, 'thing' => 51848, 'count' => 1.0, 'piece' => 0, 'cut' => 20, 'cut_rows' => 2, 'cut_in' => 0, 'ref' => 'J2'],
    ['id' => 701, 'thing' => 51848, 'count' => 0.0, 'piece' => 0, 'cut' => 10, 'cut_rows' => 2, 'cut_in' => 700, 'ref' => 'J3'],
    ['id' => 702, 'thing' => 51307, 'count' => 24.0, 'piece' => 12, 'cut' => 0, 'ref' => 'U1'],
    ['id' => 703, 'thing' => 51377, 'count' => 1.0, 'piece' => 0, 'cut' => 0, 'whole_strip' => true, 'ref' => 'J1'],
]];
$demand = [600 => [
    ['position' => 700, 'thing' => 51848, 'missing' => 1.0],
    ['position' => 701, 'thing' => 51848, 'missing' => 0.0],
    ['position' => 702, 'thing' => 51307, 'missing' => 0.0],
    ['position' => 703, 'thing' => 51377, 'missing' => 1.0],
]];

$class   = new ReflectionClass(StagingSection::class);
$staging = $class->newInstanceWithoutConstructor();

try {
    [$refs, $first, $piece, $base, $pieces] = $class->getMethod('positions')->invoke($staging, $demand, $plain);
    $check('positions() draws a parts list with cut pieces', true);
    $check('pins per piece stay numbers per material (render maps them with intval)', is_array($piece) && $piece === [51307 => 12], var_export($piece, true));
    array_map('intval', $piece);
    $check('render()\'s array_map(\'intval\', $piece) runs', true);
    $check('the designators of the strip stay together', ($refs[51848] ?? []) === ['J2', 'J3'], var_export($refs[51848] ?? null, true));
} catch (\Throwable $e) {
    $check('positions() draws a parts list with cut pieces', false, $e->getMessage());
}

$text = (string) $class->getMethod('piecesText')->invoke($staging, 51848);
$check('the strip row names J2 2×10', str_contains($text, 'J2 2×10'), $text);
$check('J3 names the strip of J2', str_contains($text, 'J3 2×5') && substr_count($text, 'J2') >= 2, $text);
$whole = (string) $class->getMethod('piecesText')->invoke($staging, 51377);
$check('a breakaway strip without pin count gets the hint', str_contains($whole, 'J1') && str_contains($whole, 'taxmod-mf-status-maybe'), $whole);
$check('a strip counted in pins gets no cut text', (string) $class->getMethod('piecesText')->invoke($staging, 51307) === '');

echo $bad === 0 ? "staging-cut-pieces-check: green\n" : "staging-cut-pieces-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
