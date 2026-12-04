<?php declare(strict_types=1);
/**
 * Manufacturing checks its own right (D-1585 step 3, D-1586): its pages, order actions and the bare board need manufacture,
 * and no old right is left. The right and its role are this module's (D-1632).
 *
 *     php scripts/dev/rights-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller (version: Plugin::MIN_MODELLER) active (WP_ROOT, TAXMOD_ROOT override the paths).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require __DIR__ . '/../../vendor/autoload.php';
require __DIR__ . '/lib/booted.php';

taxmod_mf_require_booted('rights-check');
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';

use Taxmod\WordPress\Rights;
use TaxmodManufacturing\WordPress\ManufacturingRights;

$bad = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$old = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../src', FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() === 'php') {
        $old += preg_match_all('/\'manage_options\'|\bModeller::CAPABILITY\b|Plugin::CAPABILITY\b/', (string) file_get_contents($file->getPathname()));
    }
}
$pruefe($old === 0, "no old right left in src ($old)");

$production = array_values(array_filter((array) apply_filters('taxmod_logistics_pages', []), static fn (array $page): bool => ($page['area'] ?? '') === 'production'));
$pruefe($production !== [], 'manufacturing hangs its pages into the logistics frame');
$pruefe(array_unique(array_column($production, 'capability')) === [ManufacturingRights::MANUFACTURE], 'every page of manufacturing asks manufacture');

Rights::ensureRoles();
$user  = static fn (string $login, string $role): int => (int) wp_insert_user(['user_login' => $login, 'user_pass' => wp_generate_password(), 'role' => $role]);
$maker = $user('__mr_maker', 'taxmod_manufacture');
$stock = $user('__mr_stock', 'taxmod_stock');
$pruefe(user_can($maker, ManufacturingRights::MANUFACTURE) && ! user_can($stock, ManufacturingRights::MANUFACTURE), 'the manufacturing role holds it, the stock role does not');
$pruefe(isset(Rights::all()[ManufacturingRights::MANUFACTURE]) && (Rights::roles()['taxmod_manufacture']['rights'] ?? []) === [Rights::VIEW, Rights::WRITE_DATA, ManufacturingRights::MANUFACTURE, ManufacturingRights::CANCEL], 'D-1632, D-1693: the right and the role Fertigung come from this module, the role keeps cancelling');

// D-1693: cancelling is a right of its own; the ticked ones at once (scrap, refills) need mass change too.
$pruefe(isset(Rights::all()[ManufacturingRights::CANCEL], Rights::all()[ManufacturingRights::BULK]), 'D-1693: the module names «Fertigung stornieren» and, for an older modeller, mass change through taxmod_rights');
$pruefe(user_can($maker, ManufacturingRights::CANCEL) && ! user_can($stock, ManufacturingRights::CANCEL), 'D-1693: the Fertigung role cancels, the stock role does not');
wp_set_current_user($maker);
$pruefe(! ManufacturingRights::mayCancelMany(), 'D-1693: the Fertigung role alone may not cancel the ticked ones at once');
wp_set_current_user((int) (get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID'])[0] ?? 1));
$pruefe(ManufacturingRights::mayCancelMany(), 'D-1693: the administrator may');
$code = (string) file_get_contents(__DIR__ . '/../../src/WordPress/Admin/OrderActions.php');
$pruefe(substr_count($code, 'ManufacturingRights::mayCancelMany()') >= 2 && str_contains($code, 'ManufacturingRights::CANCEL)'), 'D-1693, D-1586: the scrap and refill Storno handlers check the same rights the buttons are drawn with');

echo $bad === 0 ? "\nAll green.\n" : "\n$bad failed.\n";
exit($bad === 0 ? 0 : 1);
