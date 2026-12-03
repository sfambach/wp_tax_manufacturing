<?php declare(strict_types=1);

/**
 * D-1667: the parts-list «Anzahl» is read only through {@see \TaxmodManufacturing\Core\PositionCounts} — after the model act it holds
 * a unit value, and `(float)` of the part id would be a need of 149000…. Needs no WordPress; reads the source.
 *
 *     php scripts/dev/position-count-check.php
 */

$src  = dirname(__DIR__, 2) . '/src';
$bad  = [];
$read = 0;

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }

    foreach (file((string) $file) ?: [] as $i => $line) {
        if (! str_contains($line, "field('position_count')")) {
            continue;
        }

        $read++;

        if (! str_contains($line, '$field  = $this->structure()->field(\'position_count\')')) {
            $bad[] = substr((string) $file, strlen($src) + 1) . ':' . ($i + 1);
        }
    }
}

$passed = $bad === [] && $read === 1;
echo ($passed ? '  ok   ' : '  FAIL ') . 'the parts-list quantity is read in one place, through PositionCounts' . ($passed ? '' : ' — ' . ($bad === [] ? "$read readers" : implode(', ', $bad))) . "\n";
echo $passed ? "\nAll checks passed.\n" : "\n1 check(s) FAILED.\n";
exit($passed ? 0 : 1);
