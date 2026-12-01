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
 *   O --> F["fixture project → option taxmod_mf_check_fixture"]
 * ```
 *
 * Nodes, fields and values are found by their Structure key (stored option first, the bundled ids second) and kept only
 * where the local model holds them in the right place; nothing is looked up by a fixed id or by a name. A second run finds
 * everything and writes nothing.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/fertigung/konzept.md §2
 */

use TaxmodManufacturing\Core\OrderChanges;
use TaxmodManufacturing\WordPress\ManufacturingService;

const TAXMOD_MF_FIXTURE_OPTION = 'taxmod_mf_check_fixture';

final class ManufacturingSeedRefused extends RuntimeException
{
}

/** Only a test WordPress on this machine may be seeded (condition 1). */
function taxmod_mf_seed_guard(): void
{
    $host = strtolower((string) wp_parse_url((string) get_option('siteurl'), PHP_URL_HOST));

    if (! in_array($host, ['localhost', '127.0.0.1'], true)) {
        throw new ManufacturingSeedRefused("Seed refused: the site is «{$host}», not localhost or 127.0.0.1.");
    }
}

/**
 * Seeds the model and the fixture.
 *
 * @return array{model: int, fixture: int} how many changes each step wrote; 0 and 0 on a seeded site
 */
function taxmod_mf_seed(): array
{
    taxmod_mf_seed_guard();

    $admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
    wp_set_current_user((int) ($admin[0] ?? 1));

    return ['model' => taxmod_mf_seed_model(), 'fixture' => taxmod_mf_seed_fixture()];
}

/** @return array<string, mixed> */
function taxmod_mf_read_node(int $id): ?array
{
    $answer = $id > 0 ? wp_get_ability('taxmod/read-node')?->execute(['node' => $id, 'records' => false, 'used_by' => false]) : null;

    return is_array($answer) && is_array($answer['node'] ?? null) ? $answer : null;
}

/** @param list<array<string, mixed>> $changes @return array<string, mixed> */
function taxmod_mf_apply(string $ability, array $changes): array
{
    $answer = wp_get_ability($ability)?->execute(['changes' => $changes]);

    if (! is_array($answer)) {
        throw new ManufacturingSeedRefused($ability . ': ' . (is_wp_error($answer) ? $answer->get_error_message() : 'not available'));
    }

    return $answer;
}

function taxmod_mf_seed_model(): int
{
    $definition = json_decode((string) file_get_contents(__DIR__ . '/../seed/manufacturing-model.json'), true, 512, JSON_THROW_ON_ERROR);
    $stored     = get_option(ManufacturingService::STRUCTURE, []);
    $stored     = is_array($stored) ? $stored : [];
    $bundled    = json_decode((string) file_get_contents(__DIR__ . '/../../../structure-live.json'), true) ?: [];
    $candidate  = static fn (string $group, string $key): int => (int) ($stored[$group][$key] ?? $bundled[$group][$key] ?? 0);
    $ids        = ['nodes' => [], 'fields' => [], 'values' => []];
    $changes    = [];

    $place = static function (string $at) use (&$ids): int|string {
        [$kind, $name] = explode(':', $at, 2);

        return match ($kind) {
            'branch' => (int) get_option('taxmod_branch_' . $name . '_id', 0) ?: throw new ManufacturingSeedRefused("No modeller branch «{$name}»."),
            'type'   => taxmod_mf_type('Taxmod\\Core\\Model\\Type\\' . $name),
            'node'   => $ids['nodes'][$name] ?? throw new ManufacturingSeedRefused("Node «{$name}» comes later in the definition."),
            default  => throw new ManufacturingSeedRefused("Unknown place «{$at}»."),
        };
    };

    foreach ($definition['nodes'] as $key => $node) {
        $id    = $candidate('nodes', $key);
        $found = taxmod_mf_read_node($id);
        // A node of the list sits where the definition puts it; one that was there before needs only to exist.
        $fits  = $found !== null && (! empty($node['existing']) || (int) $found['node']['parent'] === $place($node['parent']));

        if ($fits) {
            $ids['nodes'][$key] = $id;
        } elseif (! empty($node['existing'])) {
            throw new ManufacturingSeedRefused("nodes.{$key} is not in this model; it comes with the modeller's seed.");
        } else {
            $ids['nodes'][$key] = '@n_' . $key;
            $changes[]          = ['op' => 'create_node', 'ref' => 'n_' . $key, 'name' => $node['name'], 'parent' => $place($node['parent'])] + (isset($node['class']) ? ['class' => $node['class']] : []);
        }
    }

    foreach ($definition['fields'] as $key => $field) {
        $owner = $place(str_contains($field['node'], ':') ? $field['node'] : 'node:' . $field['node']);
        $id    = $candidate('fields', $key);
        $held  = is_int($owner) ? array_column((array) (taxmod_mf_read_node($owner)['fields'] ?? []), 'declared_at', 'relation_id') : [];

        if ((int) ($held[$id] ?? 0) === $owner) {
            $ids['fields'][$key] = $id;
        } elseif (! empty($field['existing'])) {
            throw new ManufacturingSeedRefused("fields.{$key} is not in this model; it comes with the modeller's seed.");
        } else {
            $ids['fields'][$key] = '@f_' . $key;
            $changes[]           = ['op' => 'add_field', 'ref' => 'f_' . $key, 'node' => $owner, 'name' => $field['name'], 'target' => $place($field['target']), 'kind' => $field['kind'], 'multiplicity' => $field['multiplicity']];
        }
    }

    foreach ($definition['values'] as $key => $value) {
        $choice = $ids['nodes'][$value['choice']];
        $id     = $candidate('values', $key);
        $found  = is_int($choice) ? taxmod_mf_read_node($id) : null;

        if ($found !== null && (int) $found['node']['parent'] === $choice) {
            $ids['values'][$key] = $id;
        } else {
            $ids['values'][$key] = '@v_' . $key;
            $changes[]           = ['op' => 'create_node', 'ref' => 'v_' . $key, 'name' => $value['name'], 'parent' => $choice, 'class' => 'Constant'];
        }
    }

    if ($changes !== []) {
        $refs = (array) (taxmod_mf_apply('taxmod/apply', $changes)['refs'] ?? []);

        array_walk_recursive($ids, static function (int|string &$id) use ($refs): void {
            $id = is_string($id) ? (int) ($refs[substr($id, 1)] ?? throw new ManufacturingSeedRefused("The modeller returned no id for {$id}.")) : $id;
        });
    }

    // Condition 4: the option outranks the bundled ids; it is written only when it changes, so a second run writes nothing.
    if ($ids !== array_intersect_key($stored, $ids)) {
        update_option(ManufacturingService::STRUCTURE, $ids, false);
    }

    return count($changes);
}

/** The data type a class implements, the modeller's own key for it. */
function taxmod_mf_type(string $class): int
{
    global $wpdb;

    $id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}taxmod_nodes WHERE implemented_by = %s ORDER BY id LIMIT 1", $class));

    return $id ?: throw new ManufacturingSeedRefused("No data type {$class}.");
}

/**
 * The check project: one board, one revision, two positions on one part (condition 4: found by its option, never by name).
 *
 * @return int how many changes were written
 */
function taxmod_mf_seed_fixture(): int
{
    $service = new ManufacturingService();
    $s       = $service->structure();
    $kept    = get_option(TAXMOD_MF_FIXTURE_OPTION, []);

    // Kept only while the project still reaches a revision through a board, as an order needs it.
    if (is_array($kept) && isset($kept['project']) && array_key_exists((int) $kept['project'], $service->projects())
        && (new OrderChanges($s))->revisionsOf((int) $kept['project'], $service->table('project'), $service->table('board')) !== []) {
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

    // The part node is the modeller's own; a label field it does not have is left off rather than refused.
    if (! array_key_exists((int) $label, (array) array_column((array) (taxmod_mf_read_node($partNode)['fields'] ?? []), 'name', 'relation_id'))) {
        $changes[0]['values'] = [];
    }

    $refs = (array) (taxmod_mf_apply('taxmod/apply', $changes)['refs'] ?? []);

    update_option(TAXMOD_MF_FIXTURE_OPTION, array_map('intval', array_intersect_key($refs, array_flip(['part', 'revision', 'board', 'project']))), false);

    return count($changes);
}
