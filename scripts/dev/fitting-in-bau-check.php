<?php declare(strict_types=1);

/**
 * Stefan 13.12. on the page «In Bau», statically: each count saves itself through the renderer's autosave (D-854/D-1089) and
 * only the count (never the ticks of the bulk form); the head's act answers a quiet save with JSON; the column «Lagerort»
 * stands between «Material» and «Bedarf»; scrap has its own sign, not the bin.
 */

$page    = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/OrdersPage.php');
$actions = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/OrderActions.php');
$fails   = [];
$check   = static function (bool $ok, string $what) use (&$fails): void {
    if (! $ok) {
        $fails[] = $what;
    }
};

$check(substr_count($page, 'data-taxmod-autosave') === 1, 'exactly one autosave mark on the page');
$check((bool) preg_match('/taxmod-mf-nowrap"\' \. \(\$closed \? \'\' : \' data-taxmod-autosave="on"\'\) \. \'>\' \. \$fit/', $page), 'the mark sits on the count alone');
$check(str_contains($actions, "! empty(\$_POST['taxmod_quiet']) && (\$_POST['do'] ?? '') === 'head'") && str_contains($actions, 'wp_send_json('), 'the head act answers a quiet save with JSON');
$check((bool) preg_match("/\[__\('Material', 'taxmod-manufacturing'\)\], \[__\('Lagerort', 'taxmod-manufacturing'\)\], \[__\('Bedarf \(Teile\)'/", $page), '«Lagerort» between «Material» and «Bedarf»');
$check(str_contains($page, "'Ausschuss buchen', 'taxmod-manufacturing'), \$id, self::ICON_SCRAP"), 'scrap has its own sign');
$check(str_contains($page, "'step' => fmod(\$row['count'], 1.0) === 0.0 ? '1' : 'any'"), 'the count steps by one part (D-1763)');

if ($fails !== []) {
    fwrite(STDERR, "fitting-in-bau-check: FAIL\n- " . implode("\n- ", $fails) . "\n");
    exit(1);
}

echo "fitting-in-bau-check: ok\n";
