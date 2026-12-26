<?php declare(strict_types=1);
/**
 * 2.0 R5 (B14 «Einheit an allen Mengen»): the staging's shown numbers (demand, in container, reserved, missing, stock at place)
 * carry the material's unit — «Pins» where it is counted in pins — and the order log's quantities carry it too.
 *
 *     php scripts/dev/quantity-unit-check.php [path/to/wordpress]
 *
 * Needs WordPress with this module; reads nothing from the model and writes nothing.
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

$class   = new ReflectionClass(StagingSection::class);
$staging = $class->newInstanceWithoutConstructor();
$class->getProperty('units')->setValue($staging, [11 => 'm', 12 => '']);
$class->getProperty('pinned')->setValue($staging, [13 => 40]);
$counted = $class->getMethod('counted');

$metres = (string) $counted->invoke($staging, 2.5, 11);
$check('a material in metres shows «m» behind the number', str_contains($metres, '<span class="taxmod-quantity-unit">m</span>'), $metres);
$plain = (string) $counted->invoke($staging, 3.0, 12);
$check('without a unit the number stands alone', ! str_contains($plain, 'taxmod-quantity-unit'), $plain);
$pins = (string) $counted->invoke($staging, 40.0, 13);
$check('a strip counted in pins shows «Pins»', str_contains($pins, '>' . __('Pins', 'taxmod-manufacturing') . '</span>'), $pins);
$forced = (string) $counted->invoke($staging, 40.0, 11, true);
$check('a source row counted in pins says «Pins», not the stock unit', str_contains($forced, '>' . __('Pins', 'taxmod-manufacturing') . '</span>'), $forced);

$countText = $class->getMethod('countText');
$chip      = (string) $countText->invoke($staging, 2.0, 11);
$check('a status chip says «2 m», not «2» (R9: «fehlt 2»)', $chip === '2 m', $chip);
$check('every chip of the supply status counts with its unit', preg_match_all('/\$this->count\(\$(stages|open)\b/', (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/StagingSection.php')) === 0);

$staged = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/StagingSection.php');
$check('no shown count of the staging is left without its unit', preg_match_all('/esc_html\(\$this->count\(\$(line|source|there)\b/', $staged) === 0);
$orders = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/OrdersPage.php');
$check('the order log reads the units once and shows them', str_contains($orders, '$units   = $this->service->unitsOf(') && str_contains($orders, "esc_html(\$units[(int) \$thing])"));

echo $bad === 0 ? "quantity-unit-check: green\n" : "quantity-unit-check: {$bad} red\n";
exit($bad === 0 ? 0 : 1);
