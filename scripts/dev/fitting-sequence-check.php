<?php declare(strict_types=1);

// Stefan 26.12.2026 (card «Ja, Stückliste = Reihenfolge»): the parts list is the one fitting order. Staging, the fitting list
// and step by step show the positions as listed (the board first) and sort by no rule of their own; «Nach Bestückung sortieren»
// stores the order with one write; no node id or name is written in the code.
$root    = __DIR__ . '/../../src';
$staging = (string) file_get_contents($root . '/WordPress/Admin/StagingSection.php');
$orders  = (string) file_get_contents($root . '/WordPress/Admin/OrdersPage.php');
$page    = (string) file_get_contents($root . '/WordPress/Admin/FittingSequencePage.php');
$service = (string) file_get_contents($root . '/WordPress/ManufacturingService.php');
$core    = (string) file_get_contents($root . '/Core/FittingSequence.php');
$fail    = [];

foreach (glob($root . '/WordPress/Admin/*.php') ?: [] as $file) {
    $code = (string) file_get_contents($file);

    if (preg_match('/AssemblyOrder|FittingMethod::sort|FittingSequence::proposal\(/', $code) === 1 && basename($file) !== 'FittingSequencePage.php') {
        $fail[] = basename($file) . ' sortiert selbst statt der Stücklisten-Reihenfolge zu folgen';
    }
}

if (! str_contains($staging, '$isBoard') || ! str_contains($orders, '[...$board, ...array_map(')) {
    $fail[] = 'die Platine steht nicht als erste Zeile (e2e 13.12.)';
}

$start = strpos($service, 'public function reorderPositions(');
$body  = $start === false ? '' : substr($service, $start, (int) strpos($service, "\n    }\n", $start) - $start);

if ($body === '' || substr_count($body, 'modelWrite(') !== 1 || ! str_contains($body, "'op' => 'reorder_values'") || ! str_contains($page, '->reorderPositions(')) {
    $fail[] = '«Nach Bestückung sortieren» speichert nicht mit einem reorder_values';
}

if (! str_contains($service, '$listed    = array_flip($this->positionsOf($revision));')) {
    $fail[] = 'der Vorschlag nimmt Verpackungszeilen als Positionen (reorder_values würde ablehnen)';
}

if (preg_match('/\b\d{5,}\b/', $core . $page . $body) === 1 || preg_match("/'(SMD|THT|Bestückregeln)'/u", $core . $page) === 1) {
    $fail[] = 'Bestück-Reihenfolge nennt Knoten-Ids oder Namen im Code';
}

echo $fail === [] ? "fitting-sequence-check: green\n" : implode("\n", $fail) . "\n";
exit($fail === [] ? 0 : 1);
