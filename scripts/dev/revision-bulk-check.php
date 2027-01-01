<?php declare(strict_types=1);

// Stefan 01.01.2027: the revisions' list (project page, «Revisionen») offers «Platinenmaterial erzeugen» for the ticked rows, and
// the column «Platine» names the board by its number «M-<id>» as a link instead of «ja».
$root   = __DIR__ . '/../../src/WordPress/Admin';
$orders = (string) file_get_contents($root . '/OrdersPage.php');
$bare   = (string) file_get_contents($root . '/BareBoardPage.php');
$start  = strpos($orders, 'private function revisionList(');
$list   = substr($orders, (int) $start, (int) strpos($orders, 'private function pages(') - (int) $start);
$fail   = [];

foreach (["Bar::bulk('taxmod-mf-revisions'", 'BareBoardPage::bulkActions()', 'BareBoardPage::numberLink(', 'BareBoardPage::bulkNotice(', '$staging->rowAction(', "RevisionStaging::bulkAsk('taxmod-mf-revisions')", 'RevisionStaging::notice('] as $needle) {
    if (! str_contains($list, $needle)) {
        $fail[] = 'Revisionsliste ohne ' . $needle;
    }
}

if (str_contains($list, "__('yes', 'taxmod-manufacturing')")) {
    $fail[] = 'Spalte Platine zeigt noch «ja» statt der Nummer';
}

foreach (["'admin_post_' . self::BULK", "'M-' . \$board", 'ListPage::mayAct(self::bulkActions()', 'ListPage::nonce(self::BULK)'] as $needle) {
    if (! str_contains($bare, $needle)) {
        $fail[] = 'BareBoardPage ohne ' . $needle;
    }
}

// Stefan 01.01.2027 («in die Bereitstellung schieben»): the row sends the orders page's own «create»; the bulk dialog goes
// through the revisions' route, one order per revision.
$stage = (string) file_get_contents($root . '/RevisionStaging.php');

foreach (["'action' => OrdersPage::ACTION", "'do', 'create'", 'primary: true', "'bulk', self::CHOICE", 'createForRevision(', 'releasedOnly('] as $needle) {
    if (! str_contains($stage, $needle)) {
        $fail[] = 'RevisionStaging ohne ' . $needle;
    }
}

if (! str_contains($bare, 'RevisionStaging::handleBulk(')) {
    $fail[] = 'Route der Revisionen reicht «In Bereitstellung» nicht weiter';
}

echo $fail === [] ? "ok\n" : implode("\n", $fail) . "\n";
exit($fail === [] ? 0 : 1);
