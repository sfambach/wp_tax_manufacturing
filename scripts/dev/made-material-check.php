<?php declare(strict_types=1);
/**
 * D-1600: a board revision's page in Fertigung offers «Fertigmaterial erzeugen» (and «Kit-Material erzeugen» where the model knows
 * the art), only to who may manufacture, and the material made is the one the first finished piece would get.
 *
 *     php scripts/dev/made-material-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller (version: Plugin::MIN_MODELLER) and the stock module active (WP_ROOT, TAXMOD_ROOT override the paths).
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use Taxmod\WordPress\Rights;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\WordPress\Admin\MadeMaterialPage;
use TaxmodManufacturing\WordPress\ManufacturingService;

$bad = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

wp_set_current_user(1);
$service = new ManufacturingService();

if (! $service->canReceive() || ! $service->structure()->hasNode('board_revision')) {
    echo "  SKIP the model has no assembled material here\n";
    exit(0);
}

$labels  = array_column(MadeMaterialPage::actions(1), 'label');
$pruefe(in_array('Fertigmaterial erzeugen', $labels, true), 'a revision offers «Fertigmaterial erzeugen»');
$pruefe(in_array('Kit-Material erzeugen', $labels, true) === $service->canKit(), '«Kit-Material erzeugen» only where the model knows the art «Kit»');
// Stefan 01.12.: process buttons live in the Logistik module, never at the record in the model.
$pruefe(apply_filters('taxmod_record_actions', [], $service->structure()->node('board_revision'), 1) === [], 'no button at the record in the model');

Rights::ensureRoles();
wp_set_current_user((int) wp_insert_user(['user_login' => '__mm_stock', 'user_pass' => wp_generate_password(), 'role' => 'taxmod_stock']));
$pruefe(MadeMaterialPage::actions(1) === [], 'no button for who may not manufacture');
wp_set_current_user(1);

try {
    $service->makeMadeMaterial(0, null, false);
    $pruefe(false, 'a record that is no revision is refused');
} catch (ManufacturingError $error) {
    $pruefe($error->reason === 'not_a_revision', 'a record that is no revision is refused');
}

echo $bad === 0 ? "\nAll green.\n" : "\n$bad failed.\n";
exit($bad === 0 ? 0 : 1);
