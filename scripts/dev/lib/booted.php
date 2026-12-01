<?php declare(strict_types=1);
/**
 * Whether this module booted at all: below its modeller version it registers nothing, and every boundary check would turn
 * red for the set-up, not for what it checks (Prüftor 01.12.: act 4 and rights 2 red on a test WordPress).
 *
 * Says «nichts geprüft» with the modeller that was loaded, and exits 2 — never a red that is only the set-up.
 */

use TaxmodManufacturing\WordPress\Plugin;

function taxmod_mf_require_booted(string $check): void
{
    if (! defined('TAXMOD_MANUFACTURING_VERSION')) {
        echo "{$check}: nichts geprüft, Fertigung ist in diesem WordPress nicht aktiv\n";
        exit(2);
    }

    $loaded = class_exists(\Taxmod\WordPress\Plugin::class, false) ? \Taxmod\WordPress\Plugin::VERSION : null;

    if ($loaded !== null && version_compare($loaded, Plugin::MODELLER_VERSION, '>=')) {
        return;
    }

    $from = $loaded === null ? 'kein Modeller geladen' : 'Modeller ' . $loaded . ' aus ' . dirname((new ReflectionClass(\Taxmod\WordPress\Plugin::class))->getFileName(), 3);
    echo "{$check}: nichts geprüft, Fertigung nicht gestartet ({$from}; braucht ab " . Plugin::MODELLER_VERSION . ")\n";
    exit(2);
}
