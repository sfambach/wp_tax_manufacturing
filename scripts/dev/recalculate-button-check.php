<?php declare(strict_types=1);
/**
 * D-1609 «Preis neu berechnen» at the boundary (Prüftor 01.12., auflage 4): the button stands beside a board price marked
 * «unvollständig» or, since D-1645, «veraltet», and only while the stock offers the recalculation; it sends its own row form
 * with the action.
 *
 *     php scripts/dev/recalculate-button-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller active (WP_ROOT, TAXMOD_ROOT override the paths). Writes nothing.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\WordPress\Admin\TestSection;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$order   = new BuildOrder(85709, 'Riser', 0, 1, 'order_test', null, null, null, []);
$section = new TestSection(new ManufacturingService(), 'taxmod_mf_nonce', 'test');
$button  = static fn (array $cost): string => (string) (new ReflectionMethod(TestSection::class, 'recalculate'))->invoke($section, $order, 4711, $cost);

// The stock's filters, as the stock module registers them (it may not be active here).
$stub = static fn (mixed $previous): mixed => $previous;
foreach ([ManufacturingService::RECALCULATE_FILTER, ManufacturingService::COST_FILTER] as $filter) {
    if (! has_filter($filter)) {
        add_filter($filter, $stub, 10, 2);
    }
}

$incomplete = $button(['complete' => false, 'total' => 21.0]);
$pruefe(str_contains($incomplete, 'Preis neu berechnen') && str_contains($incomplete, 'value="' . TestSection::RECALCULATE . '"') && str_contains($incomplete, 'name="selected[]" value="4711"'),
    'an incomplete price gets the button, its own form with the action and the lot');
$pruefe($button(['complete' => true, 'total' => 24.2]) === '', 'a complete price gets no button');
$pruefe($button(['complete' => true, 'outdated' => false, 'total' => 24.2]) === '', 'a complete price not outdated gets no button');
$outdated = $button(['complete' => true, 'outdated' => true, 'total' => 24.2]);
$pruefe(str_contains($outdated, 'Preis neu berechnen') && str_contains($outdated, 'value="' . TestSection::RECALCULATE . '"'), 'D-1645: a complete but outdated price gets the button');
$shown = static fn (array $cost): string => (string) (new ReflectionMethod(TestSection::class, 'cost'))->invoke($section, $cost, []);
$pruefe(str_contains($shown(['complete' => true, 'outdated' => true, 'total' => 24.2]), '(veraltet)'), 'D-1645: an outdated price is marked «veraltet»');
$pruefe(! str_contains($shown(['complete' => true, 'total' => 24.2]), '(veraltet)'), 'a price not outdated carries no marker');
$pruefe(in_array(TestSection::RECALCULATE, TestSection::ACTIONS, true), 'the action is one of the test list\'s actions (handled in OrderActions::test)');

remove_all_filters(ManufacturingService::RECALCULATE_FILTER);
$pruefe($button(['complete' => false, 'total' => 21.0]) === '', 'without the stock\'s recalculation no button');

echo $bad === 0 ? "recalculate-button-check: green\n" : "recalculate-button-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
