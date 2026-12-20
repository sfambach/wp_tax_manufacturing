<?php declare(strict_types=1);
/**
 * D-1611, D-1701 at the boundary (Prüftor scan 08.12.): the ways back of a board's steps and of a pick, at the row, in the bar
 * and in the head — «Bestanden» ← «Zurück in Test» per board, «Verschrotten» ← its Storno (never the undo), «Ins Gebinde
 * umbuchen» ← its Storno. The stock is played by filters here; its own Storno is checked in the stock's stock-check.
 *
 *     php scripts/dev/way-back-check.php [path/to/wordpress]
 *
 * Needs the Taxonomy Modeller and this module active, and a project with a board revision — on a test WordPress run
 * scripts/dev/seed-manufacturing.php once first (WP_ROOT, TAXMOD_ROOT override the paths). Uses the modeller's no-write bracket.
 */

$wordpress = $argv[1] ?? (getenv('WP_ROOT') ?: '/home/user/wordpress');
$modeller  = getenv('TAXMOD_ROOT') ?: '/home/user/wp-taxonomy-modeler';

define('WP_USE_THEMES', false);

require rtrim($wordpress, '/') . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/template.php';
require rtrim($modeller, '/') . '/scripts/dev/lib/no-write.php';
require __DIR__ . '/../../vendor/autoload.php';

use TaxmodManufacturing\Core\Positions;
use TaxmodManufacturing\WordPress\Admin\TestSection;
use TaxmodManufacturing\WordPress\ManufacturingService;

wp_set_current_user(1);

// Live 20.12.: with «Planung überspringen» an order needs a box at create; this check makes orders without one in «Planung».
update_option(\TaxmodManufacturing\WordPress\Admin\SettingsTab::OPTION, ['skip_planning' => false] + (array) get_option(\TaxmodManufacturing\WordPress\Admin\SettingsTab::OPTION, []), false);

$bad    = 0;
$pruefe = static function (bool $ok, string $what) use (&$bad): void {
    echo ($ok ? '  OK   ' : '  FAIL ') . $what . "\n";
    $bad += $ok ? 0 : 1;
};

$service = new ManufacturingService();
$order   = 0;

try {
    $fixture  = (int) (((array) get_option('taxmod_mf_check_fixture', []))['project'] ?? 0);
    $projects = array_keys($service->projects());
    $projects = array_values(array_unique(in_array($fixture, $projects, true) ? [$fixture, ...$projects] : $projects));
} catch (\Throwable $e) {
    echo 'way-back-check: übersprungen, kein Fertigungsmodell (' . $e->getMessage() . ")\n";
    exit(0);
}

foreach ($projects as $project) {
    try {
        $order = $service->create($project, '4', null, '__way-back');
        break;
    } catch (\Throwable) {
        continue;
    }
}

if ($order === 0) {
    echo "way-back-check: übersprungen, kein Projekt mit Bauplan\n";
    exit(0);
}

// The stock, played: 801 passed in stock, 802 passed but sold, 803 scrapped alone, 804+805 scrapped in one Vorgang, 806 in test.
$board = 990001;
$part  = 990002;
$lots  = [
    801 => ['thing' => $board, 'place' => 5, 'quantity' => 1.0, 'state' => 'passed'],
    802 => ['thing' => $board, 'place' => 0, 'quantity' => 0.0, 'state' => 'passed'],
    803 => ['thing' => $board, 'place' => 0, 'quantity' => 0.0, 'state' => 'scrapped'],
    804 => ['thing' => $board, 'place' => 0, 'quantity' => 0.0, 'state' => 'scrapped'],
    805 => ['thing' => $board, 'place' => 0, 'quantity' => 0.0, 'state' => 'scrapped'],
    806 => ['thing' => $board, 'place' => 4, 'quantity' => 1.0, 'state' => 'untested'],
];
$bookings = [
    ['deal' => 71, 'kind' => 'scrap', 'date' => '2026-12-08', 'lines' => [$board => -1.0], 'lots' => [803], 'cancelled' => false],
    ['deal' => 72, 'kind' => 'scrap', 'date' => '2026-12-08', 'lines' => [$board => -2.0], 'lots' => [804, 805], 'cancelled' => false],
    ['deal' => 73, 'kind' => 'transfer', 'date' => '2026-12-07', 'lines' => [$part => 10.0], 'lots' => [700], 'cancelled' => false],
    ['deal' => 74, 'kind' => 'transfer', 'date' => '2026-12-08', 'lines' => [$board => 1.0], 'lots' => [801], 'cancelled' => false],
    ['deal' => 75, 'kind' => 'transfer', 'date' => '2026-12-07', 'lines' => [$part => 5.0], 'lots' => [701], 'cancelled' => true],
];
$calls = [];
$stock = [
    ManufacturingService::TEST_LOTS_FILTER       => static fn (): array => array_map(static fn (array $l): array => $l + ['tested_on' => '2026-12-08', 'note' => ''], $lots),
    ManufacturingService::TEST_RESULT_FILTER     => static fn (): int => 1,
    ManufacturingService::SCRAP_LOTS_FILTER      => static fn (): int => 1,
    ManufacturingService::BOOKINGS_FILTER        => static fn (): array => $bookings,
    ManufacturingService::CANCEL_LOSS_FILTER     => static function (mixed $p, array $a) use (&$calls): int { $calls[] = ['loss', $a['deal']]; return 90; },
    ManufacturingService::CANCEL_TRANSFER_FILTER => static function (mixed $p, array $a) use (&$calls): int { $calls[] = ['transfer', $a['deal']]; return 91; },
    ManufacturingService::TEST_PLACE_FILTER      => static fn (): int => 4,
    'taxmod_stock_move_lots'                     => static function (mixed $p, array $a) use (&$calls): int { $calls[] = ['move', $a['lots'], $a['result'] ?? null]; return 92; },
];

