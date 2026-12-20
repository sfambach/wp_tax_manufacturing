<?php declare(strict_types=1);

/**
 * Stefan 19.12.: the order page's lists as tabs (the step's work list first, then «Log»); «Log» is one table of transfers and
 * bookings, each Vorgang on its own; a cut goes back whole as one Storno; what the step does not allow is greyed with its way back.
 *
 *     php scripts/dev/order-log-check.php
 *
 * Reads the source only; needs no WordPress. The stock's Storno of a cut is checked in wp_tax_stock (stock-check E38).
 */

$root    = dirname(__DIR__, 2);
$page    = (string) file_get_contents($root . '/src/WordPress/Admin/OrdersPage.php');
$actions = (string) file_get_contents($root . '/src/WordPress/Admin/OrderActions.php');
$service = (string) file_get_contents($root . '/src/WordPress/ManufacturingService.php');
$script  = (string) file_get_contents($root . '/assets/manufacturing.js');
$red     = 0;

foreach ([
    'the tabs are the modeller\'s record tabs'                              => str_contains($page, 'Screen::recordViews(array_map('),
    'every panel is drawn, the closed ones hidden (the fitting sends «unused» with the head\'s 💾)' => str_contains($page, "(\$slug === \$active ? '' : ' hidden')"),
    'the step\'s work list opens by default'                                 => str_contains($page, "'order_building' => 'fitting',") && str_contains($page, "'order_staging'  => 'stage',"),
    'the head no longer lists «Gebucht» and «Umgebucht»'                    => ! str_contains($page, "'label' => __('Booked', 'taxmod-manufacturing')") && ! str_contains($page, "'label' => __('Transferred', 'taxmod-manufacturing')"),
    'the log is one table of transfers and bookings'                        => str_contains($page, "\$log = \$showPicks || \$showBookings ? \$this->logTable(\$order, \$picks, \$bookings) : '';"),
    'bookings are shown per Vorgang, not netted per day'                    => ! preg_match('/function logTable\(.*?Booked::summary\(/s', $page),
    'cuts show in «Bereitstellung», where they are booked'                  => str_contains($page, "\$showBookings = in_array(\$order->step, ['order_staging', 'order_building',"),
    'a cut is cancelled as one Vorgang, its reservations freed in the same act' => (bool) preg_match('/function cancelCut\(.*?ModelDoor::inAct\(function \(\).*?\$this->release\(\$order, \$held\).*?CANCEL_LOSS_FILTER/s', $service),
    'a cut goes back only while the pieces lie loose (before «Test»)'       => (bool) preg_match("/function cancelCut\(.*?\['order_planned', 'order_staging', 'order_building'\]/s", $service),
    'the cut\'s Storno has its action'                                      => str_contains($actions, '$action === OrdersPage::CANCEL_CUT') && str_contains($page, 'self::CANCEL_CUT, StagingSection::CANCEL_PICK'),
    'what the step does not allow is greyed with its way back'              => str_contains($page, 'disabled: self::builtInWayBack($step)') && str_contains($page, 'disabled: self::bookingWayBack($step)'),
    'an act comes back to the tab it was sent from, unless the step moved'  => str_contains($actions, "\$back['ansicht'] = \$view;") && str_contains($actions, "unset(\$back['ansicht']);"),
    'the page script switches the panels and keeps the address'             => str_contains($script, '[data-taxmod-mf-panel]') && str_contains($script, "searchParams.get('ansicht')"),
    // Earth-e2e 19.12.: «Gebinde leer räumen» takes the parts out of the container, and its Storno brings them back there.
    'emptying the container shows as «−» in the log'                        => str_contains($page, '$out ? -abs($q) : abs($q)'),
    'the Storno of the emptying says the parts are back in the container'  => str_contains($actions, "'emptied_cancelled' : 'pick_cancelled'") && str_contains($page, "'emptied_cancelled' => __("),
] as $what => $green) {
    if (! $green) {
        echo "FAIL {$what}\n";
        $red++;
    }
}

echo $red === 0 ? "order-log-check: green\n" : "order-log-check: {$red} red\n";
exit($red === 0 ? 0 : 1);
