<?php declare(strict_types=1);

// Stefan 01.12. 08:36 (RXEF025 in «Projekte › Atari 2600 Cart Reader»): «Aus Bestand wählen» offers the project's places; the row
// the position builds from the chosen stock reads the same places, or it finds none and stays empty.
$staging = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/StagingSection.php');
$service = (string) file_get_contents(__DIR__ . '/../../src/WordPress/ManufacturingService.php');
$fail    = [];

if (! str_contains($staging, 'placesOf([$thing], $project > 0 ? 0 : (int) $order->box, $project)')) {
    $fail[] = 'die übernommene Zeile liest die Plätze ohne das Projekt';
}

if (! str_contains($service, "['things' => \$things, 'except' => \$box, 'within' => \$within]")) {
    $fail[] = 'placesOf gibt das Projekt nicht ans Lager weiter';
}

// D-1619: «Aus Bestand wählen» and «Bestand hinzufügen …» open the one tree dialog, no dialog of their own around it.
if (substr_count($staging, "defined(\\TaxmodStock\\WordPress\\Admin\\MaterialPicker::class . '::OPENS_TREE')") !== 2) {
    $fail[] = 'ein Bestandswähler zeichnet noch einen eigenen Dialog';
}

echo $fail === [] ? "ok\n" : implode("\n", $fail) . "\n";
exit($fail === [] ? 0 : 1);
