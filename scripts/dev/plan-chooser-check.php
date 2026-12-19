<?php declare(strict_types=1);

// Stefan 01.12. «Kein Bauplan gewählt»: the plan choosers in the head are radio groups; one shared name made them one group, so the
// empty chooser unchecked the chosen plan and the 💾 sent none. Each chooser keeps a name of its own.
$orders = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/OrdersPage.php');
$fail   = [];

if (preg_match("/RecordPick::field\\('revisions\\[\\]'/", $orders) === 1) {
    $fail[] = 'Bauplan-Wähler teilen sich den Namen revisions[]';
}

foreach (["'revisions[' . \$i . ']'", 'data-taxmod-follows="\' . esc_attr(implode(\' \', self::planNames('] as $needle) {
    if (! str_contains($orders, $needle)) {
        $fail[] = 'fehlt: ' . $needle;
    }
}

// F54 (Stefan 19.12.): a plan dropped with its trash leaves the list; the empty chooser at the end stays.
$script = (string) file_get_contents(__DIR__ . '/../../assets/manufacturing.js');
if (! str_contains($script, "closest('.taxmod-mf-plan')") || ! str_contains($script, 'event.detail.cleared') || ! str_contains($script, 'lastElementChild !== row')) {
    $fail[] = 'F54: ein entfernter Bauplan verschwindet nicht aus der Liste';
}

// e2e 19.12.: the last plan cannot be dropped (the server refuses none), so its trash is hidden.
if (! str_contains($script, 'trash.hidden = rows.length <= 1')) {
    $fail[] = 'F54: der letzte Bauplan zeigt einen Mülleimer, den der Server ablehnt';
}

echo $fail === [] ? "ok\n" : implode("\n", $fail) . "\n";
exit($fail === [] ? 0 : 1);
