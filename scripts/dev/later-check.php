<?php declare(strict_types=1);
/**
 * D-1652/D-1653 at the boundary: «Später bestücken» on a position of an order in «Bau» — the fitting marks it, it is no
 * missing position, «Fertig» is ready without it and its head shows «Nachbestückung»; «Doch jetzt bestücken» before any
 * finished board takes it back without booking. Refill, Storno and «Fertiggestellt» with finished boards need test lots
 * and are checked on the live order (Live-Check 85880).
 *
 *     php scripts/dev/later-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller, the stock module and this module active, a project with a board revision and a box, and the
 * fields «Später bestücken» / «Nicht im Lieferumfang» in the structure. Uses the modeller's no-write bracket.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodManufacturing\Core\Demand;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$service = new ManufacturingService();
$today   = current_time('Y-m-d');
$order   = 0;

try {
    $projects = array_keys($service->projects());
} catch (\Throwable $e) {
    echo 'later-check: übersprungen, kein Fertigungsmodell (' . $e->getMessage() . ")\n";
    exit(0);
}

if (! $service->canDefer()) {
    echo "later-check: übersprungen, die Felder «Später bestücken» / «Nicht im Lieferumfang» fehlen in der Struktur\n";
    exit(0);
}

foreach ($projects as $project) {
    $box = array_key_first($service->boxesOf($project));

    if ($box === null) {
        continue;
    }

    try {
        $order = $service->create($project, '1', (int) $box, '__later-check');
        break;
    } catch (\Throwable) {
        continue;
    }
}

if ($order === 0) {
    echo "later-check: übersprungen, kein Projekt mit Bauplan und Gebinde\n";
    exit(0);
}

if ($service->structure()->hasValue('order_staging') && $service->order($order)->step === 'order_planned') {
    $service->setStep($order, 'order_staging', $today);
}

$service->setStep($order, 'order_building', $today);

$built    = $service->order($order);
$part     = $built->assemblies[0];
$list     = array_values(array_filter($service->partsLists([$part->revision])[$part->revision] ?? [], static fn (array $p): bool => $p['fitting'] !== 'no' && $p['thing'] > 0));

if ($list === []) {
    echo "later-check: übersprungen, der Bauplan hat keine Position\n";
    exit(0);
}

$position = (int) $list[0]['id'];
$service->deferPositions($order, $part->id, [$position]);
$built    = $service->order($order);
$pruefe($built->assemblies[0]->later === [$position], '«Später bestücken» is stored at the assembly');

$demand = Demand::of($built->assemblies, $service->assignedLists($built, $service->partsLists([$part->revision])), $built->count, []);
$row    = array_column($demand[$part->id], null, 'position')[$position] ?? [];
$pruefe(($row['later'] ?? false) && ($row['missing'] ?? 1.0) === 0.0, 'the position is open, not missing');

$_GET = ['page' => 'taxmod-lager-modul', 'module' => OrdersPage::SLUG, 'auftrag' => (string) $order];
$html = (new OrdersPage($service))->render();
$pruefe(str_contains($html, 'später bestücken'), 'the fitting marks the position «später bestücken»');
$pruefe(str_contains($html, 'value="' . OrdersPage::BULK_LATER . '"') && str_contains($html, 'value="' . OrdersPage::BULK_NOW . '"'), 'the bulk choice offers «Später bestücken» and «Doch jetzt bestücken»');
$pruefe(str_contains($html, 'Nachbestückung') && str_contains($html, 'ansicht=' . OrdersPage::TAB_LATER), 'the head counts «Nachbestückung» as a link to its tab');
$pruefe(str_contains($html, 'data-taxmod-mf-panel="' . OrdersPage::TAB_LATER . '"') && str_contains($html, 'Nachbestücken ('), 'the open position stands in the tab «Nachbestücken» (Stefan 26.12.)');

// E23: «Bestanden»/«Fertigstellen» with a position still open answered nothing — the radio was `required`, the browser
// blocked the submit without a word. The question is never required now; the service refuses and names the positions.
$choices = (new \TaxmodManufacturing\WordPress\Admin\LaterSection($service, 'taxmod_mf', 'auftraege'))->choices($built, 'f');
$pruefe($choices !== '' && ! str_contains($choices, 'required'), 'the open-position question blocks no submit (E23)');

try {
    (fn () => $this->settleLater($order, [], $today))->call($service);
    $pruefe(false, 'an unanswered open position is refused');
} catch (\TaxmodManufacturing\Core\ManufacturingError $e) {
    $pruefe($e->reason === 'deferred_undecided' && $e->detail !== '', 'an unanswered open position is refused with its positions named (E23)');
}

$service->refill($order, [[$part->id, $position]], $today);
$pruefe($service->order($order)->assemblies[0]->later === [], '«Doch jetzt bestücken» before any finished board takes it back');
$pruefe(array_filter($service->refillsOf($service->order($order)), static fn (array $r): bool => $r['position'] === $position) === [], 'and books nothing');

echo $bad === 0 ? "later-check: green\n" : "later-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
