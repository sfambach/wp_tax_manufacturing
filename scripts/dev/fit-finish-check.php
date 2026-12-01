<?php declare(strict_types=1);
/**
 * D-1616 at the boundary (Prüftor 01.12.): «→ In Test» from the list — an order in «Bau» goes fully fitted and completed in one
 * act, its consumption booked, and one undo takes all of it back; without the time (where prices are kept) it is refused and
 * nothing is written.
 *
 *     php scripts/dev/fit-finish-check.php [path/to/wordpress]
 *
 * Works on a real order in «Bau» whose box holds every part, inside the modeller's no-write bracket: nothing survives the run.
 * Without such an order it says «übersprungen» — not green (WP_ROOT, TAXMOD_ROOT override the paths).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\ModelDoor;
use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$service = new ManufacturingService();
$today   = current_time('Y-m-d');
$open    = static fn (BuildOrder $o): int => $o->count - min(array_map(static fn (Assembly $a): int => $a->done, $o->assemblies) ?: [0]);
$state   = static fn (BuildOrder $o): string => json_encode([$o->step, array_map(static fn (Assembly $a): array => [$a->done, $a->fitted], $o->assemblies)]);

try {
    $candidates = array_values(array_filter($service->orders(), static fn (BuildOrder $o): bool => $o->step === 'order_building' && ! $o->kit && $o->assemblies !== []));
} catch (\Throwable $e) {
    echo 'fit-finish-check: übersprungen, kein Fertigungsmodell (' . $e->getMessage() . ")\n";
    exit(0);
}

// D-1611 (Live-Check 80): «In Test →» is a bulk action of «Bau» too, sent with the list's form.
$bulk = (new ReflectionMethod(\TaxmodManufacturing\WordPress\Admin\OrdersPage::class, 'fitFinishBulk'))->invoke(new \TaxmodManufacturing\WordPress\Admin\OrdersPage());
$html = implode('', array_map(static fn (array $ask): string => $ask[1], $bulk));
$pruefe(count($bulk) === 1 && str_contains($html, 'value="' . \TaxmodManufacturing\WordPress\Admin\OrdersPage::BULK_FIT_FINISH . '"')
    && str_contains($html, 'form="taxmod-mf-bulk"'), 'the bulk choice «In Test →» sends the list form');
// Live-Check 81: a required field on the list form, hidden in its shut dialog, stopped «Anwenden» before the dialog opened.
$pruefe(! preg_match('/<input[^>]*name="minutes"[^>]*required/', $html) && ! preg_match('/<input[^>]*required[^>]*name="minutes"/', $html), 'its time field does not block «Anwenden»');

// Refused without the time: nothing written.
if ($service->canPrice() && $candidates !== []) {
    $before = $state($service->order($candidates[0]->id));

    try {
        $service->fitAllAndFinish($candidates[0]->id, $open($candidates[0]), $today, [], null);
        $pruefe(false, 'without the time it is refused');
    } catch (ManufacturingError) {
        $pruefe($state($service->order($candidates[0]->id)) === $before, 'without the time it is refused and nothing is written');
    }
}

foreach ($candidates as $order) {
    $before = $state($order);

    try {
        $done = $service->fitAllAndFinish($order->id, $open($order), $today, [], 60.0);
    } catch (ManufacturingError $e) {
        // A box that lacks a part, or a material without its Kategorie: refused whole — the next order is tried.
        $pruefe($state($service->order($order->id)) === $before, 'refused (' . $e->getMessage() . ') — nothing written for #' . $order->id);
        continue;
    }

    $after = $service->order($order->id);
    $pruefe(min(array_map(static fn (Assembly $a): int => $a->done, $after->assemblies)) === $after->count, 'every board of #' . $order->id . ' completed');
    $pruefe(in_array($done['step'], ['order_test', 'order_done'], true), 'the order stands in «Test» or beyond: ' . $done['step']);
    $pruefe($service->bookingsOf($order->id) !== [], 'its consumption is booked');
    $pruefe(is_int($done['act']), 'one act with a number');

    if (is_int($done['act'])) {
        (new ModelDoor())->undo($done['act']);
        // The undo goes past this service, whose reads are cached; a fresh one reads what the model now holds.
        $pruefe($state((new ManufacturingService())->order($order->id)) === $before, 'one undo takes all of it back');
    }

    echo $bad === 0 ? "fit-finish-check: green\n" : "fit-finish-check: {$bad} failed\n";
    exit($bad === 0 ? 0 : 1);
}

echo "fit-finish-check: übersprungen, kein Auftrag in Bau, dessen Gebinde alles hat\n";
exit($bad === 0 ? 0 : 1);
