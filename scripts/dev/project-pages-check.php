<?php declare(strict_types=1);

// Stefan 01.12. «Projektverwaltung im Logistik-Modul»: project and revision open on Fertigung's pages, the process buttons stand
// there, and no module of this plugin hangs a button at a record in the model.
$root = __DIR__ . '/../../src';
$read = static fn (string $file): string => (string) file_get_contents($root . '/' . $file);
$fail = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
    if (str_contains((string) file_get_contents((string) $file), "'taxmod_record_actions'")) {
        $fail[] = 'Knopf am Modell-Satz: ' . basename((string) $file);
    }
}

$pages = $read('WordPress/Admin/ProjectPages.php');

foreach (['BareBoardPage::action(', 'MadeMaterialPage::actions(', 'REVISION_ACTIONS_FILTER', "'taxmod_record_editor'"] as $needle) {
    if (! str_contains($pages, $needle)) {
        $fail[] = 'Revisionsseite ohne ' . $needle;
    }
}

$plugin = $read('WordPress/Plugin.php');

foreach (["\$is('project')", "\$is('board_revision')"] as $needle) {
    if (! str_contains($plugin, $needle)) {
        $fail[] = 'Satzlink öffnet nicht in Fertigung: ' . $needle;
    }
}

$orders = $read('WordPress/Admin/OrdersPage.php');
$start  = strpos($orders, 'private function revisionList(');
$end    = strpos($orders, 'private function pages(');
$list   = substr($orders, (int) $start, (int) $end - (int) $start);

if (str_contains($list, 'recordUrl(')) {
    $fail[] = 'Revisionen verlinkt ins Modell';
}

echo $fail === [] ? "ok\n" : implode("\n", $fail) . "\n";
exit($fail === [] ? 0 : 1);
