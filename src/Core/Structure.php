<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Where the manufacturing records live in the model: node, field and value ids, read from one option.
 *
 * The module never names a node by its label (code standard: no special-casing by name); every id it reads or writes
 * comes from here. `structure-live.json` holds the ids of fambach.net.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/fertigung/konzept.md §2
 */
final class Structure
{
    /** The model the module stands on: projects, their boards, the boards' revisions and the revisions' positions (D-1139). */
    public const BASE_NODES = ['project', 'board', 'board_revision', 'bom_position'];

    public const BASE_FIELDS = ['label', 'project_boards', 'board_revisions', 'revision_positions', 'position_part', 'position_count'];

    /** D-1142: the build order and its assemblies, one per board revision. */
    public const OWN_NODES = ['order', 'assembly', 'fitting'];

    public const OWN_FIELDS = [
        'order_project', 'order_count', 'order_status', 'order_assemblies',
        'assembly_revision', 'assembly_unused',
        // D-1146: on how many boards a position is fitted, as parts of the assembly.
        'assembly_fitted', 'fitting_position', 'fitting_pieces',
    ];

    /** The steps of an order and of an assembly, in their order of the process. */
    public const ORDER_STEPS = ['order_planned', 'order_building', 'order_done', 'order_cancelled'];

    /** D-1300: the process an order runs through; «Bereitstellung» and «Test» (D-1419) are optional until the model has them. */
    public const PROCESS = ['order_planned', 'order_staging', 'order_building', 'order_test', 'order_done', 'order_failed', 'order_cancelled'];

    public const ASSEMBLY_STEPS = ['build_open', 'build_parts', 'build_assembled', 'build_tested', 'build_done'];

    // D-1143: the assembled board as a material of its own, one record per revision.
    // D-1261: the hardware branch, whose groups (Sparten) hold the assembled boards.
    // D-1572: «Platinen», the bare boards as material, each pointing at its revision.
    private const OPTIONAL_NODES = ['location', 'assembled', 'lager', 'hardware', 'check_step', 'systems', 'bare_board',
        // D-1598: the assembly variants a revision names.
        'variant',
        // D-1618: a revision's packaging lines.
        'packing_position',
        // D-1642: the demands of a position, its parts.
        'demand'];

    private const OPTIONAL_FIELDS = ['order_shortage_reason', 'order_box', 'order_workplace', 'order_started', 'order_finished', 'order_note', 'assembly_note', 'assembly_tested', 'assembly_done',
        // D-1464: the assembly's own status falls away with «Fehlgeschlagen» at the order (Teil 1b, A1 removes the field).
        'assembly_status',
        // D-1460: «Systeme» at the plan (proposal) and at the hardware record (copied once at the first completion).
        'board_systems', 'hardware_systems',
        // D-954: the column «Best.» of a parts list and the reference designators; D-1030: the project a box belongs to.
        'position_fitting', 'position_ref', 'location_project', 'assembled_revision',
        // D-1178: the pins a socket strip loses at each cut, on the material's stock record.
        'lager_thing', 'lager_cut_loss',
        // Stiftleisten in whole strips: a strip is counted in pins only where its Lager record names a pack (D-1178).
        'lager_pack_content',
        // D-1300: the wished date of an order; D-1304: the test steps at a revision.
        'order_due', 'revision_checks', 'check_instruction', 'check_firmware',
        // D-1393/D-1398: the pins of one piece at a BOM line (a unit value) and the amount field of a unit value.
        'position_poles', 'unit_amount',
        // D-1566: the pins of the part itself — a strip already cut to the position's length counts in pieces.
        'part_poles',
        // D-1724: the rows of a strip — a 2×n piece can be made of single strips.
        'part_rows',
        // D-1428: the art of an order and of its result material — «Bestücken» or «Kit».
        'order_art', 'assembled_art',
        // D-1475: the order's stopwatch — the minutes summed and since when it runs.
        'order_worked', 'order_running',
        // D-1625: the test time with its stopwatch, open in «Test».
        'order_test_worked', 'order_test_running',
        // D-1572: the bare board's revision («für Revision») and the pictures, which «Platinenmaterial erzeugen» takes over.
        'bare_board_revision', 'images',
        // D-1598: a revision's variants, a position's variant and the variant an assembly builds.
        'variant_name', 'revision_variants', 'position_variant', 'assembly_variant',
        // Stefan 01.01.2027: the assembly variant a finished material is of — one material per variant.
        'assembled_variant',
        // Stefan 01.01.2027 (Nomenklatur «1-B2.1»): the correction of an assembly variant — a number at the variant, 0/none = none.
        'variant_correction',
        // D-1618: a revision's packaging — material, quantity (a unit value) and the arts of order it is for.
        'revision_packing', 'packing_part', 'packing_count', 'packing_art',
        // D-1642: a position's demands — the key field, the rule and an optional value in the base unit.
        'position_demands', 'demand_field', 'demand_rule', 'demand_value',
        // D-1737: the other materials a position allows.
        'position_alternatives',
        // Stage 1.4, Frage 6: how a position is fitted — by hand or reflow (Stefan 23.12. «Ja, je Position»).
        'position_method',
        // D-1652: the positions fitted later; D-1653: those the finished boards are delivered without.
        'assembly_later', 'assembly_not_supplied',
        // Stefan 06.12.: the project's posts and links (media records: address and caption), the jump from an order to them.
        'project_posts', 'project_links', 'medium_address', 'medium_label',
        // Stefan 24.12.: schematic and assembly plan from the revision's «Quellen» (D-999) — address, file and category of a source.
        'revision_sources', 'source_website', 'source_file', 'source_category',
        // Stefan 2026-12-30: the revision's version, to point the project's repository at its tag.
        'revision_version',
        // Stefan 2027-01-01: the revision's head shows its description; the old hand-kept «Status» (D-1463) is only hidden there.
        'description', 'revision_status'];