foreach ($stock as $filter => $answer) {
    remove_all_filters($filter);
    add_filter($filter, $answer, 10, 2);
}

$fresh = static fn (): ManufacturingService => new ManufacturingService();

// Status filter of the test list's acts.
$pruefe($fresh()->lotsIn($order, [801, 802, 803, 806], [Positions::DONE]) === [801, 802], 'lotsIn: only the ticked boards in the status the act fits');
$pruefe($fresh()->lotsIn($order, [801, 999], [Positions::TEST]) === [], 'lotsIn: a board of another order or status is dropped');

// The scrap Vorgänge by board.
$pruefe($fresh()->scrapDealsOf($order) === [803 => 71, 804 => 72, 805 => 72], 'scrapDealsOf: each scrapped board → its Vorgang');
$pruefe($fresh()->scrapDealsOf($order, [804, 805, 801]) === [72 => 72], 'scrapDealsOf: two boards of one Vorgang → one Storno');

// «Verschrotten» ← Storno.
$calls = [];
$fresh()->unscrapBoards($order, [803, 805]);
$pruefe($calls === [['loss', 71], ['loss', 72]], 'unscrap: one Storno per Vorgang through taxmod_stock_cancel_loss, no undo');

try {
    $fresh()->unscrapBoards($order, [801]);
    $pruefe(false, 'unscrap of a board that is not scrapped is refused');
} catch (\Throwable) {
    $pruefe(true, 'unscrap of a board that is not scrapped is refused');
}

// «Bestanden» ← «Zurück in Test» per board: only passed boards still in stock, untested at the test place.
$calls = [];

try {
    $fresh()->backToTest($order, current_time('Y-m-d'), [801, 802, 806]);
} catch (\Throwable $e) {
    $pruefe(false, 'backToTest per board ran: ' . $e->getMessage());
}

$move = array_values(array_filter($calls, static fn (array $c): bool => $c[0] === 'move'));
$pruefe(($move[0][1] ?? null) === [801] && ($move[0][2] ?? null) === 'untested', 'backToTest per board: only the passed board in stock moves, untested');

// Picks ← Storno; the boards' own moves are not picks.
$picks = $fresh()->picksOf($order);
$pruefe(array_column($picks, 'deal') === [73, 75], 'picksOf: the Umbuchungen into the box, a board\'s own move left out');
$calls = [];
$fresh()->cancelPicks($order, [73, 74, 75]);
$pruefe($calls === [['transfer', 73]], 'cancelPicks: only the open pick of the order, through taxmod_stock_cancel_transfer');

// The test list: row and bar offer the ways back.
$html = (new TestSection($fresh(), 'taxmod_mf_nonce', 'test'))->render($fresh()->order($order), [], array_map(static fn (array $l): array => $l + ['tested_on' => '', 'note' => ''], $lots), ['building' => 0, 'test' => 1, 'rework' => 0, 'done' => 2, 'scrapped' => 3]);
$pruefe(str_contains($html, 'taxmod-mf-judge-801-back') && ! str_contains($html, 'taxmod-mf-judge-802-back'), 'row: «Zurück in Test» at the passed board in stock, not at the sold one');
$pruefe(str_contains($html, 'taxmod-mf-judge-803-unscrap') && str_contains($html, 'taxmod-mf-judge-804-unscrap'), 'row: «Stornieren» at each scrapped board');
$pruefe(str_contains($html, TestSection::BACK_TEST) && str_contains($html, TestSection::UNSCRAP), 'bar: both ways back as bulk actions');
$pruefe(str_contains($html, 'value="801"') && str_contains($html, 'value="803"') && ! str_contains($html, 'name="selected[]" value="802"'), 'ticks at the boards a way back fits');

echo $bad === 0 ? "way-back-check: green\n" : "way-back-check: {$bad} failed\n";
exit($bad === 0 ? 0 : 1);
