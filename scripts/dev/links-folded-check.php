<?php declare(strict_types=1);

// Stefan 31.12.2026 (Auftrag 87247): the project's links in the order head are folded behind their count on every stage;
// the plans («Pläne») stay open. One head (headForm) serves all stages, so the fold lives in jumpRows() only.
$source = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/OrdersPage.php');
$start  = strpos($source, 'public static function jumpRows(');
$end    = strpos($source, 'private function planRows(');
$body   = substr($source, (int) $start, (int) $end - (int) $start);
$plans  = substr($source, (int) $end, 4000);
$fail   = [];

if (! str_contains($body, '<details class="taxmod-mf-links"><summary>')) {
    $fail[] = 'Links nicht eingeklappt';
}

if (str_contains($plans, '<details')) {
    $fail[] = 'Pläne eingeklappt';
}

if (substr_count($source, 'self::jumpRows(') !== 1 || substr_count($source, '$this->headForm(') !== 1) {
    $fail[] = 'Kopf nicht mehr einheitlich (headForm/jumpRows mehrfach)';
}

echo $fail === [] ? "ok\n" : implode("\n", $fail) . "\n";
exit($fail === [] ? 0 : 1);
