<?php declare(strict_types=1);

// Stefan 01.12. 08:36 (RXEF025 in «Projekte › Atari 2600 Cart Reader»): «Aus Bestand wählen» offers the project's places; the row
// the position builds from the chosen stock reads the same places, or it finds none and stays empty.
$staging = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/StagingSection.php');
$service = (string) file_get_contents(__DIR__ . '/../../src/WordPress/ManufacturingService.php');
$fail    = [];

if (! str_contains($staging, 'placesOf([$thing], (int) $order->box, $this->service->projectOfBox($order->box))')) {
    $fail[] = 'die übernommene Zeile liest die Plätze ohne das Projekt';
}

if (! str_contains($service, "['things' => \$things, 'except' => \$box, 'within' => \$within]")) {
    $fail[] = 'placesOf gibt das Projekt nicht ans Lager weiter';
}

echo $fail === [] ? "ok\n" : implode("\n", $fail) . "\n";
exit($fail === [] ? 0 : 1);
