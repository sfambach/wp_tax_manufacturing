<?php declare(strict_types=1);

// Stefan 01.12.: «Projekte» stays in the module — its revisions open «Revisionen», not the model — and lists one entry per line.
$source = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/OrdersPage.php');
$start  = strpos($source, 'private function projectList(');
$end    = strpos($source, 'private function revisionList(');
$body   = substr($source, (int) $start, (int) $end - (int) $start);
$fail   = [];

if (str_contains($body, 'recordUrl(')) {
    $fail[] = 'Projekte verlinkt ins Modell';
}

if (! str_contains($body, "'tab' => 'revisions', 'revision' =>")) {
    $fail[] = 'Revisionen-Link fehlt';
}

if (substr_count($body, "implode('<br>'") !== 2) {
    $fail[] = 'Revisionen und Aufträge nicht untereinander';
}

echo $fail === [] ? "ok\n" : implode("\n", $fail) . "\n";
exit($fail === [] ? 0 : 1);
