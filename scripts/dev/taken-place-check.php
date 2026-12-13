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

// D-1619 F2, Stefan 01.12. 13:47: a stand-in near the missing material (one key value «nearest») is offered with its deviation; the
// rest of the group is no longer offered («ganz ohne macht keinen Sinn»).
if (! str_contains($service, 'private function alikeOrNear(array $candidates, bool $choice = false): array') || substr_count($service, '$this->alikeOrNear(') !== 2) {
    $fail[] = 'Gebinde und Lager fragen nicht beide nach nahem Ersatz';
}

// D-1718, Stefan 05.12. (box first): only the box may offer a stand-in differing in one choice («THT allgemein statt radial RM 2 mm»).
if (substr_count($service, '$needed), true)') !== 1 || ! str_contains($service, '$this->alikeOrNear(Staging::candidates($missing, $nodes, $content, $needed), true)')) {
    $fail[] = 'nur die Box darf Ersatz mit abweichender Auswahl anbieten (D-1718)';
}

if (! str_contains($staging, "__('(Ersatz: %1\$s statt %2\$s)', 'taxmod-manufacturing')") || substr_count($staging, '$this->service->deviationOf($line[\'thing\'], $other)') !== 2) {
    $fail[] = 'ein naher Ersatz sagt nicht, worin er abweicht';
}

if (str_contains((string) file_get_contents(__DIR__ . '/../../src/Core/Staging.php'), '$group[$other] = $there;')) {
    $fail[] = 'ohne passenden Ersatz wird wieder die ganze Gruppe angeboten';
}

// Stefan 13.12.: the reference designators (R1, R2 …) have their own column «Bestückung» right after the tick column, on the
// material row; they no longer stand under the material's name.
if (! preg_match('/\[\'\'\],\s*\[\$syllables\(__\(\'Bestückung\', \'taxmod-manufacturing\'\)\)\],\s*(?:\/\/[^\n]*\s*)*\[\$syllables\(__\(\'Material\'/u', $staging)
    || ! str_contains($staging, "array_splice(\$rows[\$i], 1, 0, [\$i === \$from ? \$this->designators(") || str_contains($staging, "implode(', ', \$refs)) . '</span>')")) {
    $fail[] = 'Bestückungsbezeichnungen stehen nicht in eigener Spalte direkt nach dem Haken';
}

echo $fail === [] ? "ok\n" : implode("\n", $fail) . "\n";
exit($fail === [] ? 0 : 1);
