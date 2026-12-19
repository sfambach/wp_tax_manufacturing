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
    if (! preg_match('/AssemblyOrder::sort\(\$(lines|rows),[^;]*\.\.\.\$this->service->assemblyOrder\(/s', $code)) {
        $fail[] = $where . ' sortiert nicht mit der einen Bestück-Reihenfolge';
    }
}

if (! str_contains($core, "in_array(\$thing, \$boards, true) ? 0 : 1, isset(\$ranks[\$thing])")) {
    $fail[] = 'die Platine steht nicht fest vorn (e2e 13.12.)';
}

foreach (['Bereitstellung/Druck' => [$staging, '$this->boards]'], 'Bestückungsliste' => [$orders, "\$row['position'] === 0)))]"]] as $where => [$code, $boards]) {
    if (! str_contains($code, $boards)) {
        $fail[] = $where . ' gibt die Platine nicht als erste Zeile an';
    }
}

$start = strpos($service, 'private function readAssemblyRanks(');
$body  = $start === false ? '' : substr($service, $start, (int) strpos($service, "\n    }\n", $start) - $start);
$loop  = (int) strpos($body, 'foreach ($things as $thing)');

if ($body === '' || $loop === 0 || preg_match('/\$door->|ModelDoor::|->stock\(\)/', substr($body, $loop)) === 1) {
    $fail[] = 'Bestück-Reihenfolge liest je Material aus dem Modell (CD-7)';
}

// Stefan 13.12. «nach Bauteilhöhe»: heights from the Feldkatalog element — its fields in one read, the amounts in one read; no model read in a loop, so the reads are the same for 1 and n nodes (CD-7).
$start   = strpos($service, 'private function readHeights(');
$heights = $start === false ? '' : substr($service, $start, (int) strpos($service, "\n    }\n", $start) - $start);

if ($heights === '' || ! str_contains($heights, "find('nodes', 'height_element')") || ! str_contains($heights, '$door->fieldsPointingAt($element)') || preg_match('/foreach[^\n]*\n[^}]*\$door->/', $heights) === 1
    || substr_count($heights, '$door->amountsOf(') !== 1 || ! str_contains($core, 'isset($heights[$thing]) ? 0 : 1, $heights[$thing] ?? 0.0')) {
    $fail[] = 'innerhalb eines Rangs wird nicht nach Höhe sortiert (Felder in einer Abfrage, eine Mengenabfrage)';
}

if (preg_match('/\b\d{5,}\b/', $core . $body) === 1 || preg_match("/'(SMD|THT|Bestückregeln)'/u", $core . $body) === 1) {
    $fail[] = 'Bestück-Reihenfolge nennt Knoten-Ids oder Namen im Code';
}

if (preg_match('/\b\d{5,}\b/', $heights) === 1) {
    $fail[] = 'Höhe nennt Ids im Code';
}

echo $fail === [] ? "ok\n" : implode("\n", $fail) . "\n";
exit($fail === [] ? 0 : 1);
