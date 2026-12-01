<?php declare(strict_types=1);
/**
 * A model from a definition file, seeded into a local test WordPress once and found again by its keys (Prüftor 01.12., same
 * pattern as wp_tax_manufacturing #114).
 *
 * ```mermaid
 * flowchart LR
 *   G["site URL local?"] -->|no| X["refuse, write nothing"]
 *   G -->|yes| K["each key: id from the option, the shared roles or the bundled file — still there, in its place?"]
 *   K -->|yes| S["keep"]
 *   K -->|no| C["create from the definition"]
 *   S & C --> O["ids → the module's option; shared keys → the modeller's roles"]
 * ```
 *
 * Nothing is looked up by a fixed id or by a name. Keys marked `shared` (the label, the project) are the same node for every
 * module: they are read from and written to the modeller's shared role map, so the second module's seed finds them. Keys
 * marked `from` belong to another module and are only read from its option; `optional` entries that need them are left out
 * when that module is not seeded.
 */

final class SeedRefused extends RuntimeException
{
}

/** Only a test WordPress on this machine may be seeded. */
function taxmod_seed_guard(): void
{
    $host = strtolower((string) wp_parse_url((string) get_option('siteurl'), PHP_URL_HOST));

    if (! in_array($host, ['localhost', '127.0.0.1'], true)) {
        throw new SeedRefused("Seed refused: the site is «{$host}», not localhost or 127.0.0.1.");
    }

    $admin = get_users(['role' => 'administrator', 'number' => 1, 'fields' => 'ID']);
    wp_set_current_user((int) ($admin[0] ?? 1));
}

/** @return array<string, mixed>|null */
function taxmod_seed_read_node(int $id): ?array
{
    $answer = $id > 0 ? wp_get_ability('taxmod/read-node')?->execute(['node' => $id, 'records' => false, 'used_by' => false]) : null;

    return is_array($answer) && is_array($answer['node'] ?? null) ? $answer : null;
}

/** @param list<array<string, mixed>> $changes @return array<string, int> the new ids by ref */
function taxmod_seed_apply(array $changes): array
{
    $answer = wp_get_ability('taxmod/apply')?->execute(['changes' => $changes]);

    if (! is_array($answer)) {
        throw new SeedRefused('taxmod/apply: ' . (is_wp_error($answer) ? $answer->get_error_message() : 'not available'));
    }

    return array_map('intval', (array) ($answer['refs'] ?? []));
}

/** The data type a class implements, the modeller's own key for it. */
function taxmod_seed_type(string $class): int
{
    global $wpdb;

    $id = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}taxmod_nodes WHERE implemented_by = %s ORDER BY id LIMIT 1", 'Taxmod\\Core\\Model\\Type\\' . $class));

    return $id ?: throw new SeedRefused("No data type {$class}.");
}

/** @return array<int, int> record id → node id of the records of a node */
function taxmod_seed_records(int $node): array
{
    $answer = wp_get_ability('taxmod/read-node')?->execute(['node' => $node, 'compact' => true, 'used_by' => false, 'limit' => 1000]);

    return is_array($answer) ? array_fill_keys(array_map('intval', array_column((array) ($answer['records'] ?? []), 'id')), $node) : [];
}

/**
 * Seeds one module's model.
 *
 * @param string $definition path of the definition file
 * @param string $option     the module's structure option
 * @param string $bundled    path of the module's structure-live.json
 * @return int how many changes were written; 0 on a seeded site
 */
