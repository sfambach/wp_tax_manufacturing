<?php declare(strict_types=1);

// F56 (Stefan 19.12. «Bedarf zurücknehmen ist aktuell nur in den Massenaktionen … hinter jeder Position, die schon abgedeckt ist»,
// «das Lager hat die Buchung abgelehnt»): the material row carries its ways back once covered, a reservation in the container can
// be lifted on its row, and a ticked material without registered demand is told so instead of a refusal.
$staging = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/StagingSection.php');
$actions = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/OrderActions.php');
$page    = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/OrdersPage.php');
$fail    = [];

if (! str_contains($staging, '. $this->waysBack($line)') || ! preg_match('/function waysBack\(.*?self::WITHDRAW.*?self::RELEASE/s', $staging)) {
    $fail[] = 'F56: die Materialzeile hat keinen Rückweg (Bedarf zurücknehmen / Reservierung aufheben)';
}

if (! str_contains($staging, "'reserved_box' => (\$this->service->canRelease() ? \$this->rowAction(self::RELEASE")) {
    $fail[] = 'F56: «reserviert, im Gebinde» hat keinen Rückweg an der Zeile';
}

if (! str_contains($staging, "\$this->service->transferUrl(\$source['thing'])")) {
    $fail[] = 'F56: «reserviert, im Gebinde» hat keinen Umbuchen-Knopf';
}

if (! str_contains($actions, "explode(',', \$row)")) {
    $fail[] = 'F56: der Zeilenknopf gibt nicht alle Reservierungen des Materials frei';
}

if (! str_contains($actions, "'nothing_to_withdraw'") || ! str_contains($page, "'nothing_to_withdraw' =>")) {
    $fail[] = 'F56: Material ohne angemeldeten Bedarf endet als Ablehnung des Lagers';
}

echo $fail === [] ? "ok\n" : implode("\n", $fail) . "\n";
exit($fail === [] ? 0 : 1);
