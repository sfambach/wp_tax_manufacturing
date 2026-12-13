<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Reads the build orders, their assemblies and the assemblies' fitted counts out of three tables (one read per node, CD-7).
 *
 * ```mermaid
 * flowchart LR
 *   O["orders"] -->|order_assemblies: part ids| A["assemblies"]
 *   A -->|assembly_fitted: part ids| F["fitted: position → boards"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/fertigung/konzept.md §2
 */
final class BuildOrders
{
    public function __construct(private readonly Structure $s)
    {
    }

    /**
     * @param array<int, int> $bareBoards D-1572: revision → its bare board material
     * @param array<int, float> $workedSeconds Feldkatalog 21.11.: order → «Erfasste Zeit» in seconds, see {@see one()}
     * @param array<int, array{variants: list<int>, positions: array<int, int>}> $variants D-1598, see {@see one()}
     * @param array<int, array<int, list<int>>> $packing D-1618, see {@see one()}
     * @return list<BuildOrder> newest first
     */
    public function all(Table $orders, Table $assemblies, Table $fittings, array $bareBoards = [], array $workedSeconds = [], array $variants = [], array $packing = []): array
    {
        $out = [];

        foreach ($orders->ids() as $id) {
            $out[] = $this->one($id, $orders, $assemblies, $fittings, $bareBoards, $workedSeconds, $variants, $packing);
        }

        usort($out, static fn (BuildOrder $a, BuildOrder $b): int => $b->id <=> $a->id);

        return $out;
    }

    /**
     * @param array<int, int> $bareBoards D-1572: revision → its bare board material
     * @param array<int, float> $workedSeconds Feldkatalog 21.11.: order → «Erfasste Zeit» in seconds, as the modeller reads a duration; an order missing here holds the plain number of minutes
     * @param array<int, array{variants: list<int>, positions: array<int, int>}> $variants D-1598: revision → its variants in
     *        their order and each position's variant (0 = always fitted); a revision missing here names none
     * @param array<int, array<int, list<int>>> $packing D-1618: revision → its packaging lines → the arts each is for
     */
    public function one(int $id, Table $orders, Table $assemblies, Table $fittings, array $bareBoards = [], array $workedSeconds = [], array $variants = [], array $packing = []): BuildOrder
    {
        $s   = $this->s;
        $art = $s->hasField('order_art') ? (int) ($orders->first($id, $s->field('order_art')) ?? 0) : 0;
        // An order without an art is «Bestücken» (D-1428: the default).
        $art = $art > 0 ? $art : ($s->hasValue('art_fitting') ? $s->value('art_fitting') : 0);

        if (! $orders->has($id)) {
            throw ManufacturingError::unknownOrder($id);
        }

        $count    = static fn (Table $t, int $record, string $key): int => $s->hasField($key) ? max(0, (int) ($t->first($record, $s->field($key)) ?? 0)) : 0;
        $parts    = [];

        foreach ($orders->all($id, $s->field('order_assemblies')) as $part) {
            $part   = (int) $part;
            $fitted = [];

            foreach ($assemblies->all($part, $s->field('assembly_fitted')) as $fitting) {
                $position = (int) $fittings->first((int) $fitting, $s->field('fitting_position'));

                if ($position > 0) {
                    $fitted[$position] = ['part' => (int) $fitting, 'boards' => $count($fittings, (int) $fitting, 'fitting_boards')];
                }
            }

            $revision = (int) $assemblies->first($part, $s->field('assembly_revision'));
            $named    = $variants[$revision]['variants'] ?? [];
            $chosen   = $s->hasField('assembly_variant') ? (int) ($assemblies->first($part, $s->field('assembly_variant')) ?? 0) : 0;
            $parts[]  = new Assembly(
                $part,
                $revision,
                $fitted,
                array_map('intval', $assemblies->all($part, $s->field('assembly_unused'))),
                $count($assemblies, $part, 'assembly_tested'),
                $count($assemblies, $part, 'assembly_done'),
                $s->hasField('assembly_note') ? (string) ($assemblies->first($part, $s->field('assembly_note')) ?? '') : '',
                $bareBoards[$revision] ?? 0,
                [...Variants::leftOut($variants[$revision]['positions'] ?? [], $named, $chosen), ...Packing::leftOut($packing[$revision] ?? [], $art)],
                Variants::effective($named, $chosen),
                $s->hasField('assembly_later') ? array_map('intval', $assemblies->all($part, $s->field('assembly_later'))) : [],
                $s->hasField('assembly_not_supplied') ? array_map('intval', $assemblies->all($part, $s->field('assembly_not_supplied'))) : [],
            );
        }

        $optional = static fn (string $key): ?string => $s->hasField($key) ? $orders->first($id, $s->field($key)) : null;
        $box      = (int) ($optional('order_box') ?? 0);

        return new BuildOrder(
            $id,
            (string) ($orders->first($id, $s->field('label')) ?? '#' . $id),
            (int) $orders->first($id, $s->field('order_project')),
            max(1, (int) ($orders->first($id, $s->field('order_count')) ?? 1)),
            // Stefan 13.12.2026: an old «In Planung» is read as the first step, «Bereitstellung» where the model has it.
            ($step = $s->stepOf($orders->first($id, $s->field('order_status')), Structure::PROCESS) ?? 'order_planned') === 'order_planned' ? $s->firstStep() : $step,
            $box > 0 ? $box : null,
            $optional('order_started'),
            $optional('order_finished'),
            $parts,
            (string) ($optional('order_shortage_reason') ?? ''),
            ($due = substr((string) ($optional('order_due') ?? ''), 0, 10)) === '' ? null : $due,
            $s->hasValue('art_kit') && (int) ($optional('order_art') ?? 0) === $s->value('art_kit'),
            (string) ($optional('order_note') ?? ''),
            isset($workedSeconds[$id]) ? $workedSeconds[$id] / 60 : (float) ($optional('order_worked') ?? 0),
            ($since = substr((string) ($optional('order_running') ?? ''), 0, 19)) === '' ? null : $since,
        );
    }
}
