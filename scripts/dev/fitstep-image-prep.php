<?php declare(strict_types=1);

/**
 * Gesamttest 2.0 run 7, point 3 (item 62 «Zoom auf das Platinenbild»): on a TEST system (Earth Slot 4), give the board revision
 * of the first order «In Bau» a picture when it has none, so the fitting step shows it and opens it whole. Writes to the test
 * system's model — never run it on the live site. Without --yes it only names what it would do.
 *
 *     wp eval-file scripts/dev/fitstep-image-prep.php [--yes]   (inside the Slot 4 container)
 *     php scripts/dev/fitstep-image-prep.php path/to/wordpress [--yes]
 */

$args = array_slice($argv ?? [], 1);

if (! defined('ABSPATH')) {
    $root = $args[0] ?? '';

    if ($root === '' || ! is_readable($root . '/wp-load.php')) {
        fwrite(STDERR, "Pass the WordPress folder, or run with wp eval-file.\n");
        exit(2);
    }

    define('WP_USE_THEMES', false);
    require $root . '/wp-load.php';
}

if (str_contains((string) home_url(), 'fambach.net')) {
    fwrite(STDERR, "Refused: this is the live site.\n");
    exit(2);
}

$yes = in_array('--yes', $args, true);
wp_set_current_user(1);

$service = new \TaxmodManufacturing\WordPress\ManufacturingService();
$s       = $service->structure();
$order   = null;

if (! $s->hasField('images')) {
    echo "The model has no field «Bilder» at the board revisions (fields.images): nothing to show.\n";
    exit(1);
}

foreach ($service->orders() as $candidate) {
    if ($candidate->step === 'order_building' && $candidate->assemblies !== []) {
        $order = $candidate;
        break;
    }
}

if ($order === null) {
    echo "No order «In Bau» with an assembly: start one first (Fertigung › Bereitstellung › «In Bau»).\n";
    exit(1);
}

$revision = (int) $order->assemblies[0]->revision;

if ($service->revisionImage($revision) !== '') {
    echo "Order #{$order->id}: revision #$revision has a picture already — open «Bestücken» there.\n";
    exit(0);
}

if (! $yes) {
    echo "Order #{$order->id}: revision #$revision has no picture. Run again with --yes to give it a test picture.\n";
    exit(0);
}

// A plain test picture, 1200×800, drawn here: no file from outside.
$image = imagecreatetruecolor(1200, 800);
imagefill($image, 0, 0, imagecolorallocate($image, 20, 90, 40));
imagestring($image, 5, 40, 40, 'Slot 4 test board picture - revision ' . $revision, imagecolorallocate($image, 255, 255, 255));
$file = wp_upload_dir()['path'] . '/slot4-board-' . $revision . '.png';
imagepng($image, $file);
require_once ABSPATH . 'wp-admin/includes/image.php';
$id = wp_insert_attachment(['post_title' => 'Slot 4 test board ' . $revision, 'post_mime_type' => 'image/png', 'post_status' => 'inherit'], $file);
wp_update_attachment_metadata($id, wp_generate_attachment_metadata($id, $file));

$done = (new \Taxmod\WordPress\ModelDoor())->write([['op' => 'set_values', 'record' => (string) $revision, 'values' => [(string) $s->field('images') => 'media:' . $id]]]);
echo "Order #{$order->id}: revision #$revision now shows picture #$id — " . wp_json_encode($done['applied'] ?? $done) . "\n";
