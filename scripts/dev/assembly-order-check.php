<?php declare(strict_types=1);

// D-1761/D-1762 (Prüftor 13.12., PR-9): staging, the fitting list and the printed pick list (the staging table) sort with the one
// fitting order of the «Bestückregeln»; without rules the order stays; the reads do not grow with the materials (CD-7); no node id
// or name is written in the code.
$root    = __DIR__ . '/../../src';
$staging = (string) file_get_contents($root . '/WordPress/Admin/StagingSection.php');
$orders  = (string) file_get_contents($root . '/WordPress/Admin/OrdersPage.php');
$service = (string) file_get_contents($root . '/WordPress/ManufacturingService.php');
$core    = (string) file_get_contents($root . '/Core/AssemblyOrder.php');
$fail    = [];

foreach (['Bereitstellung/Druck' => $staging, 'Bestückungsliste' => $orders] as $where => $code) {
    if (! preg_match('/AssemblyOrder::sort\(\$(lines|rows),[^;]*\$this->service->assemblyRanks\(/s', $code)) {
        $fail[] = $where . ' sortiert nicht mit der einen Bestück-Reihenfolge';
    }
}

if (! str_contains($core, 'if ($ranks === []) {' . "\n" . '            return array_values($items);')) {
    $fail[] = 'ohne Bestückregeln bleibt die Reihenfolge nicht wie sie war';
}

$start = strpos($service, 'private function readAssemblyRanks(');
$body  = $start === false ? '' : substr($service, $start, (int) strpos($service, "\n    }\n", $start) - $start);
$loop  = (int) strpos($body, 'foreach ($things as $thing)');

if ($body === '' || $loop === 0 || preg_match('/\$door->|ModelDoor::|->stock\(\)/', substr($body, $loop)) === 1) {
    $fail[] = 'Bestück-Reihenfolge liest je Material aus dem Modell (CD-7)';
}

if (preg_match('/\b\d{5,}\b/', $core . $body) === 1 || preg_match("/'(SMD|THT|Bestückregeln)'/u", $core . $body) === 1) {
    $fail[] = 'Bestück-Reihenfolge nennt Knoten-Ids oder Namen im Code';
}

echo $fail === [] ? "ok\n" : implode("\n", $fail) . "\n";
exit($fail === [] ? 0 : 1);
