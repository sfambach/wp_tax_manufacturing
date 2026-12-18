<?php declare(strict_types=1);
/**
 * The manufacturing model and one check project for a test WordPress, so the boundary checks run on a model instead of
 * being skipped (Prüftor 01.12., five conditions).
 *
 * ```mermaid
 * flowchart LR
 *   G["site URL local?"] -->|no| X["refuse, write nothing"]
 *   G -->|yes| K["each Structure key: stored id still there and in its place?"]
 *   K -->|yes| S["keep"]
 *   K -->|no| C["create from seed/manufacturing-model.json"]
 *   S & C --> O["ids → option taxmod_manufacturing_structure"]
 *   O --> F["fixture: project, box with every part, order in «Bau» → option taxmod_mf_check_fixture"]
 * ```
 *
 * The model goes through lib/seed-model.php: found by Structure key, label and project shared with the stock seed through
 * the modeller's roles, the stock's own keys only read from its option. The box and its stock are booked through the stock
 * module's service, so the stock keeps every fact of its own; without a seeded stock the fixture stops at the project.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/fertigung/konzept.md §2
 */

require_once __DIR__ . '/seed-model.php';

use TaxmodManufacturing\Core\OrderChanges;
use TaxmodManufacturing\WordPress\ManufacturingService;

const TAXMOD_MF_FIXTURE_OPTION = 'taxmod_mf_check_fixture';

/**
 * Seeds the model and the fixture.
 *
 * @return array{model: int, fixture: int} how many changes each step wrote; 0 and 0 on a seeded site
 */
function taxmod_mf_seed(): array
{
    taxmod_seed_guard();

    return ['model' => taxmod_mf_seed_model(), 'fixture' => taxmod_mf_seed_fixture()];
}

function taxmod_mf_seed_model(): int
{
    return taxmod_seed_model(__DIR__ . '/../seed/manufacturing-model.json', ManufacturingService::STRUCTURE, __DIR__ . '/../../../structure-live.json');
}

/**
 * The check project: one board, one revision, two positions on one part; then, where the stock is seeded, a box of the
 * project holding every part and an order in «Bau» on it. Found by its option, never by name.
 *
 * @return int how many changes were written
 */
function taxmod_mf_seed_fixture(): int
{
    $kept    = get_option(TAXMOD_MF_FIXTURE_OPTION, []);
    $kept    = is_array($kept) ? array_map('intval', $kept) : [];
    $written = taxmod_mf_seed_project($kept);

    return $written + taxmod_mf_seed_order($kept);
}

/** @param array<string, int> $kept */
function taxmod_mf_seed_project(array &$kept): int
{
    $service = new ManufacturingService();
    $s       = $service->structure();

    // Kept only while the project still reaches a revision through a board, as an order needs it.
    if (isset($kept['project']) && array_key_exists($kept['project'], $service->projects())
        && (new OrderChanges($s))->revisionsOf($kept['project'], $service->table('project'), $service->table('board')) !== []) {
        return 0;
    }

    $partNode = (new \Taxmod\WordPress\ModelDoor())->targetOf($s->field('position_part'));
    $label    = (string) $s->field('label');
    $position = static fn (string $ref, int $count): array => [$ref => [
        (string) $s->field('position_part')  => '@part',
        (string) $s->field('position_count') => (string) $count,
        (string) $s->field('position_ref')   => $ref,
    ]];
    $changes  = [
        ['op' => 'create_record', 'ref' => 'part', 'node' => $partNode, 'values' => [$label => '__Prüfteil']],
        ['op' => 'create_record', 'ref' => 'revision', 'node' => $s->node('board_revision'), 'values' => [
            $label                                   => '__Prüfrevision',
            (string) $s->field('revision_positions') => $position('R1', 1) + $position('R2', 2),
        ]],
        ['op' => 'create_record', 'ref' => 'board', 'node' => $s->node('board'), 'values' => [$label => '__Prüfplatine', (string) $s->field('board_revisions') => ['values' => ['@revision']]]],
        ['op' => 'create_record', 'ref' => 'project', 'node' => $s->node('project'), 'values' => [$label => '__Prüfprojekt', (string) $s->field('project_boards') => ['values' => ['@board']]]],
    ];

    $kept = taxmod_seed_apply($changes);
    update_option(TAXMOD_MF_FIXTURE_OPTION, $kept, false);

    return count($changes);
}

/**
 * The box of the check project with the 3 pieces one board needs, and an order in «Bau» on it (fit-finish-check, scrap-check).
 *
 * @param array<string, int> $kept
 */
function taxmod_mf_seed_order(array &$kept): int
{
    $service = new ManufacturingService();

    if (! class_exists(\TaxmodStock\WordPress\StockService::class) || ! $service->structure()->hasField('order_box')) {
        return 0;
    }

    try {
        $order = isset($kept['order']) ? $service->order($kept['order']) : null;
    } catch (\Throwable) {
        $order = null;
    }

    if ($order !== null && $order->step === 'order_building' && $order->box === ($kept['box'] ?? -1)) {
        return 0;
    }

    try {
        return taxmod_mf_seed_box_and_order($kept);
    } catch (\TaxmodStock\Core\StockError | \TaxmodManufacturing\Core\ManufacturingError $e) {
        throw new SeedRefused('The box or the order could not be set up — is the stock seeded (seed-stock.php)? ' . $e->getMessage(), 0, $e);
    }
}

/** @param array<string, int> $kept */
function taxmod_mf_seed_box_and_order(array &$kept): int
{
    $stock   = new \TaxmodStock\WordPress\StockService();
    $today   = current_time('Y-m-d');
    $home    = $stock->structure()->value('location_default');
    $box     = (int) ($stock->createPlace('__Prüfgebinde', $home, true, $kept['project'], true)['refs']['ort'] ?? 0);
    $stock->bookInventory([new \TaxmodStock\Core\InventoryRow($kept['part'], null, '__Prüfteil', '3', null, '')], $today, '__Prüfbestand');
    $stock   = new \TaxmodStock\WordPress\StockService();
    $lot     = (int) ($stock->ledger()->lotsOf($kept['part'])[0] ?? 0);
    $stock->moveLot($lot, (int) array_key_first($stock->ledger()->placesOf($lot)), $box, '3', $today, '__Prüfbestand ins Gebinde');

    $service = new ManufacturingService();
    $id      = $service->create($kept['project'], '1', $box, '__Prüfauftrag');
    $acts    = 4;

    // D-1766: with «Planung überspringen» on, create() already starts in «Bereitstellung»; only the steps still ahead are set.
    foreach (['order_staging', 'order_building'] as $step) {
        $now = $service->order($id)->step;

        if ($step === 'order_staging' && $now !== 'order_planned') {
            continue;
        }

        if ($service->structure()->hasValue($step) && $now !== $step) {
            $service->setStep($id, $step, $today);
            ++$acts;
        }
    }

    $kept = ['box' => $box, 'order' => $id] + $kept;
    update_option(TAXMOD_MF_FIXTURE_OPTION, $kept, false);

    return $acts;
}