function taxmod_seed_model(string $definition, string $option, string $bundled): int
{
    $definition = json_decode((string) file_get_contents($definition), true, 512, JSON_THROW_ON_ERROR);
    $stored     = get_option($option, []);
    $stored     = is_array($stored) ? $stored : [];
    $live       = json_decode((string) file_get_contents($bundled), true) ?: [];
    $roles      = \Taxmod\WordPress\ModelDoor::roles();
    $candidate  = static fn (string $group, string $key, array $entry): int => (int) ($stored[$group][$key]
        ?? (! empty($entry['shared']) ? $roles->find($group, $key) : null)
        ?? $live[$group][$key] ?? 0);
    $ids        = ['nodes' => [], 'fields' => [], 'values' => []];
    $changes    = [];

    $place = static function (string $at) use (&$ids): int|string {
        [$kind, $name] = explode(':', $at, 2);

        return match ($kind) {
            'branch' => (int) get_option('taxmod_branch_' . $name . '_id', 0) ?: throw new SeedRefused("No modeller branch «{$name}»."),
            'type'   => taxmod_seed_type($name),
            'node'   => $ids['nodes'][$name] ?? throw new SeedRefused("Node «{$name}» is not defined before its use."),
            'value'  => $ids['values'][$name] ?? throw new SeedRefused("Value «{$name}» is not defined before its use."),
            default  => throw new SeedRefused("Unknown place «{$at}»."),
        };
    };

    foreach ($definition['nodes'] as $key => $node) {
        // Another module's node: only read from that module's option, never created here (one place owns each fact).
        if (isset($node['from'])) {
            $theirs = get_option($node['from'], []);
            $id     = (int) (is_array($theirs) ? ($theirs['nodes'][$key] ?? 0) : 0);
            $id > 0 && taxmod_seed_read_node($id) !== null && $ids['nodes'][$key] = $id;
            continue;
        }

        $id    = $candidate('nodes', $key, $node);
        $found = taxmod_seed_read_node($id);
        // A node of the list sits where the definition puts it; one that comes with the modeller needs only to exist.
        $fits  = $found !== null && (! empty($node['existing']) || (int) $found['node']['parent'] === $place($node['parent']));

        if ($fits) {
            $ids['nodes'][$key] = $id;
        } elseif (! empty($node['existing'])) {
            throw new SeedRefused("nodes.{$key} is not in this model; it comes with the modeller's seed.");
        } else {
            $ids['nodes'][$key] = '@n_' . $key;
            $changes[]          = ['op' => 'create_node', 'ref' => 'n_' . $key, 'name' => $node['name'], 'parent' => $place($node['parent'])] + (isset($node['class']) ? ['class' => $node['class']] : []);
        }
    }

    foreach ($definition['fields'] as $key => $field) {
        if (isset($field['from'])) {
            $theirs = get_option($field['from'], []);
            $id     = (int) (is_array($theirs) ? ($theirs['fields'][$key] ?? 0) : 0);
            $id > 0 && $ids['fields'][$key] = $id;
            continue;
        }

        // An optional field whose owner or target is another module's node that is not there is left out.
        try {
            $owner  = $place($field['node']);
            $target = $place($field['target'] ?? 'branch:model');
        } catch (SeedRefused $e) {
            if (! empty($field['optional'])) {
                continue;
            }

            throw $e;
        }

        $id    = $candidate('fields', $key, $field);
        $held  = is_int($owner) ? array_column((array) (taxmod_seed_read_node($owner)['fields'] ?? []), 'declared_at', 'relation_id') : [];

        if ((int) ($held[$id] ?? 0) === $owner) {
            $ids['fields'][$key] = $id;
        } elseif (! empty($field['existing'])) {
            throw new SeedRefused("fields.{$key} is not in this model; it comes with the modeller's seed.");
        } else {
            $ids['fields'][$key] = '@f_' . $key;
            $changes[]           = ['op' => 'add_field', 'ref' => 'f_' . $key, 'node' => $owner, 'name' => $field['name'], 'target' => $target, 'kind' => $field['kind'], 'multiplicity' => $field['multiplicity']];
        }
    }

    foreach ($definition['values'] as $key => $value) {
        $id = $candidate('values', $key, $value);

        if (isset($value['record'])) {
            // A value that is a record (the default place): kept while it is a record of its node.
            $node  = $place($value['record']);
            $fits  = is_int($node) && isset(taxmod_seed_records($node)[$id]);
            $label = (string) ($ids['fields']['label'] ?? throw new SeedRefused('A record value needs the field «label».'));
            $ids['values'][$key] = $fits ? $id : '@v_' . $key;
            $fits || $changes[]  = ['op' => 'create_record', 'ref' => 'v_' . $key, 'node' => $node, 'values' => [$label => $value['name']]];
            continue;
        }

        $parent = $place($value['parent']);
        $found  = is_int($parent) ? taxmod_seed_read_node($id) : null;

        if ($found !== null && (int) $found['node']['parent'] === $parent) {
            $ids['values'][$key] = $id;
        } else {
            $ids['values'][$key] = '@v_' . $key;
            $changes[]           = ['op' => 'create_node', 'ref' => 'v_' . $key, 'name' => $value['name'], 'parent' => $parent, 'class' => $value['class'] ?? 'Constant'];
        }
    }

    if ($changes !== []) {
        $refs = taxmod_seed_apply($changes);

        array_walk_recursive($ids, static function (int|string &$id) use ($refs): void {
            $id = is_string($id) ? ($refs[substr($id, 1)] ?? throw new SeedRefused("The modeller returned no id for {$id}.")) : $id;
        });
    }

    // The option outranks the bundled ids; it is written only when it changes, so a second run writes nothing.
    if ($ids !== array_intersect_key($stored, $ids)) {
        update_option($option, $ids, false);
    }

    // The shared keys go into the modeller's role map, where the next module's seed finds them; a set role is never moved.
    $shared = [];
    foreach (['nodes', 'fields', 'values'] as $group) {
        foreach ($definition[$group] as $key => $entry) {
            if (! empty($entry['shared']) && $roles->find($group, $key) !== $ids[$group][$key]) {
                $shared[$group][$key] = $ids[$group][$key];
            }
        }
    }

    if ($shared !== []) {
        $conflicts = \Taxmod\WordPress\ModelDoor::adoptRoles($shared);
        $conflicts === [] || throw new SeedRefused('Shared roles already point elsewhere: ' . json_encode($conflicts));
    }

    return count($changes);
}