    /** D-954: the «Best.» values that matter here — «optional» may be left out, «nein» is never needed. */
    private const OPTIONAL_VALUES = ['fitting_optional', 'fitting_no', 'fitting_external', 'order_staging', 'order_test', 'art_fitting', 'art_kit', 'order_failed', 'method_hand', 'method_reflow', 'method_none',
        // Stefan 24.12.: the source categories «Schaltplan» and «Bestückungsplan».
        'category_schematic', 'category_assembly',
        // Stefan 01.01.2027: the source category «Gerber», offered where a board is ordered.
        'category_gerber',
        // Stefan 2026-12-30: the project's original page and repository, shown among a revision's sources.
        'category_original', 'category_repository'];

    /**
     * @param array<string, int> $nodes
     * @param array<string, int> $fields
     * @param array<string, int> $values
     */
    private function __construct(private readonly array $nodes, private readonly array $fields, private readonly array $values)
    {
    }

    /** @param array<string, mixed> $raw the decoded JSON or the stored option */
    public static function fromArray(array $raw): self
    {
        return new self(
            self::ids($raw, 'nodes', [...self::BASE_NODES, ...self::OWN_NODES, ...self::OPTIONAL_NODES]),
            self::ids($raw, 'fields', [...self::BASE_FIELDS, ...self::OWN_FIELDS, ...self::OPTIONAL_FIELDS]),
            self::ids($raw, 'values', [...self::ORDER_STEPS, ...self::ASSEMBLY_STEPS, ...self::OPTIONAL_VALUES]),
        );
    }

    /**
     * The stored ids, completed by the bundled ones where both agree on every id they share — so a release that adds ids
     * needs no new paste, and a structure of another site stays as it is (same rule as the stock module).
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $bundled
     * @return array<string, mixed>
     */
    public static function completed(array $stored, array $bundled): array
    {
        foreach (['nodes', 'fields', 'values'] as $group) {
            foreach (is_array($stored[$group] ?? null) ? $stored[$group] : [] as $key => $id) {
                if (isset($bundled[$group][$key]) && (int) $bundled[$group][$key] !== (int) $id) {
                    return $stored;
                }
            }
        }

        foreach (['nodes', 'fields', 'values'] as $group) {
            $stored[$group] = (is_array($stored[$group] ?? null) ? $stored[$group] : []) + (is_array($bundled[$group] ?? null) ? $bundled[$group] : []);
        }

        return $stored;
    }

    /** @return list<string> the keys still missing before orders can be kept, e.g. «nodes.order» */
    public function missing(): array
    {
        $out = [];

        foreach ([...self::BASE_NODES, ...self::OWN_NODES] as $key) {
            isset($this->nodes[$key]) || $out[] = 'nodes.' . $key;
        }

        foreach ([...self::BASE_FIELDS, ...self::OWN_FIELDS] as $key) {
            isset($this->fields[$key]) || $out[] = 'fields.' . $key;
        }

        // D-1464: the assembly's own steps fell away with «Fehlgeschlagen»; before that model they are still needed.
        foreach ([...self::ORDER_STEPS, ...(isset($this->values['order_failed']) ? [] : self::ASSEMBLY_STEPS)] as $key) {
            isset($this->values[$key]) || $out[] = 'values.' . $key;
        }

        return $out;
    }

    public function node(string $key): int
    {
        return $this->nodes[$key] ?? throw ManufacturingError::notConfigured('nodes.' . $key);
    }

    public function field(string $key): int
    {
        return $this->fields[$key] ?? throw ManufacturingError::notConfigured('fields.' . $key);
    }

    public function value(string $key): int
    {
        return $this->values[$key] ?? throw ManufacturingError::notConfigured('values.' . $key);
    }

    public function hasNode(string $key): bool
    {
        return isset($this->nodes[$key]);
    }

    public function hasField(string $key): bool
    {
        return isset($this->fields[$key]);
    }

    public function hasValue(string $key): bool
    {
        return isset($this->values[$key]);
    }

    /**
     * The step key a stored value id stands for, or null when it is none of these.
     *
     * @param list<string> $steps {@see ORDER_STEPS} or {@see ASSEMBLY_STEPS}
     */
    public function stepOf(?string $valueId, array $steps): ?string
    {
        foreach ($steps as $key) {
            if ($valueId !== null && isset($this->values[$key]) && (string) $this->values[$key] === $valueId) {
                return $key;
            }
        }

        return null;
    }

    /** @return array{nodes: array<string, int>, fields: array<string, int>, values: array<string, int>} */
    public function toArray(): array
    {
        return ['nodes' => $this->nodes, 'fields' => $this->fields, 'values' => $this->values];
    }

    /**
     * @param array<string, mixed> $raw
     * @param list<string>         $keys
     * @return array<string, int>
     */
    private static function ids(array $raw, string $group, array $keys): array
    {
        $given = is_array($raw[$group] ?? null) ? $raw[$group] : [];
        $out   = [];

        foreach ($keys as $key) {
            $id = (int) ($given[$key] ?? 0);

            if ($id > 0) {
                $out[$key] = $id;
            }
        }

        return $out;
    }
}
