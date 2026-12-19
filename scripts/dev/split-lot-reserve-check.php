<?php declare(strict_types=1);

/**
 * F58 (e2e 19.12., order 96052): a lot split between the box and the stock, reserved at the stock, reads «reserviert» there —
 * the order's reservation lines are narrowed to the place the stock reports, before anything counts or lays them.
 *
 *     php scripts/dev/split-lot-reserve-check.php
 *
 * Reads the source only; needs no WordPress. The behaviour is in tests/Core/StagingTest.php.
 */

$root    = dirname(__DIR__, 2);
$service = (string) file_get_contents($root . '/src/WordPress/ManufacturingService.php');
$staging = (string) file_get_contents($root . '/src/Core/Staging.php');
$red     = 0;

foreach ([
    'the stock\'s reservation lines are narrowed once, where they are read' => str_contains($service, '??= self::withTheirPlace(apply_filters(self::RESERVATIONS_FILTER'),
    'each line keeps only the place it was taken at'                        => str_contains($service, "\$answer[\$order][\$i]['places'] = Staging::placesOf(\$line);"),
    'the place counts only while the lot still holds the pieces there'      => str_contains($staging, "public static function placesOf(array \$line): array") && str_contains($staging, "(\$places[\$place] ?? 0.0) + 1e-9 >= (float) (\$line['quantity'] ?? 0)"),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "split-lot-reserve-check: green\n" : "split-lot-reserve-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
