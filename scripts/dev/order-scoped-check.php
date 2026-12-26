<?php declare(strict_types=1);

/**
 * R8 load time (G7, Slot 4 26.12.: «Zurück in Bau» ≈ 1 s): one order is read along its own references — its record, its
 * assemblies, their fittings, the parts lists of its revisions — not the whole nodes, which every write of an action read again.
 * This check guards that each order reads as from the whole nodes, that a record of another node is no order, and that
 * «Zurück in Bau» after «Bestücken und abschließen» streams none of those nodes nor the stock's book whole.
 *
 *     php scripts/dev/order-scoped-check.php [path/to/wordpress]
 *
 * Inside the modeller's no-write bracket: nothing survives the run. Without an order in «Bau» the last part says «übersprungen».
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\Persistence\Query;
use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\Core\BuildOrders;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

$bad    = 0;
$pruefe = static function (bool $ok, string $what, string $detail = '') use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . ($ok || $detail === '' ? '' : " — $detail") . "\n";
    $bad += $ok ? 0 : 1;
};

$service = new ManufacturingService();
$s       = $service->structure();
// The order as {@see ManufacturingService::order()} built it from the whole nodes: the same lookups beside the three tables.
$full    = static function (int $id) use ($s, $service): BuildOrder {
    $call = static fn (string $method, mixed ...$args): mixed => (new ReflectionMethod($service, $method))->invoke($service, ...$args);

    return (new BuildOrders($s))->one($id, $service->table('order'), $service->table('assembly'), $service->table('fitting'), $call('bareBoards'), $call('workedSeconds', [$id]), $call('revisionVariants'), $call('revisionPackingArts'));
};
$orders  = $service->table('order')->ids();
$same    = 0;

foreach ($orders as $id) {
    $same += serialize((new ManufacturingService())->order($id)) === serialize($full($id)) ? 1 : 0;
}

$pruefe($orders !== [] && $same === count($orders), 'every order reads along its references as from the whole nodes', $same . ' of ' . count($orders));

$revisions = $service->table('board_revision')->ids();
$listed    = 0;

foreach ($revisions as $revision) {
    $listed += array_column($service->partsLists([$revision])[$revision] ?? [], 'id') === $service->positionsOf($revision) ? 1 : 0;
}

$pruefe($revisions !== [] && $listed === count($revisions), 'each parts list holds its revision\'s positions, in their order', $listed . ' of ' . count($revisions));

foreach (['a revision' => $revisions[0] ?? 0, 'nothing' => 999999999] as $what => $id) {
    try {
        $service->order($id);
        $pruefe(false, 'the record of ' . $what . ' is no order');
    } catch (ManufacturingError $refused) {
        $pruefe(true, 'the record of ' . $what . ' is no order');
    }
}

$building = array_values(array_filter($service->orders(), static fn (BuildOrder $o): bool => $o->step === 'order_building' && ! $o->kit && $o->assemblies !== []));

if ($building === []) {
    echo "  «Zurück in Bau»: übersprungen, kein Auftrag in «Bau»\n";
} else {
    $order = $building[0];
    $open  = $order->count - min(array_map(static fn (Assembly $a): int => $a->done, $order->assemblies));
    $done  = (new ManufacturingService())->fitAllAndFinish($order->id, $open, current_time('Y-m-d'), [], 60.0);
    $pruefe(($done['step'] ?? '') === 'order_test', 'the order in «Bau» is fitted and finished into «Test»', (string) ($done['step'] ?? ''));

    $nodes = array_map(static fn (string $key): int => $s->node($key), ['order', 'assembly', 'fitting', 'bom_position', 'board_revision']);
    $stock = class_exists(\TaxmodStock\WordPress\StockService::class) ? (new \TaxmodStock\WordPress\StockService())->structure() : null;

    foreach ($stock === null ? [] : ['lot', 'line', 'transaction'] as $key) {
        $nodes[] = $stock->node($key);
    }

    $streamed = static function () use ($nodes): int {
        $reads = 0;

        foreach (Query::streamed() as $key => $read) {
            foreach ($nodes as $node) {
                $reads += preg_match('/#' . $node . '\b/', (string) $key) === 1 ? (int) $read['reads'] : 0;
            }
        }

        return $reads;
    };
    $reads  = $streamed();
    $act    = (new ManufacturingService())->backToBuild($order->id, current_time('Y-m-d'));
    $more   = $streamed() - $reads;
    $after  = (new ManufacturingService())->order($order->id);
    $pruefe($act > 0 && $after->step === 'order_building' && $after == $full($order->id), '«Zurück in Bau» brings the order back into «Bau», read as from the whole nodes', $after->step);
    $pruefe($more === 0, '«Zurück in Bau» streams no order, assembly, fitting, parts list or book node whole', (string) $more);

    try {
        (new ManufacturingService())->backToBuild($order->id, current_time('Y-m-d'));
        $pruefe(false, 'a second «Zurück in Bau» is refused');
    } catch (ManufacturingError $refused) {
        $pruefe(true, 'a second «Zurück in Bau» is refused');
    }
}

echo $bad === 0 ? "order-scoped-check: alles grün\n" : "order-scoped-check: $bad FAIL\n";

exit($bad === 0 ? 0 : 1);
