<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress;

use Taxmod\WordPress\Admin\ListPage;
use Taxmod\Core\Renderer\DecimalText;
use TaxmodManufacturing\Core\AssemblyPlanFrame;
use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\BoardPictures;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\Core\BuildOrders;
use TaxmodManufacturing\Core\MadeMaterial;
use TaxmodManufacturing\Core\VariantName;
use TaxmodManufacturing\Core\Variants;
use TaxmodManufacturing\Core\Costing;
use TaxmodManufacturing\Core\Demand;
use TaxmodManufacturing\Core\FittingMethod;
use TaxmodManufacturing\Core\Findings;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\Core\OrderChanges;
use TaxmodManufacturing\Core\Usage;
use TaxmodManufacturing\WordPress\Admin\ProjectPages;
use TaxmodManufacturing\Core\Positions;
use TaxmodManufacturing\Core\PositionCounts;
use TaxmodManufacturing\Core\ProjectLinks;
use TaxmodManufacturing\Core\ProjectSources;
use TaxmodManufacturing\Core\RevisionName;
use TaxmodManufacturing\Core\RevisionPlans;
use TaxmodManufacturing\Core\RevisionStatus;
use TaxmodManufacturing\Core\Staging;
use TaxmodManufacturing\Core\Stopwatch;
use TaxmodManufacturing\Core\StripCuts;
use TaxmodManufacturing\Core\Structure;
use TaxmodManufacturing\Core\Systems;
use TaxmodManufacturing\Core\Table;
use Taxmod\Core\Exception\ModelDoorRefused;
use Taxmod\WordPress\ModelDoor;

/**
 * The boundary's side of the build orders: reads the structure and the model, hands the core's change lists to the model.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/fertigung/konzept.md
 */
final class ManufacturingService
{
    /** Option: the structure ids (nodes, fields, values), settable over REST so the ids of a model change need no release. */
    public const STRUCTURE = 'taxmod_manufacturing_structure';

    private ?Structure $structure = null;
    private ?bool $workedIsDuration = null;

    /** @var array{field: int, units: array<string, float>}|false|null D-1612: read once per request; false: not asked yet */
    private array|false|null $headStopwatch = false;
    /** @var array{field: int, units: array<string, float>}|false|null D-1625: false until read */
    private array|false|null $testStopwatch = false;

    private ?\Taxmod\WordPress\TimeEntries $timeEntries = null;
    /** @var array<int, list<int>> D-1460: material made in this request → the systems taken over from its plan */
    private array $made = [];
    /** Review F1: the one stock service of this request, and the stock's write count it was made at. */
    /** @var array{0: int, 1: array<int, array{project: int, label: string, pieces: float|null}>}|null {@see self::projectBoxes()} */
    private static ?array $boxes = null;

    /** @var array{0: int, 1: array<int, array{project: int, label: string, pieces: float|null}>}|null {@see self::projectOfBox()}, without pieces */
    private static ?array $owners = null;

    private static ?\TaxmodStock\WordPress\StockService $stock = null;
    private static int $stockReadAt = -1;


    public function structure(): Structure
    {
        if ($this->structure !== null) {
            return $this->structure;
        }

        $stored  = get_option(self::STRUCTURE, []);
        $file    = dirname(__DIR__, 2) . '/structure-live.json';
        $bundled = is_readable($file) ? json_decode((string) file_get_contents($file), true) : [];

        return $this->structure = Structure::fromArray(Structure::completed(is_array($stored) ? $stored : [], is_array($bundled) ? $bundled : []));
    }

    public function table(string $node): Table
    {
        $table = $this->modelTable($this->structure()->node($node));

        // N21 (2.0, act with convert_to_unit_value): «Menge» of a fitting is a unit value — its parts read as their numbers.
        return $node === 'fitting' ? $this->fittingPiecesFolded($table) : $table;
    }

    /** N21: whether «Menge» of a fitting holds unit values (after the act) — read once a request. */
    private ?bool $fittingAmount = null;

    private function fittingAmount(): bool
    {
        if ($this->fittingAmount !== null) {
            return $this->fittingAmount;
        }

        $field = $this->structure()->field('fitting_pieces');

        return $this->fittingAmount = method_exists(ModelDoor::class, 'unitValueParts') && method_exists(ModelDoor::class, 'unitValueFields')
            && $this->modelAmountFields([$field]) !== [];
    }

    /**
     * N21: the fittings with «Menge» as the number each unit-value part holds (prefix applied), so {@see BuildOrders} reads
     * numbers as before. Plain numbers stay as they are. One read for the parts, one for the few prefixes (CD-7).
     */
    private function fittingPiecesFolded(Table $table, bool $whole = true): Table
    {
        if (! $this->fittingAmount()) {
            return $table;
        }

        $field  = $this->structure()->field('fitting_pieces');
        $values = [];

        foreach ($table->ids() as $fitting) {
            $values[$fitting] = $table->first($fitting, $field);
        }

        $ids      = PositionCounts::partsIn($values);
        $parts    = $ids === [] ? [] : $this->ask(static fn (ModelDoor $door): array => $door->unitValueParts($ids));
        $prefixes = PositionCounts::prefixesIn($parts);
        $factors  = $prefixes === [] ? [] : $this->ask(static fn (ModelDoor $door): array => $door->factorsOf($prefixes));
        $numbers  = PositionCounts::of($values, true, $parts, $factors);
        $rows     = [];

        // The unit the fittings already hold (the act gave them all «Stück»): a new fitting takes it where the stock names none.
        foreach ($parts as $part) {
            if ($whole && (int) ($part['unit'] ?? 0) > 0) {
                $this->heldUnit ??= (int) $part['unit'];
            }
        }

        foreach ($table->ids() as $fitting) {
            $row = $table->valuesOf($fitting);

            if (isset($row[$field])) {
                $row[$field] = [OrderChanges::decimalOf((float) ($numbers[$fitting] ?? 0.0))];
            }

            $rows[$fitting] = $row;
        }

        return new Table($rows);
    }

    /** N21: the order changes, writing «Menge» of a fitting as a unit value once the act has run. */
    public function orderChanges(): OrderChanges
    {
        if (! $this->fittingAmount()) {
            return new OrderChanges($this->structure());
        }

        [$number, $unit] = $this->ask(static fn (ModelDoor $door): array => $door->unitValueFields());

        return new OrderChanges($this->structure(), ['number' => (int) $number, 'unit' => (int) $unit, 'piece' => $this->pieceUnit()]);
    }

    /** N21: the unit the fittings already hold, seen while reading them. */
    private ?int $heldUnit = null;

    /** N21: the unit «Stück», as the stock names it (D-1298), else the one the fittings hold; 0 leaves the unit value's default. */
    private function pieceUnit(): int
    {
        $answer = apply_filters('taxmod_stock_piece_unit', 0);

        if (is_int($answer) && $answer > 0) {
            return $answer;
        }

        if ($this->heldUnit === null) {
            $this->table('fitting');
        }

        return $this->heldUnit ?? 0;
    }

    /** @return list<BuildOrder> */
    public function orders(): array
    {
        return (new BuildOrders($this->structure()))->all($this->table('order'), $this->table('assembly'), $this->table('fitting'), $this->bareBoards(), $this->workedSeconds(), $this->revisionVariants(), $this->revisionPackingArts());
    }

    public function order(int $id): BuildOrder
    {
        [$orders, $assemblies, $fittings] = $this->orderTables($id);

        return (new BuildOrders($this->structure()))->one($id, $orders, $assemblies, $fittings, $this->bareBoards(), $this->workedSeconds([$id]), $this->revisionVariants(), $this->revisionPackingArts());
    }

    /**
     * R8 load time (G7, Slot 4 26.12.: «Zurück in Bau» ≈ 1 s): one order, its assemblies and their fittings only — read along the
     * order's own references, not three whole nodes, and «Menge» folded for these fittings only. Every write of an action reads
     * the order again; whole, that read every fitting's unit-value part of every order each time (4 × 20 ms on Slot 4 alone).
     * A record of another node is absent, as in the whole node.
     *
     * @return array{0: Table, 1: Table, 2: Table}
     */
    private function orderTables(int $id): array
    {
        $s          = $this->structure();
        $orders     = $this->recordsAt('order', [$id]);
        $assemblies = $this->recordsAt('assembly', array_map('intval', $orders->all($id, $s->field('order_assemblies'))));
        $fitted     = [];

        foreach ($assemblies->ids() as $part) {
            array_push($fitted, ...array_map('intval', $assemblies->all($part, $s->field('assembly_fitted'))));
        }

        $fittings = $this->recordsAt('fitting', $fitted);

        return [$orders, $assemblies, $this->fittingPiecesFolded($fittings, false)];
    }

    /**
     * Only those of these records that are records of `$node` itself, as its whole table would hold them.
     *
     * @param list<int> $records
     */
    private function recordsAt(string $node, array $records): Table
    {
        $at      = $this->structure()->node($node);
        $records = array_values(array_unique(array_filter($records)));
        $own     = array_keys(array_filter($this->modelNodesOf($records), static fn (int $of): bool => $of === $at));

        return $this->modelRecords($own);
    }

    /**
     * Feldkatalog 21.11.: whether «Erfasste Zeit» is a duration (a unit value) rather than a plain number — the modeller
     * says so, so the same code serves before and after the data job.
     */
    public function workedIsDuration(): bool
    {
        $s = $this->structure();

        return $this->workedIsDuration ??= $s->hasField('order_worked') && $this->modelAmountFields([$s->field('order_worked')]) !== []
            && method_exists(\Taxmod\WordPress\ModelDoor::class, 'inAct');
    }

    /**
     * Feldkatalog 21.11.: «Erfasste Zeit» in seconds where it is a duration, read in one go (CD-7); the modeller converts.
     *
     * @param list<int>|null $orders null: every order
     * @return array<int, float> order → seconds
     */
    private function workedSeconds(?array $orders = null): array
    {
        if (! $this->workedIsDuration()) {
            return [];
        }

        $field = $this->structure()->field('order_worked');

        $out = [];

        foreach ($this->modelAmountsOf($orders ?? $this->table('order')->ids(), [$field]) as $order => $fields) {
            isset($fields[$field]) && $out[(int) $order] = (float) $fields[$field];
        }

        return $out;
    }

    /**
     * D-1572: every bare board material with the revision it is made for, read once (CD-7); empty until the model has
     * «Platinen» and «für Revision» — then no assembly has a bare board (step 3: the revision itself is no material). A second board for the same
     * revision is not taken: the relation is 1:1, the first one counts.
     *
     * @return array<int, int> revision → bare board
     */
    public function bareBoards(): array
    {
        $s = $this->structure();

        if (! $s->hasNode('bare_board') || ! $s->hasField('bare_board_revision')) {
            return [];
        }

        $boards = $this->table('bare_board');
        $out    = [];

        foreach ($boards->ids() as $board) {
            $revision = (int) ($boards->first($board, $s->field('bare_board_revision')) ?? 0);

            if ($revision > 0 && ! isset($out[$revision])) {
                $out[$revision] = $board;
            }
        }

        return $out;
    }

    /**
     * Platinen-Regel (Stefan 2026-12-22): pictures of the empty board hang at the revision AND at its bare board material. For the
     * Modeller's picture mask: on a revision its bare board, on a bare board its revision, ticked; anything else adds nothing.
     *
     * @param list<array{record: int, label: string, checked?: bool}> $also
     * @return list<array{record: int, label: string, checked?: bool}>
     */
    public function pictureAlso(array $also, int $record): array
    {
        $partner = BoardPictures::partner($record > 0 ? $this->bareBoards() : [], $record);

        if ($partner === null) {
            return $also;
        }

        $other  = $partner['record'];
        $label  = $this->labelsOf([$other])[$other] ?? '#' . $other;
        $also[] = ['record' => $other, 'checked' => true, 'label' => $partner['isBoard']
            /* translators: %s: name of the bare board material */
            ? sprintf(__('Bare board: %s', 'taxmod-manufacturing'), $label)
            /* translators: %s: name of the revision */
            : sprintf(__('Revision: %s', 'taxmod-manufacturing'), $label)];

        return $also;
    }

    /**
     * N25 (2.0, assumption): the bare board materials of the revisions an order line names — «Leiterplatte <gerber name>» from
     * JLCPCB —, for the stock's material proposal of an order item. Every fitting revision, none when no board fits; nothing
     * is written. The tables are read once, the labels in one read (CD-7).
     *
     * @return list<array{thing: int, revision: int, label: string}>
     */
    public function boardsNamed(string $title): array
    {
        $s = $this->structure();

        if (trim($title) === '' || ! $s->hasNode('board') || ! $s->hasField('board_revisions')) {
            return [];
        }

        $bare = $this->bareBoards();

        if ($bare === []) {
            return [];
        }

        $boardT = $this->table('board');
        $pairs  = [];

        foreach ($boardT->ids() as $board) {
            foreach (array_map('intval', $boardT->all($board, $s->field('board_revisions'))) as $revision) {
                if (isset($bare[$revision])) {
                    $pairs[] = [$board, $revision];
                }
            }
        }

        $labels   = $pairs === [] ? [] : $this->labelsOf(array_values(array_unique(array_merge(...$pairs))));
        $versions = $pairs === [] ? [] : $this->versionsOf(array_values(array_unique(array_column($pairs, 1))));
        $named  = array_map(static fn (array $p): array => ['board_label' => $labels[$p[0]] ?? '', 'revision_label' => $labels[$p[1]] ?? ''], $pairs);
        $out    = [];

        foreach (\TaxmodManufacturing\Core\BoardName::matches($title, $named) as $i) {
            [$board, $revision] = $pairs[$i];
            $out[] = ['thing' => $bare[$revision], 'revision' => $revision,
                'label' => RevisionName::of($named[$i]['board_label'], $named[$i]['revision_label'], $versions[$revision] ?? '')];
        }

        return $out;
    }

    /** D-1572, his word 21.11. 19:25: «aus einer Revision dann ein Platinenmaterial generieren» — possible once the model has both. */
    public function canMakeBareBoard(): bool
    {
        $s = $this->structure();

        return $s->hasNode('bare_board') && $s->hasField('bare_board_revision') && $s->hasNode('board_revision') && has_filter(self::CREATE_THING_FILTER);
    }

    /**
     * D-1572: the bare board material of a revision — the one there is, else a new one in «Platinen» named like the revision,
     * pointing at it, with its pictures. One act (D-1407), so it is undone in one step.
     *
     * @return int the bare board's record id
     */
    public function makeBareBoard(int $revision): int
    {
        $s = $this->structure();

        if (! $this->canMakeBareBoard()) {
            throw ManufacturingError::notConfigured('bare_board_revision');
        }

        if (! $this->table('board_revision')->has($revision)) {
            throw ManufacturingError::notARevision($revision);
        }

        $have = $this->bareBoards()[$revision] ?? 0;

        if ($have > 0) {
            return $have;
        }

        $make = function () use ($s, $revision): int {
            $name   = $this->labelsOf([$revision])[$revision] ?? '#' . $revision;
            $answer = apply_filters(self::CREATE_THING_FILTER, null, ['name' => $name, 'group' => $s->node('bare_board')]);

            if (is_wp_error($answer) || ! is_int($answer)) {
                throw ManufacturingError::stockRefused(is_wp_error($answer) ? $answer->get_error_message() : __('The stock created no material.', 'taxmod-manufacturing'));
            }

            $values = [(string) $s->field('bare_board_revision') => (string) $revision];

            // His word 21.11. 19:31: pictures at both — taken over once; afterwards each keeps its own.
            if ($s->hasField('images')) {
                $images = array_values(array_map('strval', $this->table('board_revision')->all($revision, $s->field('images'))));

                if ($images !== []) {
                    $values[(string) $s->field('images')] = ['values' => $images];
                }
            }

            $this->modelWrite([['op' => 'set_values', 'record' => $answer, 'values' => $values]]);

            return $answer;
        };

        if (! method_exists(\Taxmod\WordPress\ModelDoor::class, 'inAct')) {
            return $make();
        }

        return (int) (\Taxmod\WordPress\ModelDoor::inAct($make)['result'] ?? 0);
    }

    /**
     * D-1830 (Stefan 26.12.2026): an order builds one revision; its project follows from the revision's build plan and is only shown.
     * An empty title takes the revision's name ({@see self::orderTitle()}), so two plans of one project tell apart.
     *
     * @return int the new order's id
     */
    public function createForRevision(int $revision, string $count, ?int $box, string $title = '', bool $kit = false, ?string $due = null): int
    {
        $project = $this->projectOfRevision($revision);

        if ($project === 0) {
            throw ManufacturingError::projectWithoutBoards(0);
        }

        if ($this->releasedOnly([$revision]) === []) {
            throw ManufacturingError::notReleased($revision);
        }

        return $this->create($project, $count, $box, trim($title) === '' ? $this->orderTitle($revision, $kit) : $title, [$revision], $kit, $due);
    }

    /**
     * Stefan 26.12.2026 (release before building or ordering): of these revisions the ones the module «Entwicklung» has released,
     * one filter call for all (CD-7); without that module, or with its switch off, every one.
     *
     * @param list<int> $revisions
     * @return list<int>
     */
    public function releasedOnly(array $revisions): array
    {
        $answer = apply_filters(Plugin::RELEASED_FILTER, null, ['revisions' => $revisions]);

        return is_array($answer) ? array_values(array_intersect($revisions, array_map('intval', $answer))) : $revisions;
    }

    /** Stefan 26.12.2026: the project an order of this revision belongs to — revision → build plan → project; 0 when none. */
    public function projectOfRevision(int $revision): int
    {
        return $revision > 0 ? $this->projectOfBoard($this->boardsOfRevisions([$revision])[$revision] ?? 0) : 0;
    }

    /** Stefan 26.12.2026: «Fertigung <Bauplan> · <Revision>, <Tag>» (a kit «Kit …»), the revision's name and not the project's. */
    public function orderTitle(int $revision, bool $kit = false): string
    {
        $name = $this->revisionName($revision);

        return $kit ? sprintf(__('Kit %1$s, %2$s', 'taxmod-manufacturing'), $name, current_time('Y-m-d')) : sprintf(__('Manufacturing %1$s, %2$s', 'taxmod-manufacturing'), $name, current_time('Y-m-d'));
    }

    /**
     * {@see revisionName()} for many revisions in three reads (CD-7).
     *
     * @param list<int> $revisions
     * @return array<int, string>
     */
    public function revisionNames(array $revisions): array
    {
        if ($revisions === []) {
            return [];
        }

        $boards   = $this->boardsOfRevisions($revisions);
        $labels   = $this->labelsOf(array_values(array_unique([...$revisions, ...array_values($boards)])));
        $versions = $this->versionsOf($revisions);
        $out      = [];

        foreach ($revisions as $revision) {
            $out[$revision] = RevisionName::of(isset($boards[$revision]) ? (string) ($labels[$boards[$revision]] ?? '') : '', (string) ($labels[$revision] ?? '#' . $revision), $versions[$revision] ?? '');
        }

        return $out;
    }

    /** The revision's one name with its number ({@see RevisionName}), as the plan choosers and lists show it. */
    public function revisionName(int $revision): string
    {
        return $this->revisionNames([$revision])[$revision] ?? '#' . $revision;
    }

    /**
     * Stefan 26.12.2026: the revisions a new order may build, for the standard chooser (D-1488) — each project a row, its plans
     * below it with their revisions, newest last; only revisions are picked. The tables are read once, the labels in one read (CD-7).
     *
     * @param list<int> $projects
     * @return list<array{depth: int, name: string, records: array<int, string>}>
     */
    public function revisionTree(array $projects): array
    {
        $byProject = $this->revisionsOfProjects($projects);
        // Stefan 26.12.2026: a new order offers only released revisions (module «Entwicklung»; without it, every one).
        $released  = array_flip($this->releasedOnly(array_values(array_unique(array_merge([], ...array_map(static fn (array $l): array => array_column($l, 'revision'), array_values($byProject)))))));
        $byProject = array_map(static fn (array $l): array => array_values(array_filter($l, static fn (array $r): bool => isset($released[$r['revision']]))), $byProject);
        $names     = $projects === [] ? [] : $this->labelsOf($projects);
        $rows      = [];

        foreach ($projects as $project) {
            $plans = [];

            foreach ($byProject[$project] ?? [] as $r) {
                $plans[$r['board']]['name']                   = $r['board_label'];
                // Stefan 28.12.: a revision named with its board («ESP32 BT2PS2 (SMD) · Rev 1», modeller #1014) stands as it is — like
                // the boards found by title above; a bare name gets the board in front.
                $plans[$r['board']]['records'][$r['revision']] = $r['name'];
            }

            if ($plans === []) {
                continue;
            }

            if (count($projects) > 1) {
                $rows[] = ['depth' => 0, 'name' => (string) ($names[$project] ?? '#' . $project), 'records' => []];
            }

            foreach ($plans as $plan) {
                $rows[] = ['depth' => count($projects) > 1 ? 1 : 0, 'name' => $plan['name'], 'records' => $plan['records']];
            }
        }

        return $rows;
    }

    /**
     * @param list<int>|null $chosen the revision to build (one, Stefan 26.12.2026); null builds the project's only board (D-1300)
     * @return int the new order's id
     */
    public function create(int $project, string $count, ?int $box, string $title, ?array $chosen = null, bool $kit = false, ?string $due = null): int
    {
        $changes   = $this->orderChanges();
        $revisions = $changes->revisionsOf($project, $this->table('project'), $this->table('board'));

        if ($chosen !== null) {
            if (count(array_unique(array_filter($chosen))) > 1) {
                throw ManufacturingError::oneRevisionPerOrder($project);
            }

            // Stefan 26.12.2026: any revision of the project's plans may be built, not only the newest (D-1373 chooses them too).
            $revisions = array_values(array_intersect(array_column($this->revisionsOfProjects([$project])[$project] ?? [], 'revision'), $chosen));

            if ($revisions === []) {
                throw ManufacturingError::noBoardChosen($project);
            }
        }
        $answer    = $this->modelWrite($changes->create($project, $revisions, $count, $box, $title, $kit, \TaxmodManufacturing\WordPress\Admin\SettingsTab::settings()->skipPlanning, $due));

        return (int) ($answer['refs']['auftrag'] ?? 0);
    }

    /** Filter of the stock module that books a build's consumption (D-1146); without it nothing is booked. */
    public const BOOK_FILTER = 'taxmod_stock_book_build';
    public const PLACES_FILTER = 'taxmod_stock_places_of';
    /** Stefan 23.12.: blocked lots (untested) at those places, shown with their reason, never offered (stock 1.0.2). */
    public const BLOCKED_PLACES_FILTER = 'taxmod_stock_blocked_places_of';
    public const OUTPUT_FILTER = 'taxmod_stock_book_output';
    public const TEST_PLACE_FILTER = 'taxmod_stock_test_place';
    public const CREATE_THING_FILTER = 'taxmod_stock_create_thing';
    public const PICK_FILTER   = 'taxmod_stock_book_pick';
    /** D9 (D-1320): longer strips of the same kind a missing strip can be cut from, and the booking of the cut. */
    public const CUT_SOURCES_FILTER = 'taxmod_stock_cut_sources';

    /** Stefan 20.12.: the stock's answer thing → pieces lost per cut («Verlust je Schnitt» at the group, else the Lager record). */
    public const CUT_LOSSES_FILTER = 'taxmod_stock_cut_losses';
    public const CUT_FILTER         = 'taxmod_stock_book_cut';
    /** D-1535 (P1): the stock's one cut plan of all pieces of a strip counted in pins, per place. */
    public const PIN_CUT_PLANS_FILTER = 'taxmod_stock_pin_cut_plans';
    /** D-1535 (P4): plain strip → its round-contact counterpart, from the stock. */
    public const ROUND_FILTER = 'taxmod_stock_round_counterparts';

    /** Whether the stock module's purchasing takes a demand from here (D-1156). */
    public function canReorder(): bool
    {
        return class_exists(\TaxmodStock\WordPress\StockService::class) && method_exists(\TaxmodStock\WordPress\StockService::class, 'reorder');
    }

    /**
     * What no place holds goes to purchasing as a new demand named after the order (D-1156); packs and suppliers are chosen there (D-1027).
     *
     * @param array<int, float> $quantities thing → pieces
     */
    public function reorder(int $order, array $quantities): void
    {
        $built = $this->order($order);

        if (! $this->canReorder()) {
            throw ManufacturingError::stockRefused(__('Purchasing in the stock does not accept demand yet.', 'taxmod-manufacturing'));
        }

        $lines = [];

        foreach ($quantities as $thing => $pieces) {
            $lines[$thing] = DecimalText::stored($pieces, 3);
        }

        try {
            // Stefan 07.12.: the order is the positions' Bezug, so the staging sees them announced, ordered, received.
            $this->stock()->reorder($lines, null, sprintf(__('Demand %s', 'taxmod-manufacturing'), $built->label), $order);
        } catch (\RuntimeException $error) {
            throw ManufacturingError::stockRefused($error->getMessage());
        }
    }

    /** Whether the stock module's purchasing takes an announced demand back (Stefan 10.12., D-1611). */
    public function canWithdraw(): bool
    {
        return class_exists(\TaxmodStock\WordPress\StockService::class) && method_exists(\TaxmodStock\WordPress\StockService::class, 'withdrawReorder');
    }

    /**
     * Stefan 10.12. «solange noch nichts wirklich bestellt ist sollte das doch gehen»: the way back of «Bedarf anmelden» — what
     * is announced or in a supplier's draft for this order and these materials leaves purchasing; what is ordered stays.
     *
     * @param list<int> $things
     */
    public function withdraw(int $order, array $things): void
    {
        $this->order($order);

        if (! $this->canWithdraw()) {
            throw ManufacturingError::stockRefused(__('Purchasing in the stock does not withdraw demand yet.', 'taxmod-manufacturing'));
        }

        try {
            $this->stock()->withdrawReorder($order, $things);
        } catch (\RuntimeException $error) {
            throw ManufacturingError::stockRefused($error->getMessage());
        }
    }

    /**
     * Stefan 07.12. «dann weiß ich, wie weit jeder Auftrag ist»: what purchasing holds for this order per material — announced
     * (in a demand), in a supplier's draft, ordered and not yet received. Empty while the stock does not say.
     *
     * @return array<int, array{announced: float, drafted: float, ordered: float}> thing → quantities
     */
    public function supplyOf(int $order): array
    {
        if (! has_filter(self::SUPPLY_FILTER)) {
            return [];
        }

        $answer = apply_filters(self::SUPPLY_FILTER, null, ['references' => [$order]]);
        $out    = [];

        foreach (is_array($answer) && is_array($answer[$order] ?? null) ? $answer[$order] : [] as $thing => $stages) {
            if ((int) $thing > 0 && is_array($stages)) {
                $out[(int) $thing] = ['announced' => (float) ($stages['announced'] ?? 0), 'drafted' => (float) ($stages['drafted'] ?? 0), 'ordered' => (float) ($stages['ordered'] ?? 0)];
            }
        }

        return $out;
    }

    /** Stefan 07.12.: the box a build order collects into — the goods receipt proposes it for what was bought for the order. */
    /**
     * Stage 1.4 «Bauen ohne Projektgebinde» (Variante A, Stefan 20.12.): the stock understands a build without a box — the order
     * reserves its parts in the stock and uses them up where they lie.
     */
    public static function buildsWithoutBox(): bool
    {
        return (bool) apply_filters('taxmod_stock_builds_without_box', false);
    }

    /** The place a build books against: its box, 0 without one where the stock allows it (stage 1.4), else null. */
    public static function buildPlace(BuildOrder $order): ?int
    {
        return $order->box ?? (self::buildsWithoutBox() ? 0 : null);
    }

    public function boxOf(int $order): int
    {
        $s = $this->structure();

        if (! $s->hasNode('order') || ! $this->table('order')->has($order)) {
            return 0;
        }

        return (int) ($this->order($order)->box ?? 0);
    }

    /** D-1596: the stock module's «Zerlegen» of this lot at this place, opened; null while the stock module offers none. */
    public const BOOKINGS_FILTER = 'taxmod_stock_bookings_of';

    /**
     * Stefan 30.11. 20:31: what the order booked in the stock — consumptions and receipts, each with its date and per material
     * what it moved; empty while the stock does not say. D-1615: also its scraps, with reason, whether taken back, and the
     * replacements picked for them (the stock names a replacement by the scrap as its Bezug).
     *
     * @return list<array{deal: int, date: string, kind: string, title: string, lines: array<int, float>, positions: list<int>, lots: list<int>|null, reason: string, cancelled: bool, replacements: list<array{deal: int, lines: array<int, float>, cancelled: bool}>}>
     *         positions: D-1652, the parts-list positions a refill's lines name; lots: D-1611 (null from an older stock)
     */
    public function bookingsOf(int $order): array
    {
        return $this->bookingsOfKinds($order, ['consumption', 'receipt', 'scrap']);
    }

    /**
     * D-1611: the Umbuchungen into the box naming the order (D-1155 «Ins Gebinde umbuchen»), each with what it brought in and
     * whether a Storno took it back — the way back of a pick.
     *
     * @return list<array{deal: int, date: string, kind: string, title: string, lines: array<int, float>, positions: list<int>, lots: list<int>|null, reason: string, cancelled: bool, replacements: list<array{deal: int, lines: array<int, float>, cancelled: bool}>}>
     */
    public function picksOf(int $order): array
    {
        $picks = $this->bookingsOfKinds($order, ['transfer']);

        if ($picks === []) {
            return [];
        }

        // The boards' own moves (Bestanden → Wareneingang Produktion, «Zurück in Test») name the order too; their way back is the
        // test list's, never a bare Storno that would leave the test result behind.
        $boards = array_flip(array_column($this->testLots($order), 'thing'));

        return array_values(array_filter($picks, static fn (array $pick): bool => array_intersect_key($pick['lines'], $boards) === []));
    }

    /**
     * @param list<string> $kinds
     * @return list<array{deal: int, date: string, kind: string, title: string, lines: array<int, float>, positions: list<int>, lots: list<int>|null, reason: string, cancelled: bool, replacements: list<array{deal: int, lines: array<int, float>, cancelled: bool}>}>
     *         lots: D-1611, the lots the Vorgang moved; null from a stock that does not name them (before 0.64.345)
     */
    private function bookingsOfKinds(int $order, array $kinds): array
    {
        if (! has_filter(self::BOOKINGS_FILTER)) {
            return [];
        }

        $answer = apply_filters(self::BOOKINGS_FILTER, null, ['reference' => $order]);
        $out    = [];
        $lines  = static fn (mixed $sent): array => array_map('floatval', is_array($sent) ? $sent : []);

        foreach (is_array($answer) ? $answer : [] as $deal) {
            if (is_array($deal) && in_array($deal['kind'] ?? '', $kinds, true)) {
                $out[] = ['deal' => (int) ($deal['deal'] ?? 0), 'date' => (string) ($deal['date'] ?? ''), 'kind' => (string) $deal['kind'], 'title' => (string) ($deal['title'] ?? ''),
                    'lines' => $lines($deal['lines'] ?? null), 'positions' => array_values(array_filter(array_map('intval', (array) ($deal['positions'] ?? [])))),
                    'lots' => is_array($deal['lots'] ?? null) ? array_values(array_filter(array_map('intval', $deal['lots']))) : null,
                    'reason' => (string) ($deal['reason'] ?? ''), 'cancelled' => (bool) ($deal['cancelled'] ?? false),
                    'replacements' => array_values(array_map(static fn (array $r): array => ['deal' => (int) ($r['deal'] ?? 0), 'lines' => $lines($r['lines'] ?? null), 'cancelled' => (bool) ($r['cancelled'] ?? false)],
                        array_filter(is_array($deal['replacements'] ?? null) ? $deal['replacements'] : [], 'is_array')))];
            }
        }

        return $out;
    }

    /** A place's stock in the stock module (Lager › Lagerorte); null without the stock module. */
    public function placeUrl(int $place): ?string
    {
        $page = \TaxmodStock\WordPress\Admin\StockPage::class;

        return class_exists($page) ? add_query_arg(['page' => $page::PAGE, 'tab' => 'lagerorte', 'ort' => $place], admin_url('admin.php')) : null;
    }

    public function transferUrl(int $thing): ?string
    {
        $page = \TaxmodStock\WordPress\Admin\StockPage::class;

        // F56: the material's Bestand, where each place has «Umbuchen»; the order is where it returns to (D-1179).
        return class_exists($page) && method_exists($page, 'thingUrl') && class_exists(\TaxmodStock\WordPress\Admin\LogisticsShell::class)
            ? \TaxmodStock\WordPress\Admin\LogisticsShell::withOrigin($page::thingUrl($thing, 'bestand'), __('Manufacturing order', 'taxmod-manufacturing'))
            : null;
    }

    public function splitUrl(int $thing, int $lot, int $place): ?string
    {
        $page = \TaxmodStock\WordPress\Admin\StockPage::class;

        return class_exists($page) && method_exists($page, 'splitUrl') ? $page::splitUrl($thing, $lot, $place) : null;
    }

    /**
     * D-1596: the strips the stock module can split by hand, read once for all (CD-7); empty while it offers none.
     *
     * @param list<int> $things
     * @return array<int, true>
     */
    public function splittable(array $things): array
    {
        if ($things === [] || ! class_exists(\TaxmodStock\WordPress\StockService::class) || ! method_exists(\TaxmodStock\WordPress\StockService::class, 'splittable')) {
            return [];
        }

        return array_fill_keys(array_keys($this->stock()->splittable(array_values(array_unique($things)))), true);
    }

    /** The stock page of a part, where its stock is shown; null while the stock module offers none. */
    public function stockUrl(int $thing): ?string
    {
        $page = \TaxmodStock\WordPress\Admin\StockPage::class;

        return class_exists($page) && method_exists($page, 'thingUrl') ? $page::thingUrl($thing, 'bestand') : null;
    }

    /** Whether the stock module offers the picking list's two interfaces (D-1155). */
    public function canPick(): bool
    {
        return has_filter(self::PLACES_FILTER) && has_filter(self::PICK_FILTER);
    }

    /**
     * D-1539: stand-ins in the order's box for the missing materials — one read of the box, one of the catalog nodes (CD-7).
     *
     * @param array<int, float> $missing thing → pieces still missing
     * @param list<int>         $needed  the order's own materials
     * @return array<int, array<int, float>> missing thing → stand-in → pieces in the box
     */
    public function substitutesInBox(array $missing, array $needed, ?int $box, array $allowed = []): array
    {
        $missing = array_filter($missing, static fn (float $q): bool => $q > 1e-9);
        $content = $missing === [] ? [] : $this->presentIn($box);

        if ($content === []) {
            return [];
        }

        $nodes = array_map('intval', $this->modelNodesOf(array_values(array_unique([...array_keys($missing), ...array_keys($content)]))));

        // D-1718 (Stefan 05.12., box first): in the box a stand-in may also differ in one choice — «THT allgemein» for «radial RM 2 mm».
        // D-1737: the alternatives the parts list names come first-class, whatever their node.
        return Staging::withAllowed(Staging::substitutes($missing, $nodes, $content, $needed, $this->alikeOrNear(Staging::candidates($missing, $nodes, $content, $needed), true)), $missing, $content, $allowed);
    }

    /**
     * D-1737: where the named alternatives of the missing materials lie outside the box — one placesOf for all of them.
     *
     * @param array<int, float>     $missing thing → pieces still missing
     * @param array<int, list<int>> $allowed material → the others its positions allow ({@see Staging::allowed()})
     * @return array<int, array<int, array<int, float>>> missing thing → alternative → place → free pieces
     */
    public function alternativesInStock(array $missing, ?int $box, array $allowed): array
    {
        $wanted = [];

        foreach ($missing as $thing => $pieces) {
            if ($pieces > 1e-9) {
                array_push($wanted, ...($allowed[$thing] ?? []));
            }
        }

        $places = $wanted === [] ? [] : $this->placesOf(array_values(array_unique($wanted)), (int) $box);
        $out    = [];

        foreach ($missing as $thing => $pieces) {
            foreach ($pieces > 1e-9 ? ($allowed[$thing] ?? []) : [] as $other) {
                if (($places[$other] ?? []) !== []) {
                    $out[$thing][$other] = $places[$other];
                }
            }
        }

        return $out;
    }

    /** D-1737: whether the model has the field for a position's alternatives. */
    public function canRemember(): bool
    {
        return $this->structure()->hasField('position_alternatives');
    }

    /**
     * D-1737 «Als Alternative merken»: every position of the order whose parts list names `$thing` allows `$other` from now
     * on — or, with `$forget`, no longer. The parts list's own material stays the default. One write.
     */
    public function rememberAlternative(int $order, int $thing, int $other, bool $forget = false): int
    {
        $s = $this->structure();

        if (! $s->hasField('position_alternatives') || $thing <= 0 || $other <= 0 || $thing === $other) {
            throw ManufacturingError::unknownStatus('alternative');
        }

        $built     = $this->order($order);
        $lists     = $this->partsLists(array_values(array_unique(array_map(static fn (Assembly $a): int => $a->revision, $built->assemblies))));
        $changes   = [];
        $field     = (string) $s->field('position_alternatives');

        foreach ($lists as $positions) {
            foreach ($positions as $position) {
                $group = [(int) $position['thing'], ...array_map('intval', $position['alternatives'] ?? [])];

                if (! isset($position['alternatives']) || ! in_array($thing, $group, true) || (int) $position['thing'] === $other && ! $forget) {
                    continue;
                }

                $now = array_map('intval', $position['alternatives']);
                $now = $forget ? array_values(array_diff($now, [$other])) : array_values(array_unique([...$now, $other]));

                if ($now !== array_map('intval', $position['alternatives'])) {
                    $changes[] = ['op' => 'set_values', 'record' => (string) $position['id'], 'values' => [$field => ['values' => array_map('strval', $now)]]];
                }
            }
        }

        if ($changes !== []) {
            $this->modelWrite($changes);
        }

        return count($changes);
    }

    /** @var array<int, array<int, array{have: string, want: string}>> missing thing → near stand-in → its deviation (D-1619 F2) */
    private array $deviations = [];

    /**
     * D-1540 with D-1619 F2: the candidates with the same key values; for a material none has, those the model finds near,
     * nearest first — their deviation is kept for {@see self::deviationOf()}.
     *
     * @param array<int, list<int>> $candidates missing thing → candidates
     * @param bool                  $choice     D-1718: the box's few materials may also differ in one choice (a package)
     * @return array<int, list<int>>
     */
    private function alikeOrNear(array $candidates, bool $choice = false): array
    {
        $candidates = Staging::sameBinding($candidates, $this->bindingsOf($candidates));
        $alike = $this->modelSameKeyValuesOf($candidates);
        $near  = $this->modelNearKeyValuesOf(array_diff_key($candidates, $alike), $choice);

        foreach ($near as $thing => $others) {
            $alike[$thing] = array_keys($others);
            $this->deviations[$thing] = $others + ($this->deviations[$thing] ?? []);
        }

        return $alike;
    }

    /**
     * Stefan 02.01.2027: the revision each of these records is made for — «b:<revision>» for a bare board, «a:<revision>:<variant>»
     * for a finished material —, read in one go; a record made for none is absent ({@see Staging::sameBinding()}).
     *
     * @param array<int, list<int>> $candidates missing thing → candidates
     * @return array<int, string>
     */
    private function bindingsOf(array $candidates): array
    {
        $s      = $this->structure();
        $board  = $s->hasField('bare_board_revision') ? (int) $s->field('bare_board_revision') : 0;
        $made   = $s->hasField('assembled_revision') ? (int) $s->field('assembled_revision') : 0;
        $each   = $s->hasField('assembled_variant') ? (int) $s->field('assembled_variant') : 0;
        $ids    = [];

        foreach ($candidates as $thing => $others) {
            $ids[] = (int) $thing;
            array_push($ids, ...array_map('intval', $others));
        }

        if (($board === 0 && $made === 0) || $ids === []) {
            return [];
        }

        $records = $this->modelRecords(array_values(array_unique($ids)));
        $out     = [];

        foreach ($records->ids() as $id) {
            $revision = $board > 0 ? (int) ($records->first($id, $board) ?? 0) : 0;

            if ($revision > 0) {
                $out[$id] = 'b:' . $revision;

                continue;
            }

            $revision = $made > 0 ? (int) ($records->first($id, $made) ?? 0) : 0;

            if ($revision > 0) {
                $out[$id] = 'a:' . $revision . ':' . ($each > 0 ? (int) ($records->first($id, $each) ?? 0) : 0);
            }
        }

        return $out;
    }

    /**
     * D-1619 F2: how a near stand-in differs from the missing material, in the screen's words; null for one with the same key values.
     *
     * @return array{have: string, want: string}|null
     */
    public function deviationOf(int $thing, int $other): ?array
    {
        return $this->deviations[$thing][$other] ?? null;
    }

    public const THINGS_IN_STOCK_FILTER = 'taxmod_stock_things_in_stock';

    public const UNITS_FILTER = 'taxmod_stock_units_of';

    /**
     * Stefan 21.11. 15:08: the unit word of each material, from the stock in one call; none where the stock does not say.
     *
     * @param list<int> $things
     * @return array<int, string>
     */
    public function unitsOf(array $things): array
    {
        if ($things === [] || ! has_filter(self::UNITS_FILTER)) {
            return [];
        }

        $answer = apply_filters(self::UNITS_FILTER, null, ['things' => $things]);

        return is_array($answer) ? array_filter(array_map('strval', $answer), static fn (string $u): bool => $u !== '') : [];
    }

    /**
     * D-1539: stand-ins in the rest of the stock, with the places they lie at — one nodesOf, one stock read, one key-value comparison (D-1540)
     * of the missing materials, one placesOf for all stand-ins.
     *
     * @param array<int, float> $missing thing → pieces still missing
     * @param list<int>         $needed  the order's own materials
     * @return array<int, array<int, array<int, float>>> missing thing → stand-in → place → free pieces
     */
    public function substitutesInStock(array $missing, array $needed, ?int $box): array
    {
        $missing = array_filter($missing, static fn (float $q): bool => $q > 1e-9);

        if ($missing === [] || ! has_filter(self::THINGS_IN_STOCK_FILTER)) {
            return [];
        }

        $nodes  = array_map('intval', $this->modelNodesOf(array_keys($missing)));
        $wanted = array_values(array_unique(array_filter(array_values($nodes))));
        $free   = [];

        // CD-7, Prüftor 20.11.: one read for all nodes from the stock 0.64.180 on; an older stock is asked once per node.
        if (defined('TAXMOD_STOCK_VERSION') && version_compare((string) TAXMOD_STOCK_VERSION, '0.64.180', '>=')) {
            $answer = apply_filters(self::THINGS_IN_STOCK_FILTER, null, ['nodes' => $wanted, 'except' => (int) $box]);

            foreach ($wanted as $node) {
                $free[$node] = is_array($answer) && is_array($answer[$node] ?? null) ? array_map('floatval', array_filter($answer[$node], 'is_numeric')) : [];
            }
        } else {
            foreach ($wanted as $node) {
                $answer      = apply_filters(self::THINGS_IN_STOCK_FILTER, null, ['node' => $node, 'except' => (int) $box]);
                $free[$node] = is_array($answer) ? array_map('floatval', array_filter($answer, 'is_numeric')) : [];
            }
        }

        $pool  = [];
        $owner = $nodes;

        foreach ($free as $node => $things) {
            foreach ($things as $other => $pieces) {
                $pool[$other]  = $pieces;
                $owner[$other] = $node;
            }
        }

        $standIns = Staging::standIns($missing, $nodes, $free, $needed, $this->alikeOrNear(Staging::candidates($missing, $owner, $pool, $needed)));
        $places   = $standIns === [] ? [] : $this->placesOf(array_values(array_unique(array_merge(...array_values($standIns)))), (int) $box);
        $out      = [];

        foreach ($standIns as $thing => $others) {
            foreach ($others as $other) {
                if (($places[$other] ?? []) !== []) {
                    $out[$thing][$other] = $places[$other];
                }
            }
        }

        return $out;
    }

    /**
     * Where these parts lie, outside the box: the stock module answers (D-1155). `within` (the order's project, D-1582) also
     * counts the project's own places, as «Aus Bestand wählen» offers them.
     *
     * @param list<int> $things
     * @return array<int, array<int, float>> thing → place → pieces
     */
    public function placesOf(array $things, int $box, int $within = 0): array
    {
        if ($things === [] || ! has_filter(self::PLACES_FILTER)) {
            return [];
        }

        $answer = apply_filters(self::PLACES_FILTER, null, ['things' => $things, 'except' => $box, 'within' => $within]);
        $places = [];

        foreach (is_array($answer) ? $answer : [] as $thing => $at) {
            foreach (is_array($at) ? $at : [] as $place => $pieces) {
                if (is_numeric($pieces) && (float) $pieces > 0.0) {
                    $places[(int) $thing][(int) $place] = (float) $pieces;
                }
            }
        }

        return $places;
    }

    /**
     * Stefan 23.12. «einer der Posten gesperrt ist, aber … steht da frei»: what lies at the places outside the box in blocked
     * lots (D-1342), with the stock module's reason — shown under the line, never offered. Empty with a stock without it.
     *
     * @param list<int> $things
     * @return array<int, array<int, list<array{lot: int, quantity: float, reason: string}>>> thing → place → blocked lots
     */
    public function blockedPlacesOf(array $things, int $box): array
    {
        if ($things === [] || ! has_filter(self::BLOCKED_PLACES_FILTER)) {
            return [];
        }

        $answer = apply_filters(self::BLOCKED_PLACES_FILTER, null, ['things' => $things, 'except' => $box]);
        $out    = [];

        foreach (is_array($answer) ? $answer : [] as $thing => $at) {
            foreach (is_array($at) ? $at : [] as $place => $lots) {
                foreach (is_array($lots) ? $lots : [] as $lot) {
                    if (is_array($lot) && (int) ($lot['lot'] ?? 0) > 0 && (float) ($lot['quantity'] ?? 0) > 0.0) {
                        $out[(int) $thing][(int) $place][] = ['lot' => (int) $lot['lot'], 'quantity' => (float) $lot['quantity'], 'reason' => (string) ($lot['reason'] ?? 'test')];
                    }
                }
            }
        }

        return $out;
    }

    /** The stock module's «Test» list, where a blocked lot gets its result (D-1342); null without the stock module. */
    public function testListUrl(): ?string
    {
        $page = \TaxmodStock\WordPress\Admin\InboundPage::class;

        return class_exists($page) ? add_query_arg(['page' => $page::PAGE, 'tab' => 'test'], admin_url('admin.php')) : null;
    }

    /** D-1301: reservations with the order as subject (D-1083), and «Box leer räumen». */
    public const RESERVE_FILTER      = 'taxmod_stock_reserve';
    /** Stefan 07.12.: per Bezug and thing what is announced, in a supplier's draft and ordered (Lager). */
    public const SUPPLY_FILTER       = 'taxmod_stock_supply_of';
    public const RESERVATIONS_FILTER = 'taxmod_stock_reservations_of';
    public const RETURN_FILTER       = 'taxmod_stock_book_return';

    public function canReserve(): bool
    {
        return has_filter(self::RESERVE_FILTER) && has_filter(self::RESERVATIONS_FILTER);
    }

    /** @var array<string, mixed> the stock's answer per set of orders, for this request (his report 16.11.: slow lists) */
    private array $reservationLines = [];

    /**
     * The stock's open reservation lines of these orders, asked once per request: the list and the order page read them
     * for what is reserved and for what is assigned, and each ask builds the stock's ledger anew.
     *
     * @param list<int> $orders
     */
    private function reservationLines(array $orders): mixed // mixed: whatever the stock's filter answers, checked by the callers
    {
        $key = implode(',', $orders);

        return $this->reservationLines[$key] ??= self::withTheirPlace(apply_filters(self::RESERVATIONS_FILTER, null, ['subjects' => array_values($orders)]));
    }

    /** F58: each reservation line's places narrowed to the place it was taken at ({@see Staging::placesOf()}). */
    private static function withTheirPlace(mixed $answer): mixed
    {
        if (! is_array($answer)) {
            return $answer;
        }

        foreach ($answer as $order => $lines) {
            foreach (is_array($lines) ? $lines : [] as $i => $line) {
                if (is_array($line) && is_array($line['places'] ?? null)) {
                    $answer[$order][$i]['places'] = Staging::placesOf($line);
                }
            }
        }

        return $answer;
    }

    /**
     * The open reservations of these orders, per part, asked once for all (CD-7).
     *
     * A reservation whose lot already lies in the order's box is left out: the box counts it (his report 16.11.).
     *
     * @param list<int> $orders
     * @param array<int, int|null> $boxes order → its box
     * @return array<int, array<int, float>> order → thing → pieces reserved outside the box
     */
    public function reservedFor(array $orders, array $boxes = []): array
    {
        if ($orders === [] || ! has_filter(self::RESERVATIONS_FILTER)) {
            return [];
        }

        $answer = $this->reservationLines($orders);
        $out    = [];

        foreach (is_array($answer) ? $answer : [] as $order => $lines) {
            foreach (is_array($lines) ? $lines : [] as $line) {
                if (is_array($line) && (int) ($line['thing'] ?? 0) > 0) {
                    $box    = $boxes[(int) $order] ?? null;
                    $inBox  = $box !== null && is_array($line['places'] ?? null) ? (float) ($line['places'][$box] ?? 0.0) : 0.0;
                    $pieces = max(0.0, (float) ($line['quantity'] ?? 0) - $inBox);
                    $out[(int) $order][(int) $line['thing']] = ($out[(int) $order][(int) $line['thing']] ?? 0.0) + $pieces;
                }
            }
        }

        return $out;
    }

    /**
     * D-1582: what each order's reservation names inside its own box — given to it there, not shared by age.
     *
     * @param list<int> $orders
     * @param array<int, int|null> $boxes order → box
     * @return array<int, array<int, float>> order → thing → pieces
     */
    public function givenInBox(array $orders, array $boxes): array
    {
        if ($orders === [] || ! has_filter(self::RESERVATIONS_FILTER)) {
            return [];
        }

        $answer = $this->reservationLines($orders);
        $out    = [];

        foreach (is_array($answer) ? $answer : [] as $order => $lines) {
            $box = $boxes[(int) $order] ?? null;

            foreach ($box === null || ! is_array($lines) ? [] : $lines as $line) {
                // e2e 11.12. (E3, INF-158): a reservation names no place — its pieces are taken to lie outside the box first, so
                // what another order picks of the same lot's free part into the box does not count as given to this one.
                $places  = is_array($line) && is_array($line['places'] ?? null) ? array_map('floatval', $line['places']) : [];
                $inBox   = $places[$box] ?? 0.0;
                $outside = max(0.0, array_sum($places) - $inBox);
                $pieces  = min($inBox, max(0.0, (float) ($line['quantity'] ?? 0) - $outside));

                if ($pieces > 0.0 && (int) ($line['thing'] ?? 0) > 0) {
                    $out[(int) $order][(int) $line['thing']] = ($out[(int) $order][(int) $line['thing']] ?? 0.0) + $pieces;
                }
            }
        }

        return $out;
    }

    /**
     * D-1582: the project a box belongs to, 0 for none. Asks the stock without pieces where the boxes were not read yet:
     * profiled 26.12. live, each reserve read the whole book only to count pieces this never looks at.
     */
    public function projectOfBox(?int $box): int
    {
        if ($box === null) {
            return 0;
        }

        $writes = ModelDoor::writes();
        $boxes  = self::$boxes !== null && self::$boxes[0] === $writes ? self::$boxes[1] : null;

        if ($boxes === null) {
            if (self::$owners === null || self::$owners[0] !== $writes) {
                self::$owners = [$writes, $this->projectBoxesNow(false)];
            }

            $boxes = self::$owners[1];
        }

        return (int) ($boxes[$box]['project'] ?? 0);
    }

    /**
     * D-1387: what is assigned to each position of these orders — the reservations that name a position, one read for all
     * orders (CD-7).
     *
     * @param list<int> $orders
     * @return array<int, array<int, list<array{thing: int, quantity: float, places: array<int, float>}>>> order → position → reservations
     */
    public function assignments(array $orders): array
    {
        if ($orders === [] || ! has_filter(self::RESERVATIONS_FILTER)) {
            return [];
        }

        $answer = $this->reservationLines($orders);
        $out    = [];

        foreach (is_array($answer) ? $answer : [] as $order => $lines) {
            foreach (is_array($lines) ? $lines : [] as $line) {
                $position = is_array($line) ? (int) ($line['position'] ?? 0) : 0;

                if ($position > 0 && (int) ($line['thing'] ?? 0) > 0) {
                    $out[(int) $order][$position][] = [
                        'thing'    => (int) $line['thing'],
                        'quantity' => (float) ($line['quantity'] ?? 0),
                        'places'   => array_map('floatval', is_array($line['places'] ?? null) ? $line['places'] : []),
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * The reservations of an order that name no position — those ticked in the pick list and reserved where they lie (D-1301).
     * They count as there, so the pick list shows them as reserved rows (his report 16.11.: after «reservieren» the list was gone).
     *
     * @return array<int, list<array{thing: int, quantity: float, places: array<int, float>}>> thing → reservations
     */
    public function looseReservations(int $order): array
    {
        if (! has_filter(self::RESERVATIONS_FILTER)) {
            return [];
        }

        $answer = $this->reservationLines([$order]);
        $out    = [];

        foreach (is_array($answer[$order] ?? null) ? $answer[$order] : [] as $line) {
            if (is_array($line) && (int) ($line['position'] ?? 0) === 0 && (int) ($line['thing'] ?? 0) > 0) {
                $out[(int) $line['thing']][] = [
                    'thing'    => (int) $line['thing'],
                    'quantity' => (float) ($line['quantity'] ?? 0),
                    'places'   => array_map('floatval', is_array($line['places'] ?? null) ? $line['places'] : []),
                ];
            }
        }

        return $out;
    }

    /**
     * Every open reservation line of an order with its stock line id, for the staging table (spec. §3) and for changing or
     * releasing a reservation (his word 16.11. «reservierung ändern sollte auch möglich sein»).
     *
     * @return list<array{line: int, thing: int, quantity: float, places: array<int, float>, position: int}>
     */
    public function reservationRows(int $order): array
    {
        if (! has_filter(self::RESERVATIONS_FILTER)) {
            return [];
        }

        $answer = $this->reservationLines([$order]);
        $out    = [];

        foreach (is_array($answer[$order] ?? null) ? $answer[$order] : [] as $line) {
            if (is_array($line) && (int) ($line['line'] ?? 0) > 0 && (int) ($line['thing'] ?? 0) > 0 && (float) ($line['quantity'] ?? 0) > 0.0) {
                $out[] = [
                    'line'     => (int) $line['line'],
                    'thing'    => (int) $line['thing'],
                    'quantity' => (float) $line['quantity'],
                    'places'   => array_map('floatval', is_array($line['places'] ?? null) ? $line['places'] : []),
                    'position' => (int) ($line['position'] ?? 0),
                ];
            }
        }

        return $out;
    }

    /**
     * Stefan 26.12.2026: how many reservation lines each of these orders holds — an order in planning keeps them, the list says
     * so; one read for all (CD-7), the same the list's other reservation reads share.
     *
     * @param list<int> $orders
     * @return array<int, int> order → lines with pieces
     */
    public function reservationCounts(array $orders): array
    {
        if ($orders === [] || ! has_filter(self::RESERVATIONS_FILTER)) {
            return [];
        }

        $out = [];

        foreach ((array) $this->reservationLines($orders) as $order => $lines) {
            $out[(int) $order] = count(array_filter(is_array($lines) ? $lines : [], static fn (mixed $line): bool => is_array($line) && (float) ($line['quantity'] ?? 0) > 0.0));
        }

        return $out;
    }

    /** Whether reservations can be given free (D-1301). */
    public function canRelease(): bool
    {
        return $this->canReserve() && has_filter(self::RELEASE_FILTER);
    }

    /**
     * Gives reservation lines of an order free in one Storno at the stock module; null gives all of them.
     *
     * @param list<int>|null $lines
     */
    public function release(int $order, ?array $lines): void
    {
        if (! $this->canRelease()) {
            throw ManufacturingError::stockRefused(__('The stock does not offer releasing reservations yet.', 'taxmod-manufacturing'));
        }

        if ($lines === [] || ($lines === null && $this->reservationRows($order) === [])) {
            return;
        }

        $done = apply_filters(self::RELEASE_FILTER, null, ['subject' => $order, 'lines' => $lines]);
        $this->reservationLines = [];

        if (is_wp_error($done)) {
            throw ManufacturingError::stockRefused($done->get_error_message());
        }
    }

    /**
     * The parts lists of an order with what is assigned to its positions (D-1387).
     *
     * @param array<int, list<array<string, mixed>>> $lists revision → positions
     * @param array<int, list<array{thing: int}>>|null $assigned position → reservations, from {@see assignments()}; null reads them
     * @return array<int, list<array<string, mixed>>>
     */
    public function assignedLists(BuildOrder $order, array $lists, ?array $assigned = null, bool $fit = true): array
    {
        $assigned ??= $this->assignments([$order->id])[$order->id] ?? [];
        // D-1737: the guide material stays the position's own where it is reserved; other reserved materials mix in.
        $guide      = [];

        foreach ($lists as $positions) {
            foreach ($positions as $position) {
                $guide[(int) $position['id']] = (int) $position['thing'];
            }
        }

        $things     = Demand::ownOfAssigned($assigned, $guide);
        // E43 (e2e 12.12.): where a stand-in replaced the guide, the guide still in the box keeps the position (read only then).
        // Live 20.12. (138338): the guide reserved where it lies names no position (D-1387) — it keeps the position like the box.
        if (array_diff_assoc(array_intersect_key($guide, $things), $things) !== []) {
            $things = Demand::ownOfAssigned($assigned, $guide, Demand::withLoose($this->presentIn($order->box), $this->looseReservations($order->id)));
        }
        $strips     = $this->assignedStrips($lists, $things);
        $lists      = Demand::withAssigned($lists, $things, $strips);
        // A strip counted per strip is never mixed (D-1724): its pieces per strip belong to one material.
        $lists      = Demand::withMixed($lists, array_diff_key($assigned, $strips));

        // D-1642: a position with demands takes what fits them from the box; lists of many orders do it once with fittingLists().
        return $fit && self::hasDemands($lists) ? ($this->fittingLists([$order->id => $lists], [$order->id => $this->presentIn($order->box)])[$order->id] ?? $lists) : $lists;
    }

    /**
     * D-1724: per position assigned another strip, the pieces one strip of it gives — single strips for a piece of more rows
     * (2×40 from 2 × 1×40: ½), a longer strip reserved before the staging cut it (1×40 for 1×12: 3) — read only when some
     * position is assigned another material (CD-7).
     *
     * @param array<int, list<array<string, mixed>>> $lists revision → positions
     * @param array<int, int> $assigned position → material
     * @return array<int, int> position → pieces per strip
     */
    private function assignedStrips(array $lists, array $assigned): array
    {
        $own = [];

        foreach ($lists as $positions) {
            foreach ($positions as $position) {
                $to = $assigned[(int) $position['id']] ?? 0;

                // A piece already counted in pins (D-1398) or whole strips (#206) is not a length material.
                if ($to > 0 && $to !== (int) $position['thing'] && (int) ($position['piece'] ?? 0) === 0 && (int) ($position['cut'] ?? 0) === 0) {
                    $own[(int) $position['id']] = (int) $position['thing'];
                }
            }
        }

        if ($own === []) {
            return [];
        }

        $both    = array_values(array_unique([...array_values($own), ...array_values(array_intersect_key($assigned, $own))]));
        $pins    = $this->partPins($both);
        $rows    = $this->partRows($both);
        $partOf  = array_intersect_key($assigned, $own);
        $piece   = array_filter(array_map(static fn (int $thing): int => $pins[$thing] ?? 0, $own));
        $pRows   = array_map(static fn (int $thing): int => $rows[$thing] ?? 1, $own);
        // D-1724: new choices of a longer strip are cut in the staging first ({@see reserve()}); a longer strip still reserved
        // for a position from before (Stefan 07.12., 131636: 1×40 for 2 × 1×12) counts the pieces it gives, not one per piece.

        return Demand::piecesPerStrip($piece, $pRows, $partOf, $pins, $rows, [], []);
    }

    /**
     * D-1642: the lists of these orders with what fits each position's demands from its box — one comparison for all (CD-7).
     *
     * @param array<int, array<int, list<array<string, mixed>>>> $own     order → revision → positions
     * @param array<int, array<int, float>>                      $present order → thing → pieces in its box
     * @return array<int, array<int, list<array<string, mixed>>>>
     */
    public function fittingLists(array $own, array $present): array
    {
        $asked = [];

        foreach ($own as $order => $lists) {
            $there = array_keys(array_filter($present[$order] ?? [], static fn (float $q): bool => $q > 1e-9));

            foreach ($there === [] ? [] : $lists as $positions) {
                foreach ($positions as $position) {
                    if (($position['demands'] ?? []) !== [] && (int) ($position['thing'] ?? 0) > 0) {
                        $asked[$order . ':' . (int) $position['id']] = ['record' => (int) $position['thing'], 'candidates' => array_map('intval', $there), 'demands' => $position['demands']];
                    }
                }
            }
        }

        $answer = $this->modelFittingKeyValuesOf($asked);

        foreach ($own as $order => $lists) {
            $fits = [];

            foreach ($answer as $key => $things) {
                [$of, $position] = array_map('intval', explode(':', (string) $key, 2) + [1 => '0']);

                if ($of === (int) $order) {
                    $fits[$position] = $things;
                }
            }

            $own[$order] = Demand::withFitting($lists, Demand::fitsWithAlternatives($lists, $fits), $present[$order] ?? []);
        }

        return $own;
    }

    /** @param array<int, list<array<string, mixed>>> $lists */
    private static function hasDemands(array $lists): bool
    {
        foreach ($lists as $positions) {
            foreach ($positions as $position) {
                if (($position['demands'] ?? []) !== [] || ($position['alternatives'] ?? []) !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * What counts as there for an order: its box and what is reserved for it (D-1301 «Gebinde und Reservierung»).
     *
     * @param array<int, float>|null $reserved thing → pieces, from {@see reservedFor()}; null asks for this order alone
     * @param array<int, float>|null $present thing → pieces in its box, from {@see presentInEach()}; null reads the box
     * @return array<int, float> thing → pieces
     */
    public function available(BuildOrder $order, ?array $reserved = null, ?array $present = null): array
    {
        $there = $present ?? $this->presentIn($order->box);

        foreach ($reserved ?? ($this->reservedFor([$order->id], [$order->id => $order->box])[$order->id] ?? []) as $thing => $pieces) {
            $there[$thing] = ($there[$thing] ?? 0.0) + $pieces;
        }

        return $there;
    }

    /**
     * Reserves parts for the order where they lie (D-1083): one act at the stock module, which picks the lots at each place.
     *
     * @param list<array{thing: int, from: int, qty: float}> $lines from the picking list
     */
    public function reserve(int $order, array $lines, string $today, bool $cut = true): void
    {
        $built = $this->order($order);
        $lines = $cut ? $this->cutInstead($built, $lines, $today) : $lines;
        $rows  = [];

        foreach ($lines as $line) {
            if ($line['qty'] > 0.0) {
                // D-1387: a line chosen for a position keeps it, so the position counts with that material.
                $rows[] = ['thing' => $line['thing'], 'place' => $line['from'], 'quantity' => (string) $line['qty']] + (($line['position'] ?? 0) > 0 ? ['position' => $line['position']] : [])
                    // D-1724: pieces just cut name their lot — the stock need not look for them at the box.
                    + (($line['lot'] ?? 0) > 0 ? ['lot' => $line['lot']] : []);
            }
        }

        if ($rows === []) {
            return;
        }

        if (! has_filter(self::RESERVE_FILTER)) {
            throw ManufacturingError::stockRefused(__('The stock does not offer reserving yet.', 'taxmod-manufacturing'));
        }

        // D-1582: the order's project, so the stock gives it what lies in that project's box.
        $answer = apply_filters(self::RESERVE_FILTER, null, ['subject' => $order, 'rows' => $rows, 'deadline' => '', 'date' => $today, 'title' => $built->label, 'project' => $this->projectOfBox($built->box)]);
        $this->reservationLines = [];

        if (is_wp_error($answer)) {
            throw ManufacturingError::stockRefused($answer->get_error_message());
        }
    }

    /**
     * D-1724, Prüftor 06.12.: a longer strip chosen for a position of a length material («U1 · 1×12 · 2» from a 1×40) is not
     * reserved whole — the staging cuts it at once (D-1328 «Ablängen»): the strip leaves, the pieces the position still
     * needs come into the order's box, the rest stays as its own length (D-1596). Every other line is handed back as it is.
     * A longer single strip for a piece of more rows is cut into single pieces of the piece's columns (D-1724, e2e 06.12.),
     * which are reserved for the position in the box.
     *
     * @param list<array{thing: int, from: int, qty: float, position?: int}> $lines
     * @return list<array{thing: int, from: int, qty: float, position?: int}> the lines still to reserve
     */
    private function cutInstead(BuildOrder $built, array $lines, string $today): array
    {
        $chosen = array_filter($lines, static fn (array $line): bool => ($line['position'] ?? 0) > 0 && $line['qty'] > 0.0);

        if ($chosen === [] || $built->box === null || ! $this->canCut()) {
            return $lines;
        }

        $own = [];
        $need = [];

        foreach ($this->partsLists(array_map(static fn (Assembly $a): int => $a->revision, $built->assemblies)) as $positions) {
            foreach ($positions as $position) {
                $own[(int) $position['id']]  = (int) $position['thing'];
                $need[(int) $position['id']] = (int) ($position['piece'] ?? 0) === 0 && (int) ($position['cut'] ?? 0) === 0 ? (float) $position['count'] * $built->count : 0.0;
            }
        }

        $things = array_values(array_unique([...array_values($own), ...array_column($chosen, 'thing')]));
        $pins   = $this->partPins($things);
        $rows   = $this->partRows($things);
        [$loss] = $this->stripStock(array_values(array_unique(array_column($chosen, 'thing'))));
        $keep   = [];
        $cuts   = [];
        $after  = [];

        foreach ($lines as $i => $line) {
            $position = (int) ($line['position'] ?? 0);
            $piece    = $own[$position] ?? 0;
            $per      = isset($chosen[$i]) && $piece > 0 && $piece !== $line['thing'] && ($need[$position] ?? 0.0) > 0.0
                ? Demand::piecesPerStrip([$position => $pins[$piece] ?? 0], [$position => $rows[$piece] ?? 1], [$position => $line['thing']], $pins, $rows, [], $loss)[$position] ?? 0.0
                : 0.0;
            $whole    = $per > 0.0 && intdiv($pins[$piece] ?? 0, max(1, $rows[$piece] ?? 1)) === intdiv($pins[$line['thing']] ?? 0, max(1, $rows[$line['thing']] ?? 1));

            if ($per <= 0.0 || $whole) {
                $keep[] = $line;
                continue;
            }

            // D-1724: a single strip for a piece of more rows is cut into single pieces (2×4 from 1×40), reserved for the position.
            $single = ($rows[$piece] ?? 1) !== ($rows[$line['thing']] ?? 1);
            $pieces = (int) min(floor($line['qty'] * $per + 1e-9), ceil($need[$position] - 1e-9));
            $source = null;

            foreach ($this->cutSources([$piece => (float) $pieces], $built->box)[$piece] ?? [] as $candidate) {
                if ($candidate['thing'] === $line['thing'] && $candidate['place'] === $line['from'] && ($candidate['single'] > 0) === $single) {
                    $source = $candidate;
                    break;
                }
            }

            if ($source === null || $pieces < 1) {
                throw ManufacturingError::stockRefused(__('This strip cannot be cut to length here: please split it in the stock.', 'taxmod-manufacturing'));
            }

            $cuts[]  = ['from' => $source['lot'], 'thing' => $piece, 'pieces' => $pieces];
            $after[] = $single ? $position : 0;
        }

        if ($cuts !== []) {
            foreach ($this->bookCut($built->id, $cuts, $today) as $i => $made) {
                if ($after[$i] > 0) {
                    $keep[] = ['thing' => $made['thing'], 'from' => (int) $built->box, 'qty' => (float) $made['quantity'], 'position' => $after[$i], 'lot' => $made['lot']];
                }
            }
        }

        return $keep;
    }

    /**
     * Stefan 19.12. (Rückweg-Liste): the Umbuchung «Gebinde leer räumen» names itself, so the order's list «Umgebucht» tells it
     * from a pick and its Storno says «back into the container», not «back to their place».
     */
    public static function emptiedTitle(string $order): string
    {
        /* translators: %s: the order's label */
        return sprintf(__('%s · container emptied', 'taxmod-manufacturing'), $order);
    }

    /** «Box leer räumen» (his word 11.11.): everything in the box goes back to where it came from, one transfer. */
    public function clearBox(int $order, string $today): void
    {
        $built = $this->order($order);

        if ($built->box === null) {
            throw ManufacturingError::stockRefused(__('No container is assigned to the order.', 'taxmod-manufacturing'));
        }

        if (! has_filter(self::RETURN_FILTER)) {
            throw ManufacturingError::stockRefused(__('The stock does not offer booking back yet.', 'taxmod-manufacturing'));
        }

        $answer = apply_filters(self::RETURN_FILTER, null, ['box' => $built->box, 'reference' => $order, 'date' => $today, 'title' => self::emptiedTitle($built->label)]);

        if (is_wp_error($answer)) {
            throw ManufacturingError::stockRefused($answer->get_error_message());
        }
    }

    /** D-1302: parts lost while building go out of the box as Verbrauch › Defekt/Ausschuss (D-1297); the stock module books it. */
    public const SCRAP_FILTER = 'taxmod_stock_book_scrap';

    public function canScrap(): bool
    {
        return has_filter(self::SCRAP_FILTER);
    }

    /** D-1615: the stock takes back a scrap and the replacement picked for it, each by its own Storno. */
    public const CANCEL_LOSS_FILTER     = 'taxmod_stock_cancel_loss';
    public const CANCEL_TRANSFER_FILTER = 'taxmod_stock_cancel_transfer';

    public function canCancelScrap(): bool
    {
        return has_filter(self::CANCEL_LOSS_FILTER) && has_filter(self::CANCEL_TRANSFER_FILTER) && has_filter(self::BOOKINGS_FILTER);
    }

    /**
     * D-1615: scrap of one position, per reason one Vorgang «Defekt/Ausschuss» out of the order's box naming the order; with
     * `$replace` the same pieces are picked into the box from the stock outside it — the most first, other projects' boxes last
     * (D-1601) — naming the scrap as their Bezug, so its Storno finds them. All of it is one act (D-1605): it books whole or not
     * at all. «Bestückt» stays (Stefan 01.12. 07:02): a scrapped part was never fitted.
     *
     * @param list<array{0: float, 1: string}> $reasons pieces and reason, per line of the dialog
     * @return array{act: int|null, short: float} the act's number, and the pieces no stock was found for
     */
    public function scrapPosition(int $order, int $assembly, int $position, array $reasons, bool $replace, string $today): array
    {
        $reasons = array_values(array_filter($reasons, static fn (array $r): bool => $r[0] > 0.0));

        if ($reasons === []) {
            throw ManufacturingError::nothingSelected();
        }

        $built = $this->order($order);
        $part  = $built->assembly($assembly) ?? throw ManufacturingError::assemblyNotOfOrder($assembly, $order);

        if ($built->box === null) {
            throw ManufacturingError::stockRefused(__('No container is assigned to the order.', 'taxmod-manufacturing'));
        }

        if (! $this->canScrap()) {
            throw ManufacturingError::stockRefused(__('The stock does not offer booking scrap yet.', 'taxmod-manufacturing'));
        }

        $things = array_column($this->assignedLists($built, $this->partsLists([$part->revision]))[$part->revision] ?? [], 'thing', 'id');
        $things[0] = $part->boardThing();
        $thing  = (int) ($things[$position] ?? 0);

        if ($thing <= 0) {
            throw ManufacturingError::nothingSelected();
        }

        $short  = 0.0;
        $act    = \Taxmod\WordPress\ModelDoor::inAct(function () use ($built, $thing, $reasons, $replace, $today, &$short): void {
            $places = $replace ? ($this->placesOf([$thing], (int) $built->box)[$thing] ?? []) : [];
            $foreign = $replace ? $this->foreignBoxes($built->box) : [];

            foreach ($reasons as [$pieces, $extra]) {
                $reason = __('Manufacturing scrap', 'taxmod-manufacturing') . ($extra === '' ? '' : ': ' . $extra);
                $deal   = $this->stockAnswer(apply_filters(self::SCRAP_FILTER, null, ['reference' => $built->id, 'place' => $built->box, 'lines' => [$thing => $pieces], 'reason' => $reason, 'title' => $built->label, 'date' => $today]));

                if (! $replace) {
                    continue;
                }

                $lines = [];

                foreach (Staging::spread($pieces, $places, null, $foreign) as $place => [, $take]) {
                    if ($place > 0 && $take > 0.0) {
                        $lines[]         = ['thing' => $thing, 'from' => $place, 'qty' => $take];
                        $places[$place] -= $take;
                        $pieces         -= $take;
                    }
                }

                $places = array_filter($places, static fn (float $left): bool => $left > 1e-9);
                $short += max(0.0, $pieces);

                if ($lines !== []) {
                    $this->stockAnswer(apply_filters(self::PICK_FILTER, null, ['reference' => $deal, 'place' => $built->box, 'lines' => $lines, 'title' => sprintf(__('Scrap replacement · %s', 'taxmod-manufacturing'), $built->label), 'date' => $today]));
                }
            }
        })['act'];

        return ['act' => $act, 'short' => $short];
    }

    /**
     * D-1615, D-1611: takes the chosen scraps of the order back, each with the replacement picked for it, in one act — the
     * replacement first, so a replacement already built in refuses the whole act with the stock's reason, nothing half done.
     *
     * @param list<int> $deals
     */
    public function cancelScraps(int $order, array $deals): ?int
    {
        if (! $this->canCancelScrap()) {
            throw ManufacturingError::stockRefused(__('The stock does not offer cancelling scrap yet.', 'taxmod-manufacturing'));
        }

        $own = array_filter($this->bookingsOf($order), static fn (array $b): bool => $b['kind'] === 'scrap' && ! $b['cancelled'] && in_array($b['deal'], $deals, true));

        if ($own === []) {
            throw ManufacturingError::nothingSelected();
        }

        $who = wp_get_current_user()->display_name;

        return \Taxmod\WordPress\ModelDoor::inAct(function () use ($own, $who): void {
            foreach ($own as $scrap) {
                foreach ($scrap['replacements'] as $replacement) {
                    if (! $replacement['cancelled']) {
                        $this->stockAnswer(apply_filters(self::CANCEL_TRANSFER_FILTER, null, ['deal' => $replacement['deal'], 'who' => $who]));
                    }
                }

                $this->stockAnswer(apply_filters(self::CANCEL_LOSS_FILTER, null, ['deal' => $scrap['deal'], 'who' => $who]));
            }
        })['act'];
    }

    /** D-1652: the first stock that writes a refill's position on its lines (Prüftor 02.12.); the version is the next release. */
    public const DEFER_STOCK_VERSION = '0.64.275';

    /**
     * D-1652: the model holds «Später bestücken» and «Nicht im Lieferumfang» at the assembly, and the stock books a refill
     * with its position — without that its Storno could not find it.
     */
    public function canDefer(): bool
    {
        $s = $this->structure();

        return $s->hasField('assembly_later') && $s->hasField('assembly_not_supplied')
            && defined('TAXMOD_STOCK_VERSION') && version_compare((string) TAXMOD_STOCK_VERSION, self::DEFER_STOCK_VERSION, '>=');
    }

    /**
     * D-1652 «Später bestücken»: the ticked positions belong to the board but are fitted later — «Fertig» neither needs nor
     * takes them, a reservation stays. Only before the assembly's first finished board: those took their parts already, and
     * «Nachbestücken» would charge them twice.
     *
     * @param list<int> $positions
     */
    public function deferPositions(int $order, int $assembly, array $positions): void
    {
        if (! $this->canDefer()) {
            throw ManufacturingError::notConfigured('fields.assembly_later');
        }

        $built = $this->order($order);
        $part  = $built->assembly($assembly) ?? throw ManufacturingError::assemblyNotOfOrder($assembly, $order);

        if ($positions === []) {
            throw ManufacturingError::nothingSelected();
        }

        if ($part->done > 0) {
            throw ManufacturingError::laterAfterDone($assembly);
        }

        $all     = array_column($this->partsLists([$part->revision])[$part->revision] ?? [], 'id');
        $changes = $this->orderChanges()->setDeferred($built, $assembly, [...$part->later, ...array_diff($positions, $part->unused)], array_diff($part->notSupplied, $positions), $all);

        if ($changes !== []) {
            $this->modelWrite($changes);
        }
    }

    /**
     * D-1652 «Nachbestücken» (and «Doch jetzt bestücken»): the chosen open positions are fitted now. Their parts for the boards
     * already finished are booked from the box and the order's reservations (D-1302), one Vorgang per position, so its Storno
     * finds it; the position leaves «später» or «nicht im Lieferumfang». Boards still to finish take the part at «Fertig» as
     * any other. One act.
     *
     * @param list<array{0: int, 1: int}> $picks assembly, position
     */
    public function refill(int $order, array $picks, string $today): ?int
    {
        if (! method_exists(\Taxmod\WordPress\ModelDoor::class, 'inAct')) {
            throw ManufacturingError::noActBracket();
        }

        if ($picks === []) {
            throw ManufacturingError::nothingSelected();
        }

        return \Taxmod\WordPress\ModelDoor::inAct(function () use ($order, $picks, $today): void {
            $this->refillNow($this->order($order), $picks, $today);
        })['act'];
    }

    /** @param list<array{0: int, 1: int}> $picks */
    private function refillNow(BuildOrder $built, array $picks, string $today): void
    {
        $lists = $this->partsLists(array_map(static fn (Assembly $a): int => $a->revision, $built->assemblies));
        $lists = $this->assignedLists($built, $lists);
        $refs  = [];
        $use   = [];
        $by    = [];

        foreach ($picks as [$assembly, $position]) {
            $part = $built->assembly($assembly) ?? throw ManufacturingError::assemblyNotOfOrder($assembly, $built->id);

            if (! in_array($position, $part->deferred(), true)) {
                continue;
            }

            $by[$assembly][] = $position;

            foreach ($lists[$part->revision] ?? [] as $row) {
                if ((int) $row['id'] === $position && (int) $row['thing'] > 0 && $part->done > 0) {
                    $use[$position] = [(int) $row['thing'] => $part->done * (float) $row['count']];
                    $refs[$position] = (string) $row['ref'];
                }
            }
        }

        if ($by === []) {
            throw ManufacturingError::nothingSelected();
        }

        if ($use !== []) {
            if (! has_filter(self::BOOK_FILTER) || self::buildPlace($built) === null) {
                throw ManufacturingError::stockRefused(__('No container is assigned to the order.', 'taxmod-manufacturing'));
            }

            $all   = [];

            foreach ($use as $lines) {
                foreach ($lines as $thing => $n) {
                    $all[$thing] = ($all[$thing] ?? 0.0) + $n;
                }
            }

            $short = Demand::shortfall($all, Demand::together($this->presentIn($built->box), $this->reservedFor([$built->id], [$built->id => $built->box])[$built->id] ?? []));

            if ($short !== []) {
                $names = $this->labelsOf(array_keys($short));

                throw ManufacturingError::shortAtFinish(implode(', ', array_map(static fn (int $thing, float $n): string => ListPage::number($n, 2) . ' × ' . ($names[$thing] ?? '#' . $thing), array_keys($short), $short)));
            }

            foreach ($use as $position => $lines) {
                // Prüftor 02.12. (CD: no special case by display text): the position stands on the booking's lines, not in its title.
                $this->stockAnswer(apply_filters(self::BOOK_FILTER, null, ['reference' => $built->id, 'place' => self::buildPlace($built), 'lines' => $lines, 'title' => $this->refillTitle($built, $refs[$position] ?? ''), 'date' => $today, 'position' => $position]));
            }
        }

        $changes = [];

        foreach ($by as $assembly => $positions) {
            $part    = $built->assembly($assembly);
            $all     = array_column($lists[$part->revision] ?? [], 'id');
            $changes = [...$changes, ...$this->orderChanges()->setDeferred($built, $assembly, array_diff($part->later, $positions), array_diff($part->notSupplied, $positions), $all)];
        }

        if ($changes !== []) {
            $this->modelWrite($changes);
        }
    }

    /** D-1652: the title of a «Nachbestücken» Vorgang — words for the reader only; the position stands on its lines. */
    public function refillTitle(BuildOrder $order, string $ref): string
    {
        /* translators: 1: the order, 2: the reference designators of the position */
        return sprintf(__('%1$s · Fit later now %2$s', 'taxmod-manufacturing'), $order->label, $ref === '' ? '—' : $ref);
    }

    /**
     * D-1652, D-1611: the order's «Nachbestücken» Vorgänge — its consumptions whose lines name a parts-list position (stock
     * field «Position» of a line), each with the assembly whose revision holds that position.
     *
     * @return list<array{deal: int, date: string, assembly: int, position: int, lines: array<int, float>, cancelled: bool}>
     */
    public function refillsOf(BuildOrder $order): array
    {
        $deals = array_filter($this->bookingsOf($order->id), static fn (array $d): bool => $d['kind'] === 'consumption' && $d['positions'] !== []);

        if ($deals === []) {
            return [];
        }

        $owner = [];

        foreach ($this->partsLists(array_map(static fn (Assembly $a): int => $a->revision, $order->assemblies)) as $revision => $rows) {
            foreach ($order->assemblies as $part) {
                if ($part->revision === $revision) {
                    foreach ($rows as $row) {
                        $owner[(int) $row['id']] = $part->id;
                    }
                }
            }
        }

        $out = [];

        foreach ($deals as $deal) {
            foreach ($deal['positions'] as $position) {
                if (isset($owner[$position])) {
                    $out[] = ['deal' => $deal['deal'], 'date' => $deal['date'], 'assembly' => $owner[$position], 'position' => $position, 'lines' => $deal['lines'], 'cancelled' => $deal['cancelled']];
                }
            }
        }

        return $out;
    }

    /**
     * D-1652, D-1611: «Nachbestückung stornieren» — the chosen Vorgänge taken back as a Storno (D-1036, the parts return where
     * they were taken) and their positions open again as «später». One act.
     *
     * @param list<int> $deals
     */
    public function cancelRefills(int $order, array $deals): ?int
    {
        if (! $this->canCancelScrap()) {
            throw ManufacturingError::stockRefused(__('The stock does not offer cancelling bookings yet.', 'taxmod-manufacturing'));
        }

        $built = $this->order($order);
        $own   = array_filter($this->refillsOf($built), static fn (array $r): bool => ! $r['cancelled'] && in_array($r['deal'], $deals, true));

        if ($own === []) {
            throw ManufacturingError::nothingSelected();
        }

        $who = wp_get_current_user()->display_name;

        return \Taxmod\WordPress\ModelDoor::inAct(function () use ($built, $own, $who): void {
            $back = [];

            foreach ($own as $refill) {
                $this->stockAnswer(apply_filters(self::CANCEL_LOSS_FILTER, null, ['deal' => $refill['deal'], 'who' => $who]));
                $back[$refill['assembly']][] = $refill['position'];
            }

            $this->reopenDeferred($built, $back, false);
        })['act'];
    }

    /**
     * Positions back to «später»: from a Storno (they were refilled) or from «Zurück in Test» (they were not supplied).
     *
     * @param array<int, list<int>> $back assembly → positions
     */
    private function reopenDeferred(BuildOrder $built, array $back, bool $fromNotSupplied): void
    {
        $lists   = $this->partsLists(array_map(static fn (Assembly $a): int => $a->revision, $built->assemblies));
        $changes = [];

        foreach ($back as $assembly => $positions) {
            $part    = $built->assembly($assembly) ?? throw ManufacturingError::assemblyNotOfOrder($assembly, $built->id);
            $changes = [...$changes, ...$this->orderChanges()->setDeferred($built, $assembly, [...$part->later, ...$positions],
                $fromNotSupplied ? array_diff($part->notSupplied, $positions) : $part->notSupplied, array_column($lists[$part->revision] ?? [], 'id'))];
        }

        if ($changes !== []) {
            $this->modelWrite($changes);
        }
    }

    /**
     * D-1653: the positions still «später» at «Fertiggestellt» — each must be answered «Nachbestücken» or «Nicht im Lieferumfang».
     *
     * @return list<array{assembly: int, position: int, ref: string, thing: int}>
     */
    public function openLater(BuildOrder $order): array
    {
        if (! $this->canDefer() || array_filter($order->assemblies, static fn (Assembly $a): bool => $a->later !== []) === []) {
            return [];
        }

        $lists = $this->partsLists(array_map(static fn (Assembly $a): int => $a->revision, $order->assemblies));
        $out   = [];

        foreach ($order->assemblies as $part) {
            foreach ($lists[$part->revision] ?? [] as $row) {
                if (in_array((int) $row['id'], $part->later, true)) {
                    $out[] = ['assembly' => $part->id, 'position' => (int) $row['id'], 'ref' => (string) $row['ref'], 'thing' => (int) $row['thing']];
                }
            }
        }

        return $out;
    }

    /**
     * D-1653, inside the act of «Fertiggestellt»: each open position refilled (booked) or moved to «Nicht im Lieferumfang».
     *
     * @param array<string, string> $choices "assembly:position" → 'refill' | 'omit'
     */
    private function settleLater(int $order, array $choices, string $today): void
    {
        $built = $this->order($order);
        $open  = $this->openLater($built);

        if ($open === []) {
            return;
        }

        $undecided = array_filter($open, static fn (array $o): bool => ! in_array($choices[$o['assembly'] . ':' . $o['position']] ?? '', ['refill', 'omit'], true));

        if ($undecided !== []) {
            throw ManufacturingError::deferredUndecided(implode(', ', array_map(static fn (array $o): string => $o['ref'] === '' ? '#' . $o['position'] : $o['ref'], $undecided)));
        }

        $refill = array_values(array_map(static fn (array $o): array => [$o['assembly'], $o['position']], array_filter($open, static fn (array $o): bool => $choices[$o['assembly'] . ':' . $o['position']] === 'refill')));
        $omit   = [];

        foreach ($open as $o) {
            if ($choices[$o['assembly'] . ':' . $o['position']] === 'omit') {
                $omit[$o['assembly']][] = $o['position'];
            }
        }

        if ($refill !== []) {
            $this->refillNow($built, $refill, $today);
            $built = $this->order($order);
        }

        $lists   = $this->partsLists(array_map(static fn (Assembly $a): int => $a->revision, $built->assemblies));
        $changes = [];

        foreach ($omit as $assembly => $positions) {
            $part    = $built->assembly($assembly);
            $changes = [...$changes, ...$this->orderChanges()->setDeferred($built, $assembly, array_diff($part->later, $positions), [...$part->notSupplied, ...$positions], array_column($lists[$part->revision] ?? [], 'id'))];
        }

        if ($changes !== []) {
            $this->modelWrite($changes);
        }
    }

    /**
     * D-1653 for the Verkauf: what boards of these materials are delivered without — read from their orders, nothing stored
     * twice. One read of the orders and one of the materials (CD-7); an order cancelled or failed says nothing.
     *
     * ⚠️ *INFERRED (beim Bau): by material, not by the lot sold — the sale knows the material until it books a lot. Each order
     * with such boards is named, so a sale of several orders' boards shows each.*
     *
     * @param list<int> $materials
     * @return array<int, list<string>> material → «Auftrag …: Nicht im Lieferumfang: JP1 (Jumper)»
     */
    public function notSuppliedOf(array $materials): array
    {
        if ($materials === [] || ! $this->canDefer()) {
            return [];
        }

        $orders = array_filter($this->orders(), static fn (BuildOrder $o): bool => ! in_array($o->step, ['order_cancelled', 'order_failed'], true)
            && array_filter($o->assemblies, static fn (Assembly $a): bool => $a->notSupplied !== []) !== []);

        if ($orders === []) {
            return [];
        }

        $revisions = array_values(array_unique(array_merge(...array_map(static fn (BuildOrder $o): array => array_column($o->assemblies, 'revision'), array_values($orders)))));
        $made      = $this->existingMaterials($revisions);
        $lists     = $this->partsLists($revisions);
        $names     = $this->labelsOf(array_values(array_unique(array_merge([], ...array_map(static fn (array $l): array => array_column($l, 'thing'), array_values($lists))))));
        $out       = [];

        foreach ($orders as $order) {
            foreach ($order->assemblies as $part) {
                $material = (int) ($made[$part->revision] ?? 0);

                if ($part->notSupplied === [] || ! in_array($material, $materials, true)) {
                    continue;
                }

                $what = [];

                foreach ($lists[$part->revision] ?? [] as $row) {
                    if (in_array((int) $row['id'], $part->notSupplied, true)) {
                        $what[] = trim(((string) $row['ref'] ?: '#' . $row['id']) . ' (' . ($names[(int) $row['thing']] ?? '#' . $row['thing']) . ')');
                    }
                }

                /* translators: 1: the build order, 2: the positions, «JP1 (Jumper)» */
                $out[$material][] = sprintf(__('%1$s: Not included: %2$s', 'taxmod-manufacturing'), $order->label, implode(', ', $what));
            }
        }

        return $out;
    }

    /** The stock's answer to a booking: its Vorgang's id, else the refusal as the order's error. */
    private function stockAnswer(mixed $answer): int // mixed: whatever the stock's filter answers, checked here
    {
        if (is_wp_error($answer)) {
            throw ManufacturingError::stockRefused($answer->get_error_message());
        }

        if (! is_int($answer)) {
            throw ManufacturingError::stockRefused(__('The stock did not answer.', 'taxmod-manufacturing'));
        }

        return $answer;
    }

    public function canCut(): bool
    {
        return has_filter(self::CUT_SOURCES_FILTER) && has_filter(self::CUT_FILTER);
    }

    /**
     * Longer strips a missing strip can be cut from, asked once for all (CD-7); the stock module decides what is the same kind.
     *
     * @param array<int, float> $needs thing → pieces missing
     * @return array<int, list<array{thing: int, pins: int, lot: int, place: int, left: float, single: int, whole: bool}>> missing thing →
     *         sources; `single` > 0 (D-1724): single strips, that many per piece (2×4 from 1×40), `whole`: of the piece's length, uncut
     */
    public function cutSources(array $needs, int $box): array
    {
        if ($needs === [] || ! $this->canCut()) {
            return [];
        }

        $answer = apply_filters(self::CUT_SOURCES_FILTER, null, ['things' => $needs, 'except' => $box]);
        $out    = [];

        foreach (is_array($answer) ? $answer : [] as $thing => $sources) {
            foreach (is_array($sources) ? $sources : [] as $source) {
                if (is_array($source) && isset($source['thing'], $source['lot'], $source['place'])) {
                    $out[(int) $thing][] = ['thing' => (int) $source['thing'], 'pins' => (int) ($source['pins'] ?? 0), 'lot' => (int) $source['lot'], 'place' => (int) $source['place'], 'left' => (float) ($source['left'] ?? 0), 'single' => (int) ($source['single'] ?? 0), 'whole' => false, 'gives' => (int) ($source['gives'] ?? 0)];
                }
            }
        }

        $single = array_keys(array_filter($out, static fn (array $sources): bool => array_filter(array_column($sources, 'single')) !== []));
        $pins   = $single === [] ? [] : $this->partPins($single);

        foreach ($single as $thing) {
            foreach ($out[$thing] as $i => $source) {
                // D-1724: single strips of the piece's own columns stand in uncut (2×40 from 2 × 1×40).
                $out[$thing][$i]['whole'] = $source['single'] > 0 && $source['pins'] * $source['single'] === ($pins[$thing] ?? 0);
            }
        }

        return $out;
    }

    /**
     * Books the ticked cuts as one transaction at the stock module: the long strip used, the pieces into the box, the rest
     * back at its place, the loss per cut (D-1178, D9).
     *
     * @param list<array{from: int, thing: int, pieces: int}> $cuts
     * @return list<array{thing: int, quantity: int, lot: int}> per cut, what came into the box and its lot (D-1724: single strips for a double piece)
     */
    public function bookCut(int $order, array $cuts, string $today): array
    {
        $built = $this->order($order);

        if ($built->box === null) {
            throw ManufacturingError::stockRefused(__('No container is assigned to the order.', 'taxmod-manufacturing'));
        }

        if (! has_filter(self::CUT_FILTER)) {
            throw ManufacturingError::stockRefused(__('The stock does not offer cutting to length yet.', 'taxmod-manufacturing'));
        }

        $answer = apply_filters(self::CUT_FILTER, null, ['reference' => $order, 'into' => $built->box, 'cuts' => $cuts, 'title' => $built->label, 'date' => $today, 'pieces' => true]);

        if (is_wp_error($answer)) {
            throw ManufacturingError::stockRefused($answer->get_error_message());
        }

        if ($answer === null) {
            throw ManufacturingError::stockRefused(__('The stock did not answer.', 'taxmod-manufacturing'));
        }

        $out = [];

        // An older stock answers the Vorgang alone: then each cut gave its own material.
        foreach (array_values($cuts) as $i => $cut) {
            $piece = is_array($answer) ? (($answer['pieces'] ?? [])[$i] ?? null) : null;
            $out[] = is_array($piece) && (int) ($piece['thing'] ?? 0) > 0
                ? ['thing' => (int) $piece['thing'], 'quantity' => (int) ($piece['quantity'] ?? 0), 'lot' => (int) ($piece['lot'] ?? 0)]
                : ['thing' => $cut['thing'], 'quantity' => $cut['pieces'], 'lot' => 0];
        }

        return $out;
    }

    /**
     * «Ablängen» rows of the staging (D-1328). D-1724 (e2e 06.12.): a source of single strips for a piece of more rows is
     * reserved for the positions of that piece — uncut where it has the piece's length (2×40 from 2 × 1×40), else cut
     * into single pieces first (2×4 from 1×40: 2 × 1×4 per piece), which then lie in the box.
     *
     * @param list<array{from: int, thing: int, pieces: int}> $cuts
     */
    public function cutForOrder(int $order, array $cuts, string $today): void
    {
        $built   = $this->order($order);
        $wanted  = [];

        foreach ($cuts as $cut) {
            $wanted[$cut['thing']] = ($wanted[$cut['thing']] ?? 0.0) + $cut['pieces'];
        }

        $sources = $this->cutSources($wanted, (int) $built->box);
        $stock   = [];
        $for     = [];
        $lines   = [];

        foreach ($cuts as $cut) {
            $source = null;

            foreach ($sources[$cut['thing']] ?? [] as $candidate) {
                if ($candidate['lot'] === $cut['from']) {
                    $source = $candidate;
                    break;
                }
            }

            if (($source['single'] ?? 0) < 1) {
                $stock[] = $cut;
                $for[]   = 0;
                continue;
            }

            if ($source['whole']) {
                // The strip has the piece's length: nothing to cut, two of them stand in for one piece.
                $lines[] = ['thing' => $source['thing'], 'from' => $source['place'], 'qty' => (float) ($cut['pieces'] * $source['single']), 'for' => $cut['thing']];
                continue;
            }

            $stock[] = $cut;
            $for[]   = $cut['thing'];
        }

        if ($stock !== []) {
            foreach ($this->bookCut($order, $stock, $today) as $i => $piece) {
                if ($for[$i] > 0) {
                    $lines[] = ['thing' => $piece['thing'], 'from' => (int) $built->box, 'qty' => (float) $piece['quantity'], 'for' => $for[$i], 'lot' => $piece['lot']];
                }
            }
        }

        if ($lines === []) {
            return;
        }

        try {
            $this->reserve($order, $this->forPositions($built, $lines), $today);
        } catch (ManufacturingError $refused) {
            // e2e 06.12.: a cut already booked must not end silently without its reservation.
            throw $stock === [] ? $refused : ManufacturingError::cutNotReserved($refused->detail);
        }
    }

    /**
     * D-1724: the positions of this order the single strips stand in for ({@see Demand::singleStripsFor()}).
     *
     * @param list<array{thing: int, from: int, qty: float, for: int}> $lines
     * @return list<array{thing: int, from: int, qty: float, position: int}>
     */
    private function forPositions(BuildOrder $built, array $lines): array
    {
        $need = [];

        foreach ($this->partsLists(array_map(static fn (Assembly $a): int => $a->revision, $built->assemblies)) as $positions) {
            foreach ($positions as $position) {
                $need[(int) $position['thing']][(int) $position['id']] = (float) $position['count'] * $built->count;
            }
        }

        if (array_diff(array_column($lines, 'for'), array_keys($need)) !== []) {
            throw ManufacturingError::stockRefused(__('No position of this order needs this strip.', 'taxmod-manufacturing'));
        }

        return Demand::singleStripsFor($lines, $need, $this->partRows(array_values(array_unique(array_column($lines, 'for')))));
    }

    /**
     * D-1535 (P4): plain strip → its round-contact counterpart, as the stock finds it (same kind, «Kontaktart»
     * Rundkontakt). Empty without the stock's filter.
     *
     * @param list<int> $things
     * @return array<int, int>
     */
    public function roundCounterparts(array $things): array
    {
        if ($things === [] || ! has_filter(self::ROUND_FILTER)) {
            return [];
        }

        $answer = apply_filters(self::ROUND_FILTER, null, ['things' => $things]);
        $out    = [];

        foreach (is_array($answer) ? $answer : [] as $thing => $round) {
            if ((int) $thing > 0 && is_numeric($round) && (int) $round > 0) {
                $out[(int) $thing] = (int) $round;
            }
        }

        return $out;
    }

    /**
     * D-1535 (P4) «Rundkontakt statt eckig»: each given position's missing pins are reserved as its plain strip's round
     * counterpart, from the place that holds most of it (D-1387: a substitute reserved for a position; the parts list
     * stays). A position whose strip has no counterpart in stock is left as it is.
     *
     * @param array<int, array{thing: int, quantity: float}> $positions position → plain strip and missing pins
     * @return int positions reserved
     */
    public function reserveRound(int $order, array $positions, string $today): int
    {
        $built  = $this->order($order);
        $round  = $this->roundCounterparts(array_values(array_unique(array_column($positions, 'thing'))));
        $places = $round === [] ? [] : $this->placesOf(array_values(array_unique($round)), (int) $built->box);
        // E40 (e2e 12.12.): a longer round strip is reserved whole, never cut into the plain piece ({@see Demand::roundLines()}).
        $both   = array_values(array_unique([...array_column($positions, 'thing'), ...array_values($round)]));
        $pins   = $round === [] ? [] : $this->partPins($both);
        $rows   = $round === [] ? [] : $this->partRows($both);
        [$loss] = $round === [] ? [[]] : $this->stripStock(array_values(array_unique(array_values($round))));
        $lines  = Demand::roundLines($positions, $round, $places, $pins, $rows, $loss);

        $this->reserve($order, $lines, $today, false);

        return count($lines);
    }

    /**
     * D-1535 (P1): how the stock would cut these pieces at each place — read only; the plan is the stock's
     * (D-1398), this module only shows it. Empty without the stock's filter.
     *
     * @param list<int>       $places
     * @param array<int, int> $cuts pins per piece → pieces
     * @return array<int, array{opened: int, strips: list<array{pins: int, whole: bool, cuts: array<int, int>, rest: int, scrap: int}>}>
     */
    public function pinCutPlans(int $thing, array $places, array $cuts): array
    {
        if ($places === [] || $cuts === [] || ! has_filter(self::PIN_CUT_PLANS_FILTER)) {
            return [];
        }

        $answer = apply_filters(self::PIN_CUT_PLANS_FILTER, null, ['thing' => $thing, 'places' => $places, 'cuts' => $cuts]);
        $out    = [];

        foreach (is_array($answer) ? $answer : [] as $place => $plan) {
            if (! is_array($plan) || ! is_array($plan['strips'] ?? null)) {
                continue;
            }

            $strips = [];

            foreach ($plan['strips'] as $strip) {
                if (is_array($strip)) {
                    $strips[] = ['pins' => (int) ($strip['pins'] ?? 0), 'whole' => (bool) ($strip['whole'] ?? false), 'cuts' => array_map('intval', is_array($strip['cuts'] ?? null) ? $strip['cuts'] : []), 'rest' => (int) ($strip['rest'] ?? 0), 'scrap' => (int) ($strip['scrap'] ?? 0)];
                }
            }

            $out[(int) $place] = ['opened' => (int) ($plan['opened'] ?? 0), 'strips' => $strips];
        }

        return $out;
    }

    /**
     * Books the ticked lines of the picking list as one transfer into the order's box (D-1155).
     *
     * @param list<array{thing: int, from: int, qty: float}> $lines
     */
    public function bookPick(int $order, array $lines, string $today): int
    {
        $built = $this->order($order);

        if ($built->box === null) {
            throw ManufacturingError::stockRefused(__('No container is assigned to the order.', 'taxmod-manufacturing'));
        }

        if (! has_filter(self::PICK_FILTER)) {
            throw ManufacturingError::stockRefused(__('The stock does not offer transferring for the pick list yet.', 'taxmod-manufacturing'));
        }

        $answer = apply_filters(self::PICK_FILTER, null, ['reference' => $order, 'place' => $built->box, 'lines' => $lines, 'title' => $built->label, 'date' => $today]);

        if (is_wp_error($answer)) {
            throw ManufacturingError::stockRefused($answer->get_error_message());
        }

        if (! is_int($answer)) {
            throw ManufacturingError::stockRefused(__('The stock did not answer.', 'taxmod-manufacturing'));
        }

        return $answer;
    }

    /**
     * Saves an assembly's counts. The consumption they mean is booked first, at the stock module, so a box that does not
     * hold enough stops the save; then the counts are written.
     *
     * @param array<int, float> $pieces position → fitted parts, as entered
     * @param list<int>       $unused
     * @return 'booked'|'nothing'|'unbooked' unbooked: there was something to book, but the stock module offers no interface yet
     */
    public function updateAssembly(int $order, int $assembly, array $pieces, array $unused, ?int $tested, ?int $done, ?string $note, string $today, ?int $sparte = null, ?float $minutes = null, bool $consumptionCancelled = false): string
    {
        $built = $this->order($order);
        $part  = $built->assembly($assembly) ?? throw ManufacturingError::assemblyNotOfOrder($assembly, $order);
        // Prüftor 02.01.2027: a piece cut from a left-out position's strip takes its own strips (StripCuts::forBuild()).
        $list  = StripCuts::forBuild($this->assignedLists($built, $this->partsLists([$part->revision]))[$part->revision] ?? [], [...$unused, ...$part->variantOut, ...$part->deferred()]);
        $all   = array_column($list, 'id');
        // D-1763: the parts are stored as entered; whole boards only for the check «Fertig ≤ voll bestückt».
        $fitted = Demand::boardsFromPieces($pieces, $list);
        // His word 2026-11-15: any position of the list may be left out, not only an option.
        $changes = $this->orderChanges()->updateAssembly($built, $assembly, $pieces, $unused, $all, $all, $tested, $done, $note, $today, array_map('floatval', array_column($list, 'count', 'id')));
        $made    = $done === null ? 0 : $done - $part->done;
        // D-1598: positions of another variant drop out like a left-out one, but are never stored as «unused».
        // D-1652/D-1653: nor does one fitted later or delivered without.
        $out     = array_values(array_unique([...$unused, ...$part->variantOut, ...$part->deferred()]));
        $boards  = $this->boardsAfter($part, $fitted, $out, $list);

        // D-1304/D-1342 replace D-1177: the test is a report at the board's lot on «Test», so «Fertig» only needs the board fully fitted.
        // D-1428: a kit is packed, not fitted — the box's parts are checked when it is booked.
        if (! $built->kit && ($done ?? $part->done) > $boards) {
            throw ManufacturingError::doneBeyondFitted($done ?? $part->done, $boards);
        }

        $booked  = 'nothing';
        $cost    = null;
        // D-1302: parts are used up when a board is finished, not when it is fitted; a half-fitted board keeps its parts in the box.
        // D-1737: a mixed position takes its own material as far as box and reservations hold it, then its alternatives.
        $mixed   = $made > 0 && array_filter($list, static fn (array $p): bool => ($p['mix'] ?? []) !== []) !== [];
        $use     = Demand::finished($part, $made, $list, $out, $mixed ? Demand::together($this->presentIn($built->box), $this->reservedFor([$built->id], [$built->id => $built->box])[$built->id] ?? []) : null);

        // D-1701: a consumption taken back by Storno ({@see backToBuild()}) is not booked back a second time.
        if ($consumptionCancelled) {
            $use = [];
        }

        if ($use !== [] && has_filter(self::BOOK_FILTER)) {
            if (self::buildPlace($built) === null) {
                throw ManufacturingError::stockRefused(__('No container is assigned to the order.', 'taxmod-manufacturing'));
            }

            // His word 16.11.: the box serves several orders; when the parts are gone, say which, before anything is booked.
            // D-1302: the consumption takes from the box and from the order's own reservations — the stock's plan does both.
            $short = Demand::shortfall($use, Demand::together($this->presentIn($built->box), $this->reservedFor([$built->id], [$built->id => $built->box])[$built->id] ?? []));

            if ($short !== []) {
                $names = $this->labelsOf(array_keys($short));
                $count = static fn (float $n): string => ListPage::number($n, 2);

                throw ManufacturingError::shortAtFinish(implode(', ', array_map(static fn (int $thing, float $n): string => $count($n) . ' × ' . ($names[$thing] ?? '#' . $thing), array_keys($short), $short)));
            }

            // D-1425: the price is read from the very lots the booking below takes, before it takes them.
            $cost   = $made > 0 && $minutes !== null ? $this->costPerBoard($built, $made, $use, $minutes, $today, $built->kit ? 0 : Demand::boardJoints($list, $out)) : null;
            $answer = apply_filters(self::BOOK_FILTER, null, ['reference' => $order, 'place' => self::buildPlace($built), 'lines' => $use, 'title' => $built->label, 'date' => $today]);

            if (is_wp_error($answer)) {
                throw ManufacturingError::stockRefused($answer->get_error_message());
            }

            $booked = 'booked';
        } elseif ($use !== []) {
            $booked = 'unbooked';
        }

        if ($made !== 0 && $this->canReceive()) {
            try {
                $this->bookOutput($built, $part->revision, $made, $today, $sparte, $cost, $part->variant);
            } catch (ManufacturingError $error) {
                if ($booked === 'booked') {
                    // The consumption is already booked; give it back so the box shows what it did before. Review F12: a refused
                    // return is said, not swallowed — the box would show less than it holds.
                    $returned = apply_filters(self::BOOK_FILTER, null, ['reference' => $order, 'place' => self::buildPlace($built), 'lines' => array_map(static fn (float $q): float => -$q, $use), 'title' => $built->label, 'date' => $today]);

                    if (is_wp_error($returned)) {
                        // Pi1541 12.12.: the cause in words, not its bare detail («94581» for a missing Material-Kategorie).
                        throw ManufacturingError::stockRefused((new \TaxmodManufacturing\WordPress\Admin\OrdersPage())->message($error) . ' ' . sprintf(__('The consumption is already booked and could not be booked back (%s); please check the container in the stock or undo the change.', 'taxmod-manufacturing'), $returned->get_error_message()));
                    }
                }

                throw $error;
            }

            $booked = $booked === 'unbooked' ? 'unbooked' : 'booked';
        }

        if ($changes !== []) {
            $this->modelWrite($changes);
        }

        return $booked;
    }

    /**
     * Boards of each assembly that are fully fitted and not yet completed — what «Fertigung abschließen» may take (D-1419).
     *
     * @return array<int, int> assembly → boards
     */
    public function readyToFinish(BuildOrder $order): array
    {
        $lists = $this->assignedLists($order, $this->partsLists(array_map(static fn (Assembly $a): int => $a->revision, $order->assemblies)));
        $out   = [];

        foreach ($order->assemblies as $part) {
            // D-1428: a kit needs no fitting; what the box lacks, the booking names.
            $ready          = $order->kit ? $order->count - $part->done : min($this->boardsAfter($part, [], $part->leftOut(), $lists[$part->revision] ?? []), $order->count) - $part->done;
            $out[$part->id] = max(0, $ready);
        }

        return $out;
    }

    /**
     * D-1419 «Fertigung abschließen»: n more boards of every assembly are completed — their parts used up (D-1302), the boards
     * untested onto «Test» (D-1303), the count «x von N abgeschlossen» raised; once all N are, the order goes to «Test». A
     * partial completion keeps the order, its box and its reservations for the rest (his word 17.11. 16:53). All of it is one
     * act, so one undo takes it back (D-1410).
     *
     * @param array<int, int> $categories assembly → Material-Kategorie, for a revision whose board material does not exist yet
     * @return array{act: ?int, step: string}
     */
    public function finishBuild(int $order, int $boards, string $today, array $categories, ?float $minutes = null): array
    {
        if (! method_exists(\Taxmod\WordPress\ModelDoor::class, 'inAct')) {
            throw ManufacturingError::noActBracket();
        }

        $built = $this->order($order);

        // D-1433: an order whose boards are partly in «Test» still finishes its remaining ones.
        if (! in_array($built->step, ['order_building', 'order_test'], true)) {
            throw ManufacturingError::unknownStatus('finish');
        }

        $ready = $this->readyToFinish($built);

        if ($boards < 1 || $boards > min($ready ?: [0])) {
            throw ManufacturingError::notReadyToFinish($boards, min($ready ?: [0]));
        }

        if ($this->canPrice() && ($minutes === null || $minutes < 0)) {
            throw ManufacturingError::notAnAmount('minutes', (string) $minutes);
        }

        $answer = \Taxmod\WordPress\ModelDoor::inAct(function () use ($built, $boards, $today, $categories, $minutes): string {
            foreach ($built->assemblies as $part) {
                $this->updateAssembly($built->id, $part->id, [], $part->unused, null, $part->done + $boards, null, $today, ($categories[$part->id] ?? 0) ?: null, $minutes);
            }

            // Stefan 30.12.2026 «die Zeiten kann ich bei der Fertigstellung nicht sehen»: the time given in the dialog beyond what
            // was recorded becomes an entry of «Bau», so the block «Zeiten» shows what the price counts.
            if ($minutes !== null) {
                $this->bookGivenTime($built->id, $minutes * $boards, ['build'], 'build');
            }

            // D-1475: the stopwatch's time is booked onto these boards — back to nothing, in this act.
            // D-1629: the entries are marked with this act instead, nothing is set to 0.
            $reset = $this->timeEntries() !== null ? [] : (new Stopwatch($this->structure(), $this->workedIsDuration()))->reset($built);
            foreach (self::BUILD_KINDS as $kind) {
                $this->timeEntries()?->settle($built->id, null, $kind);
            }

            if ($reset !== []) {
                $this->modelWrite($reset);
            }

            $after = $this->order($built->id);

            // D-1433 A: from «In Fertigung» on the step is what the boards say; nothing is written for it.
            return $this->derived([$after])[0]->step;
        });

        return ['act' => $answer['act'], 'step' => $answer['result']];
    }

    /**
     * Stefan 01.12. 06:59 «wenn ich in der Übersicht dann auf in Test gehe … dann würden automatisch alle auf alle bestückt gehen
     * … und da müssten fehlende Daten noch eingegeben werden»: every open board of every assembly fully fitted, then completed
     * ({@see finishBuild()}) — one act, one undo. Refused as a whole when the box cannot give the parts.
     *
     * @param array<int, int> $categories assembly → Material-Kategorie
     * @return array{act: ?int, step: string}
     */
    public function fitAllAndFinish(int $order, int $boards, string $today, array $categories, ?float $minutes = null): array
    {
        if (! method_exists(\Taxmod\WordPress\ModelDoor::class, 'inAct')) {
            throw ManufacturingError::noActBracket();
        }

        $built = $this->order($order);

        if ($built->kit || $built->step !== 'order_building') {
            throw ManufacturingError::unknownStatus('fit_finish');
        }

        // D-1616: what is missing is asked before anything is written.
        if ($this->canPrice() && ($minutes === null || $minutes < 0)) {
            throw ManufacturingError::notAnAmount('minutes', (string) $minutes);
        }

        // E35 (e2e 12.12.): the counts {@see updateAssembly()} turns pieces into boards with — with what is assigned to a position.
        $lists  = $this->assignedLists($built, $this->partsLists(array_map(static fn (Assembly $a): int => $a->revision, $built->assemblies)));
        $answer = \Taxmod\WordPress\ModelDoor::inAct(function () use ($built, $boards, $lists, $today, $categories, $minutes): array {
            foreach ($built->assemblies as $part) {
                $pieces = [];

                foreach (StripCuts::forBuild($lists[$part->revision] ?? [], $part->leftOut()) as $row) {
                    if (! in_array((int) $row['id'], $part->leftOut(), true)) {
                        $pieces[(int) $row['id']] = (float) $row['count'] * $built->count;
                    }
                }

                $this->updateAssembly($built->id, $part->id, $pieces, $part->unused, null, null, null, $today);
            }

            return $this->finishBuild($built->id, $boards, $today, $categories, $minutes);
        });

        return ['act' => $answer['act'], 'step' => $answer['result']['step']];
    }

    /** D-1425: the stock's filters of the price — the consumed lots' prices, and the frozen breakdown at a board's lot. */
    public const PRICES_FILTER = 'taxmod_stock_build_prices';
    public const COST_FILTER   = 'taxmod_stock_cost_breakdown';

    public function canPrice(): bool
    {
        return has_filter(self::PRICES_FILTER) && has_filter(self::BOOK_FILTER) && $this->canReceive();
    }

    /**
     * D-1425: the price of one of `$made` boards completed now. The set-up is spread over every board the order makes —
     * its count times its boards — so that all its completions carry it once.
     *
     * @param array<int, float> $use thing → pieces used up
     * @return array<string, mixed>|null null when the stock does not price yet
     */
    private function costPerBoard(BuildOrder $order, int $made, array $use, float $minutes, string $today, int $joints = 0): ?array
    {
        if (! $this->canPrice()) {
            return null;
        }

        $answer = apply_filters(self::PRICES_FILTER, null, ['reference' => $order->id, 'place' => self::buildPlace($order) ?? $order->box, 'lines' => $use]);

        if (is_wp_error($answer) || ! is_array($answer)) {
            throw ManufacturingError::stockRefused(is_wp_error($answer) ? $answer->get_error_message() : __('The stock does not know the parts\' prices.', 'taxmod-manufacturing'));
        }

        $settings = \TaxmodManufacturing\WordPress\Admin\SettingsTab::settings();

        return Costing::perBoard($order->id, $today, $made, $use, (array) ($answer['parts'] ?? []), $minutes, $settings->wage, $this->stagingHours($order->id),
            max(1, $order->count * count($order->assemblies)), array_map('floatval', (array) ($answer['scrap'] ?? [])), $settings->consumablesFor($joints));
    }

    /**
     * D-1425: the minutes per board of the revision's last completion, to preset the dialog; null when there is none.
     */
    public function lastMinutes(int $revision, bool $kit = false): ?float
    {
        $material = has_filter(self::COST_FILTER) ? $this->existingMaterial($revision, $kit) : null;

        if ($material === null) {
            return null;
        }

        $answer = apply_filters(self::COST_FILTER, null, ['thing' => $material]);

        return is_array($answer) && is_numeric($answer['work']['minutes'] ?? null) ? (float) $answer['work']['minutes'] : null;
    }

    /**
     * The «Fazit» of a board (module «Entwicklung»): the price per board and its working minutes of the revision's last completion,
     * as the stock froze them (D-1425). One read of the board's material; null when nothing was completed yet.
     *
     * @return array{price: ?float, minutes: ?float}|null
     */
    public function revisionFacts(int $revision): ?array
    {
        $material = $revision > 0 && has_filter(self::COST_FILTER) ? $this->existingMaterial($revision) : null;
        $answer   = $material === null ? null : apply_filters(self::COST_FILTER, null, ['thing' => $material]);

        if (! is_array($answer)) {
            return null;
        }

        return [
            'price'   => is_numeric($answer['total'] ?? null) ? (float) $answer['total'] : null,
            'minutes' => is_numeric($answer['work']['minutes'] ?? null) ? (float) $answer['work']['minutes'] : null,
        ];
    }

    /**
     * D-1425: the frozen breakdowns of lots, as the stock keeps them.
     *
     * @param list<int> $lots
     * @return array<int, array<string, mixed>> lot → breakdown; lots without one are left out
     */
    public function costOf(array $lots): array
    {
        if ($lots === [] || ! has_filter(self::COST_FILTER)) {
            return [];
        }

        $answer = apply_filters(self::COST_FILTER, null, ['lots' => $lots]);

        return is_array($answer) ? array_filter($answer, 'is_array') : [];
    }

    /** D-1609, Stefan 01.12. «Preis neu berechnen»: the stock prices a completion again (D-1425). */
    public const RECALCULATE_FILTER = 'taxmod_stock_recalculate_cost';

    public function canRecalculate(): bool
    {
        return has_filter(self::RECALCULATE_FILTER) && has_filter(self::COST_FILTER);
    }

    /**
     * D-1609, Stefan 01.12. «Preis neu berechnen»: the frozen price of these boards of `$order`, priced again by the stock with today's
     * value of the lots the build took — time, wage and set-up as frozen, nothing booked. Boards of one completion share
     * one calculation, so each completion is priced once.
     *
     * @param list<int> $lots
     * @return array{act: int, complete: bool}
     */
    public function recalculateCost(int $order, array $lots): array
    {
        if (! $this->canRecalculate()) {
            throw ManufacturingError::stockRefused(__('The stock does not offer recalculation yet.', 'taxmod-manufacturing'));
        }

        $costs = $this->costOf($lots);
        $act   = 0;
        $done  = [];
        $whole = true;

        foreach ($lots as $lot) {
            $cost = $costs[$lot] ?? null;

            if ($cost === null || (int) ($cost['order'] ?? 0) !== $order) {
                /* translators: %d: lot */
                throw ManufacturingError::stockRefused(sprintf(__('Lot #%d has no calculation from this order.', 'taxmod-manufacturing'), $lot));
            }

            if (isset($done[(int) ($cost['deal'] ?? 0)])) {
                continue;
            }

            $answer = apply_filters(self::RECALCULATE_FILTER, null, ['lot' => $lot]);

            if (is_wp_error($answer) || ! is_array($answer)) {
                throw ManufacturingError::stockRefused(is_wp_error($answer) ? $answer->get_error_message() : __('The stock did not recalculate the price.', 'taxmod-manufacturing'));
            }

            $done[(int) ($cost['deal'] ?? 0)] = true;
            $act                              = (int) ($answer['act'] ?? 0) ?: $act;
            $whole                            = $whole && ($answer['complete'] ?? false) === true;
        }

        return ['act' => $act, 'complete' => $whole];
    }

    /** D-1419, D-1420: the stock's filters of the step «Test» — read the order's boards, record a result, scrap whole lots. */
    public const TEST_LOTS_FILTER   = 'taxmod_stock_test_lots';
    public const TEST_RESULT_FILTER = 'taxmod_stock_test_result';
    /** B25/N6 (stock 2.0): test plan, protocols, first article and serial numbers of lots. */
    public const TEST_PROTOCOLS_FILTER = 'taxmod_stock_test_protocols';
    public const SCRAP_LOTS_FILTER  = 'taxmod_stock_scrap_lots';

    public function canTest(): bool
    {
        return has_filter(self::TEST_LOTS_FILTER) && has_filter(self::TEST_RESULT_FILTER) && has_filter(self::SCRAP_LOTS_FILTER);
    }

    /**
     * The completed boards of an order as the stock holds them (D-1419): the lots booked in with the order as Bezug.
     *
     * @return array<int, array{thing: int, place: int, quantity: float, state: string, tested_on: string, note: string}> lot → its state
     */
    public function testLots(int $order): array
    {
        if (! has_filter(self::TEST_LOTS_FILTER)) {
            return [];
        }

        $answer = apply_filters(self::TEST_LOTS_FILTER, null, ['reference' => $order]);

        if (is_wp_error($answer)) {
            throw ManufacturingError::stockRefused($answer->get_error_message());
        }

        $out = [];

        foreach (is_array($answer) ? $answer : [] as $lot => $row) {
            $row = is_array($row) ? $row : [];
            $out[(int) $lot] = [
                'thing'     => (int) ($row['thing'] ?? 0),
                'place'     => (int) ($row['place'] ?? 0),
                'quantity'  => (float) ($row['quantity'] ?? 0),
                'state'     => (string) ($row['state'] ?? 'untested'),
                'tested_on' => (string) ($row['tested_on'] ?? ''),
                'note'      => (string) ($row['note'] ?? ''),
            ];
        }

        return $out;
    }

    /**
     * The completed boards of many orders in one read of the stock (CD-7) — order → lot → its row. Empty for a stock that
     * cannot answer for several orders at once; the orders then keep their stored step.
     *
     * @param list<int> $orders
     * @return array<int, array<int, array{state: string, tested_on: string}>>
     */
    public function testLotsOf(array $orders): array
    {
        $orders = array_values(array_unique(array_filter($orders)));

        if ($orders === [] || ! has_filter(self::TEST_LOTS_FILTER)) {
            return [];
        }

        $answer = apply_filters(self::TEST_LOTS_FILTER, null, ['references' => $orders]);

        if (is_wp_error($answer) || ! is_array($answer)) {
            return [];
        }

        $out = [];

        foreach ($orders as $order) {
            foreach (is_array($answer[$order] ?? null) ? $answer[$order] : [] as $lot => $row) {
                $row                     = is_array($row) ? $row : [];
                $out[$order][(int) $lot] = ['state' => (string) ($row['state'] ?? 'untested'), 'tested_on' => (string) ($row['tested_on'] ?? '')];
            }
        }

        return $out;
    }

    /** @var array<int, bool> order → a board of it is in «Nacharbeit», as the last {@see derived()} read it */
    private array $rework = [];

    /** @var array<int, list<string>> order → the state of each completed board, as the last {@see derived()} read it */
    private array $states = [];

    /**
     * D-1419: whether «Abschließen» can go through now — every board passed or scrapped — from the read {@see derived()} made;
     * null when it made none for the order.
     */
    public function testsSettledFor(BuildOrder $order): ?bool
    {
        return isset($this->states[$order->id]) ? $order->testsSettled($this->states[$order->id]) : null;
    }

    /** How many boards still keep the order in «Test», from the same read (0 when none was made). */
    public function openTestsOf(BuildOrder $order): int
    {
        return $order->openTests($this->states[$order->id] ?? []);
    }

    /** Prüftor 20.11. (3b): a board of the order is in «Nacharbeit»; known for the orders the last {@see derived()} read. */
    public function inRework(int $order): bool
    {
        return $this->rework[$order] ?? false;
    }

    /**
     * Stefan 20.11. 19:02 «nicht immer eintippen … die letzten 3 oder so»: the latest findings of the boards of every order,
     * each once, newest first — read from the stock's test lots when the page is drawn, kept nowhere else.
     *
     * @return list<string>
     */
    public function recentFindings(int $count = 5): array
    {
        if (! has_filter(self::TEST_LOTS_FILTER)) {
            return [];
        }

        $ids    = array_map(static fn (BuildOrder $o): int => $o->id, $this->orders());
        $answer = $ids === [] ? [] : apply_filters(self::TEST_LOTS_FILTER, null, ['references' => $ids]);
        $rows   = [];

        foreach (is_array($answer) ? $answer : [] as $lots) {
            foreach (is_array($lots) ? $lots : [] as $row) {
                $rows[] = ['note' => (string) (((array) $row)['note'] ?? ''), 'tested_on' => (string) (((array) $row)['tested_on'] ?? '')];
            }
        }

        return Findings::recent($rows, $count);
    }

    /**
     * D-1433 A: the orders with the step their boards give them, from «In Fertigung» on; the stored step is not rewritten.
     *
     * @param list<BuildOrder> $orders
     * @return list<BuildOrder>
     */
    public function derived(array $orders): array
    {
        $started = array_values(array_filter($orders, static fn (BuildOrder $o): bool => in_array($o->step, ['order_building', 'order_test', 'order_done'], true)));

        if ($started === []) {
            return $orders;
        }

        $lots = count($started) === 1 ? [$started[0]->id => $this->testLots($started[0]->id)] : $this->testLotsOf(array_map(static fn (BuildOrder $o): int => $o->id, $started));

        // Prüftor 20.11. (3b): which orders have a board in «Nacharbeit», from the same read — a view, not a status.
        foreach ($lots as $order => $rows) {
            $this->rework[(int) $order] = array_filter($rows, static fn (array $row): bool => Positions::ofLot($row['state']) === Positions::REWORK) !== [];
            $this->states[(int) $order] = array_values(array_column($rows, 'state'));
        }

        return array_map(static fn (BuildOrder $o): BuildOrder => Positions::derive($o, $lots[$o->id] ?? []), $orders);
    }

    /**
     * D-1612: «Erfasste Zeit» as a duration field of the head, with the stopwatch the modeller draws and counts — null while the
     * modeller has none, the field is no duration or no «läuft seit» is set at it; then the toolbar's stopwatch (D-1475) stays.
     *
     * @return array{field: int, units: array<string, float>}|null
     */
    public function headStopwatch(): ?array
    {
        if ($this->headStopwatch !== false) {
            return $this->headStopwatch;
        }

        if (! $this->workedIsDuration()) {
            return $this->headStopwatch = null;
        }

        $field = $this->structure()->field('order_worked');

        return $this->headStopwatch = $this->modelStopwatchPartner($field) === null ? null : ['field' => $field, 'units' => $this->modelDurationUnits($field)];
    }

    /**
     * D-1625, Stefan 01.12. 12:47 «ein weiteres Feld und das ist dann offen bei Test»: «Testzeit» in the head with its
     * stopwatch, in the step «Test» only — null while the model has no such field or no «läuft seit» set at it.
     *
     * @return array{field: int, units: array<string, float>}|null
     */
    public function testStopwatch(): ?array
    {
        if ($this->testStopwatch !== false) {
            return $this->testStopwatch;
        }

        if (! $this->structure()->hasField('order_test_worked')) {
            return $this->testStopwatch = null;
        }

        $field = $this->structure()->field('order_test_worked');

        return $this->testStopwatch = $this->modelStopwatchPartner($field) === null ? null : ['field' => $field, 'units' => $this->modelDurationUnits($field)];
    }

    /** @return array{seconds: float, since: ?string} D-1625: the test time recorded and since when it runs */
    public function testStopwatchOf(int $order): array
    {
        $watch = $this->testStopwatch();

        return $watch === null ? ['seconds' => 0.0, 'since' => null] : ($this->modelStopwatchesOf([$order], $watch['field'])[$order] ?? ['seconds' => 0.0, 'since' => null]);
    }

    /** D-1625: the test time recorded so far in minutes, a running stretch included; null when none. */
    public function recordedTestMinutes(int $order): ?float
    {
        if ($this->timeEntries() !== null) {
            $minutes = $this->openMinutes($order, 'test');

            return $minutes > 0 ? $minutes : null;
        }

        if ($this->testStopwatch() === null) {
            return null;
        }

        $state   = $this->testStopwatchOf($order);
        $running = $state['since'] === null ? 0 : max(0, (int) strtotime(self::now() . ' UTC') - (int) strtotime($state['since'] . ' UTC'));
        $seconds = $state['seconds'] + $running;

        return $seconds > 0 ? $seconds / 60 : null;
    }

    /** D-1625: the test time typed into the head, saved with its 💾 — in the act the head opens. */
    public function putTestWorked(int $order, string $typed): void
    {
        $watch = $this->testStopwatch();

        if ($watch !== null) {
            $this->modelPutDuration($order, $watch['field'], $typed);
        }
    }

    /** D-1625: the test clock back to nothing, stopped — its time went onto the boards that passed. */
    private function resetTestClock(int $order): void
    {
        // D-1629: the test entries are marked with the pass's act; nothing is set to 0.
        if ($this->timeEntries() !== null) {
            $this->timeEntries()->settle($order, null, 'test');

            return;
        }

        if ($this->testStopwatch() === null || ! $this->structure()->hasField('order_test_running')) {
            return;
        }

        $state = $this->testStopwatchOf($order);

        if ($state['seconds'] <= 0.0 && $state['since'] === null) {
            return;
        }

        $this->modelWrite([['op' => 'set_values', 'record' => (string) $order, 'values' => [
            (string) $this->structure()->field('order_test_worked')  => '',
            (string) $this->structure()->field('order_test_running') => '',
        ]]]);
    }

    /** @return array{seconds: float, since: ?string} D-1612: the recorded time and since when it runs */
    public function stopwatchOf(int $order): array
    {
        $watch = $this->headStopwatch();

        return $watch === null ? ['seconds' => 0.0, 'since' => null] : ($this->modelStopwatchesOf([$order], $watch['field'])[$order] ?? ['seconds' => 0.0, 'since' => null]);
    }

    /** D-1612: the time typed into the head, saved with its 💾 — in the act the head opens. */
    public function putWorked(int $order, string $typed): void
    {
        $watch = $this->headStopwatch();

        if ($watch !== null) {
            $this->modelPutDuration($order, $watch['field'], $typed);
        }
    }

    /** D-1475: the order's stopwatch exists once the model has its two fields; D-1629: or the modeller has time entries. */
    public function canTime(): bool
    {
        return $this->timeEntries() !== null || (new Stopwatch($this->structure(), $this->workedIsDuration()))->exists();
    }

    /**
     * D-1629 (Stefan 01.12. 15:30 «ok» to «Zeit am Objekt, Art = Schritt»): the modeller's time entries at the order, once it has
     * them; null before, and then the order's own fields stay (D-1612, D-1625).
     */
    public function timeEntries(): ?\Taxmod\WordPress\TimeEntries
    {
        if (! class_exists(\Taxmod\WordPress\TimeEntries::class) || ! \Taxmod\WordPress\TimeEntries::exists()) {
            return null;
        }

        return $this->timeEntries ??= new \Taxmod\WordPress\TimeEntries();
    }

    /**
     * D-1629: which time a step of an order takes. Stefan 2026-12-18 «mit Schritt meinte ich die Prozessschritte … Planung,
     * Bereitstellung, Bau, Test»: each process step its own kind; «build» and «test» keep their keys, so the entries before stay
     * where they were.
     */
    public const TIME_KINDS = ['order_planned' => 'planning', 'order_staging' => 'staging', 'order_building' => 'build', 'order_test' => 'test'];

    /** The kinds whose time a completion books onto its boards (D-1475): the staging and the build, as before the steps were split. */
    public const BUILD_KINDS = ['staging', 'build'];

    public static function timeKindOf(string $step): string
    {
        return self::TIME_KINDS[$step] ?? '';
    }

    /** D-1629, filter `taxmod_record_status`: the kind of time a build order takes now; any other record keeps what was given. */
    public function recordStatus(mixed $given, int $record): mixed
    {
        $order = $this->buildOrderOrNull($record);

        return $order === null ? $given : self::timeKindOf($order->step);
    }

    /** D-1629, filter `taxmod_time_kinds`: the rows of the block «Zeiten» of a build order — its process steps in their order. */
    public function timeKinds(mixed $given, int $record): mixed
    {
        if ($this->buildOrderOrNull($record) === null) {
            return $given;
        }

        $words = ['planning' => __('Planning', 'taxmod-manufacturing'), 'staging' => __('Staging', 'taxmod-manufacturing'), 'build' => __('Build', 'taxmod-manufacturing'), 'test' => __('Test', 'taxmod-manufacturing')];
        $out   = [];

        foreach (self::TIME_KINDS as $step => $kind) {
            if ($this->structure()->hasValue($step)) {
                $out[$kind] = $words[$kind];
            }
        }

        return $out;
    }

    /**
     * Stefan 2026-12-18 «Schrittwechsel nimmt die laufende Uhr mit»: after an act that may have moved these orders into another step
     * (a step set, a board built or tested), each running clock goes on in the step the order stands in now.
     *
     * @param list<int> $orders
     */
    public function followTimes(array $orders): void
    {
        $times = $this->timeEntries();

        if ($times === null) {
            return;
        }

        $now = self::now();

        foreach (array_unique(array_filter($orders, static fn (int $id): bool => $id > 0)) as $order) {
            if ($this->buildOrderOrNull($order) !== null) {
                $times->follow($order, $now);
            }
        }
    }

    /** D-1629: the minutes of these kinds not yet settled, a running entry up to now. @param string|list<string> $kinds */
    public function openMinutes(int $order, string|array $kinds): float
    {
        $times = $this->timeEntries();

        if ($times === null) {
            return 0.0;
        }

        $open = $times->logsOf([$order])[$order]->totals(self::now(), true);

        return array_sum(array_map(static fn (string $kind): float => $open[$kind] ?? 0.0, (array) $kinds)) / 60;
    }

    /**
     * Stefan 30.12.2026 «nee kein standard»: the staging of the price is the time recorded in «Bereitstellung» — all of it, settled
     * or not, so every completion of the order carries its share; none recorded is 0. Without time entries the setting as before.
     */
    public function stagingHours(int $order): float
    {
        $times = $this->timeEntries();

        if ($times === null) {
            return \TaxmodManufacturing\WordPress\Admin\SettingsTab::settings()->setupHours;
        }

        return ($times->logsOf([$order])[$order]->totals(self::now())['staging'] ?? 0.0) / 3600;
    }

    /** D-1422: the stock that takes `setup_hours`/`work_minutes` at «Preis neu berechnen» (stock #907); before it a settled time stays locked. */
    public const RETIME_STOCK = '1.9.24';

    public static function canRetime(): bool
    {
        return defined('TAXMOD_STOCK_VERSION') && version_compare((string) TAXMOD_STOCK_VERSION, self::RETIME_STOCK, '>=');
    }

    /** The minutes of one kind of all entries of an order, settled or not. */
    private function allMinutes(int $order, string $kind): float
    {
        $times = $this->timeEntries();

        return $times === null ? 0.0 : ($times->logsOf([$order])[$order]->totals(self::now())[$kind] ?? 0.0) / 60;
    }

    /**
     * Stefan 30.12.2026 «löschen oder reduzieren wenn der preis zu hoch ist», filter `taxmod_time_entry_editable`: a settled time of a
     * build order may still be removed or changed while none of its pieces has left the stock (a non-scrapped lot at 0: sold or handed on).
     */
    public function timeEntryEditable(mixed $given, int $record): mixed
    {
        if (! self::canRetime() || $this->buildOrderOrNull($record) === null) {
            return $given;
        }

        foreach ($this->testLots($record) as $lot) {
            if ($lot['quantity'] <= 0.0 && Positions::ofLot($lot['state']) !== Positions::SCRAPPED) {
                return false;
            }
        }

        return true;
    }

    /**
     * Action `taxmod_time_entry_changed`: a settled time of the order was removed or changed — every completion of it priced again
     * from the entries, in the act of the change: staging = all «Bereitstellung», work and test per board = all «Bau» / «Test» over
     * the completed boards.
     */
    public function repriceFromTimes(int $record): void
    {
        $order = $this->buildOrderOrNull($record);

        if ($order === null || ! self::canRetime() || ! $this->canRecalculate()) {
            return;
        }

        $lots  = array_keys(array_filter($this->testLots($order->id), static fn (array $lot): bool => $lot['quantity'] > 0.0));
        $done  = max(1, min(array_map(static fn (Assembly $a): int => $a->done, $order->assemblies) ?: [1]));
        $deals  = [];
        $tested = $this->allMinutes($order->id, 'test');
        $staged = $this->stagingHours($order->id);

        foreach ($this->costOf($lots) as $lot => $cost) {
            $deal = (int) ($cost['deal'] ?? 0);

            if ((int) ($cost['order'] ?? 0) !== $order->id || isset($deals[$deal])) {
                continue;
            }

            $deals[$deal] = true;
            // Earth r92: an order completed before the entries (the setting's staging frozen, no «Bereitstellung» recorded) keeps its staging.
            $args         = ['lot' => (int) $lot, 'work_minutes' => $this->allMinutes($order->id, 'build') / $done] + ($staged > 0.0 ? ['setup_hours' => $staged] : [])
                // Earth r91: a completion without test entries (before they were booked) keeps its test time.
                + (($cost['test']['minutes'] ?? null) === null || $tested <= 0.0 ? [] : ['test_minutes' => $tested / $done]);
            $answer       = apply_filters(self::RECALCULATE_FILTER, null, $args);

            if (is_wp_error($answer) || ! is_array($answer)) {
                throw ManufacturingError::stockRefused(is_wp_error($answer) ? $answer->get_error_message() : __('The stock did not recalculate the price.', 'taxmod-manufacturing'));
            }
        }
    }

    /**
     * A time given by hand at a completion (minutes of all its boards) that is more than the open entries of these kinds: the
     * difference as one entry of `$kind`, so the block «Zeiten» and the price name the same time. Less than recorded writes nothing.
     *
     * @param list<string> $kinds
     */
    private function bookGivenTime(int $order, float $minutes, array $kinds, string $kind): void
    {
        $times   = $this->timeEntries();
        $seconds = $times === null ? 0.0 : round(($minutes - $this->openMinutes($order, $kinds)) * 60);

        if ($seconds >= 1.0) {
            $times->add($order, get_current_user_id(), $seconds, $kind, __('Given at the completion', 'taxmod-manufacturing'));
        }
    }

    /**
     * D-1475/D-1629: the recorded build time for the completion dialog — from the entries once there, else the order's stopwatch.
     * Stefan 30.12.2026: only «Bau»; the staging time is the price's «Bereitstellung» ({@see stagingHours()}).
     */
    public function recordedMinutes(BuildOrder $order): float
    {
        return $this->timeEntries() !== null ? $this->openMinutes($order->id, 'build') : Stopwatch::minutes($order, self::now());
    }

    /** D-1629: set once the times of the order fields stand as entries (the migration below). */
    public const TIMES_MOVED_OPTION = 'taxmod_mf_times_moved';

    /**
     * D-1629, the gate 01.12. «Übernahme … Pflicht»: «Erfasste Zeit» and «Testzeit» of every order become one entry each, a running
     * clock counted up to now — per order one act. The order fields stay as they are until the migration check is green; taking
     * them away is a step of its own. Runs once; a second run writes nothing.
     *
     * @return array<int, array{build: float, test: float}> order → the seconds moved per kind
     */
    public function moveTimesToEntries(): array
    {
        $times = $this->timeEntries();

        if ($times === null || get_option(self::TIMES_MOVED_OPTION, '') !== '') {
            return [];
        }

        $moved  = [];
        $now    = self::now();
        $orders = $this->orders();
        // Read as the field stands, with or without its stopwatch: the moment beside it only where the model has one (CD-7).
        $test   = $this->structure()->hasField('order_test_worked') ? $this->modelStopwatchesOf(array_map(static fn (BuildOrder $o): int => $o->id, $orders), $this->structure()->field('order_test_worked')) : [];

        foreach ($orders as $order) {
            $build  = $order->worked * 60 + ($order->runningSince === null ? 0.0 : Stopwatch::between($order->runningSince, $now) * 60);
            $state  = $test[$order->id] ?? ['seconds' => 0.0, 'since' => null];
            $tested = $state['seconds'] + ($state['since'] === null ? 0.0 : Stopwatch::between($state['since'], $now) * 60);

            if ($build <= 0.0 && $tested <= 0.0) {
                continue;
            }

            \Taxmod\WordPress\ModelDoor::inAct(static function () use ($times, $order, $build, $tested): void {
                $times->add($order->id, 0, $build, 'build');
                $times->add($order->id, 0, $tested, 'test');
            });
            $moved[$order->id] = ['build' => $build, 'test' => $tested];
        }

        update_option(self::TIMES_MOVED_OPTION, $now, false);

        return $moved;
    }

    /** D-1763: set once the stored boards stand as parts (the migration below): the act's number, or the time where nothing moved. */
    public const PIECES_OPTION = 'taxmod_mf_fitted_as_pieces';

    /**
     * D-1763 (Stefan 13.12. «Einzelschritt»): every fitted count, stored as whole boards up to 0.0.226 (D-1146), becomes the parts it
     * stands for — boards × parts per board, as the page takes them. One act for all orders, so one undo takes it back; runs once,
     * a second run writes nothing. Read once (CD-7): the orders, their lists and assignments.
     *
     * @return array{act: int, records: int}
     */
    public function migrateFittedToPieces(): array
    {
        if (get_option(self::PIECES_OPTION, '') !== '') {
            return ['act' => 0, 'records' => 0];
        }

        $orders  = array_values(array_filter($this->orders(), static fn (BuildOrder $o): bool => array_filter($o->assemblies, static fn (Assembly $a): bool => array_filter(array_column($a->fitted, 'pieces')) !== []) !== []));
        $changes = [];

        if ($orders !== []) {
            $plain    = $this->partsLists(array_values(array_unique(array_merge([], ...array_map(static fn (BuildOrder $o): array => array_map(static fn (Assembly $a): int => $a->revision, $o->assemblies), $orders)))));
            $assigned = $this->assignments(array_map(static fn (BuildOrder $o): int => $o->id, $orders));
            $writer   = $this->orderChanges();

            foreach ($orders as $order) {
                array_push($changes, ...$writer->piecesFromBoards($order, $this->assignedLists($order, $plain, $assigned[$order->id] ?? [])));
            }
        }

        $act = $changes === [] ? 0 : $this->inOneAct(function () use ($changes): int {
            $this->modelWrite($changes);

            return 0;
        });
        update_option(self::PIECES_OPTION, $act > 0 ? (string) $act : self::now(), false);

        return ['act' => $act, 'records' => count($changes)];
    }

    private function buildOrderOrNull(int $record): ?BuildOrder
    {
        if ($record <= 0) {
            return null;
        }

        try {
            return $this->derived([$this->order($record)])[0];
        } catch (\Throwable) {
            return null;
        }
    }

    /** D-1475: «Y-m-d H:i:s» in UTC — the stopwatch counts on the server, never in the browser. */
    public static function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /**
     * D-1612, Stefan 01.12. 14:54 «sollte das nicht einfach ein event sein»: ▶/⏸ reach the modeller without this module's page, so the
     * module still says when its clocks may run — «Erfasste Zeit» in staging and building, «Testzeit» in «Test».
     * `mixed`: a filter passes on whatever the hook got before.
     */
    public function stopwatchAllowed(mixed $given, int $record, int $field): mixed
    {
        $head = $this->headStopwatch();
        $test = $this->testStopwatch();
        $step = match ($field) {
            $head['field'] ?? -1 => Stopwatch::STEPS,
            $test['field'] ?? -1 => ['order_test'],
            default              => null,
        };

        if ($step === null || $given !== true) {
            return $given;
        }

        return in_array($this->derived([$this->order($record)])[0]->step, $step, true) ? true : __('The clock only runs in the matching step of the order; please reload the page.', 'taxmod-manufacturing');
    }

    /**
     * D-1475: start or stop the stopwatch of an order; each is one change, taken back by its number.
     *
     * @return ?int the change number
     */
    public function timer(int $order, bool $start, bool $test = false): ?int
    {
        $built = $this->derived([$this->order($order)])[0];

        // D-1625: the test clock runs in «Test» only; «Erfasste Zeit» stays out of it (architecture 19.11.).
        if ($test) {
            $watch = $this->testStopwatch();

            if ($watch === null || $built->step !== 'order_test') {
                throw ManufacturingError::unknownStatus($start ? 'test_timer_start' : 'test_timer_stop');
            }

            return $this->modelStopwatch($built->id, $watch['field'], $start, self::now());
        }

        $watch = new Stopwatch($this->structure(), $this->workedIsDuration());
        $now   = self::now();

        // D-1612: the modeller's stopwatch at «Erfasste Zeit» counts and writes; the module only says when it may run.
        if ($this->headStopwatch() !== null) {
            if (! in_array($built->step, Stopwatch::STEPS, true)) {
                throw ManufacturingError::unknownStatus($start ? 'timer_start' : 'timer_stop');
            }

            return $this->modelStopwatch($built->id, $this->structure()->field('order_worked'), $start, $now);
        }

        $changes = $start ? $watch->start($built, $now) : $watch->stop($built, $now);

        // D-1612 (3): already running, or already stopped — nothing to write, no change number.
        if ($changes === []) {
            return null;
        }

        if ($start || ! $this->workedIsDuration()) {
            $done = $this->modelWrite($changes);

            return isset($done['act']) ? (int) $done['act'] : null;
        }

        // Feldkatalog 21.11.: the duration in seconds through the modeller, in one act with the stop, so one undo takes both back.
        $act = \Taxmod\WordPress\ModelDoor::inAct(function () use ($changes, $built, $now): void {
            $this->modelWrite($changes);
            $this->modelPutAmount($built->id, $this->structure()->field('order_worked'), Stopwatch::minutes($built, $now) * 60);
        })['act'] ?? null;

        return $act === null ? null : (int) $act;
    }

    /** D-1464: the plan does not work — the «Fertig» order becomes «Fehlgeschlagen», with the finding. */
    public function markFailed(int $order, string $finding): void
    {
        $this->modelWrite($this->orderChanges()->markFailed($this->derived([$this->order($order)])[0], $finding));
    }

    /**
     * D-1463: the status of each revision, derived from all orders as their boards say — read when asked, never kept.
     *
     * @param list<int> $revisions
     * @return array<int, array{status: string, label: string}>
     */
    public function revisionStatuses(array $revisions): array
    {
        if ($revisions === []) {
            return [];
        }

        $words = [RevisionStatus::NEW => __('New', 'taxmod-manufacturing'), RevisionStatus::CONFIRMED => __('Confirmed', 'taxmod-manufacturing'), RevisionStatus::REJECTED => __('Not confirmed', 'taxmod-manufacturing')]
            + \TaxmodManufacturing\WordPress\Admin\OrdersPage::viewLabels();

        return array_map(static fn (string $status): array => ['status' => $status, 'label' => (string) ($words[$status] ?? $status)], RevisionStatus::ofEach($revisions, $this->derived($this->orders())));
    }

    /** @return array<int, list<int>> D-1460: the materials this request made, with the systems taken over */
    public function madeMaterials(): array
    {
        return $this->made;
    }

    /** D-1460: the plan's «Systeme» and the hardware's are both in the model. */
    public function canCopySystems(): bool
    {
        $s = $this->structure();

        return $s->hasField('board_systems') && $s->hasField('hardware_systems') && $s->hasNode('systems');
    }

    /** @return array<int, string> D-1460: the systems to choose from at any depth (XT, AT under PC), value id → name */
    public function systemChoices(): array
    {
        if (! $this->canCopySystems()) {
            return [];
        }

        $root = $this->structure()->node('systems');

        return array_map(static fn (array $row): string => $row['name'], array_filter($this->modelTree($root), static fn (array $row, int $id): bool => $id !== $root && ! $row['hidden'], ARRAY_FILTER_USE_BOTH));
    }

    /**
     * D-1460: what the plan of this revision names as its systems — the proposal of the first completion, never assumed.
     *
     * @return list<int>
     */
    public function planSystems(int $revision): array
    {
        if (! $this->canCopySystems()) {
            return [];
        }

        $board = $this->boardsOfRevisions([$revision])[$revision] ?? 0;

        return $board === 0 ? [] : Systems::kept(array_map('intval', $this->modelRecords([$board])->all($board, $this->structure()->field('board_systems'))), $this->systemChoices());
    }

    /** D-1464: «Fehlgeschlagen» is in the model (Teil 1b); before it the action is not offered. */
    public function canFail(): bool
    {
        return $this->structure()->hasValue('order_failed');
    }

    public const MOVE_LOTS_FILTER = 'taxmod_stock_move_lots';
    public const LOT_LABEL_FILTER = 'taxmod_stock_lot_label_button';

    /**
     * D-1433 C/D: boards passed — «Fertiggestellt» — and moved from «Test» to «Wareneingang Produktion», one act.
     *
     * @param list<int> $lots
     * @param array<string, string> $later D-1653: "assembly:position" → 'refill' | 'omit' for each position still «später»
     */
    public function passBoards(int $order, array $lots, string $today, ?float $testMinutes = null, array $later = [], array $steps = []): int
    {
        $inbound = has_filter('taxmod_stock_production_inbound') ? (int) apply_filters('taxmod_stock_production_inbound', null) : 0;

        if ($inbound <= 0) {
            throw ManufacturingError::noProductionInbound();
        }

        $own = $this->ownLots($order, $lots);

        // D-1624: the price becomes final when the boards pass — the test time joins it, the parts at today's values — in
        // the same act as the move, so one undo takes both back.
        return $this->inOneAct(function () use ($order, $own, $inbound, $today, $testMinutes, $later, $steps): int {
            // D-1653: an open «später» is answered first — refilled or not supplied — in the same act.
            $this->settleLater($order, $later, $today);
            // Earth r91 (30.12.): the test time given in the dialog beyond what was recorded becomes an entry of «Test», as the build's does.
            if ($testMinutes !== null) {
                $this->bookGivenTime($order, $testMinutes * count($own), ['test'], 'test');
            }
            // E13b: boards of the same completion passed before keep the test time they share — read before the move.
            $kept = array_values(array_diff(array_keys(array_filter($this->testLots($order), static fn (array $lot): bool => Positions::ofLot($lot['state']) === Positions::DONE && $lot['quantity'] > 0.0)), $own));
            $act  = $this->moveLots($order, $own, $inbound, 'passed', '', $today, $steps);
            // D-1625 (Stefan 12:47 «wenn das in Retest geht oder nochmal bearbeitet wird»): «Fertig» always prices again.
            $this->priceTest($order, $own, $testMinutes, false, $kept);

            // D-1625 (INFERRED): the test clock is booked onto the boards once the last open one has passed.
            if ($this->unfinishedLots($order) === []) {
                $this->resetTestClock($order);
            }

            return $act;
        });
    }

    /**
     * D-1624: the test time per board at the completions of these boards, or cleared again (null, D-1611: back in test the
     * price is the one before the test); each completion priced once. Boards without a calculation are left as they are.
     *
     * E13b (e2e): the test time belongs to the completion, which all its boards share — so it is set or cleared only while
     * none of them stays passed; a board of the same completion in `$kept` keeps it, and its price does not change.
     *
     * @param list<int> $lots
     * @param list<int> $kept passed boards that stay passed
     */
    private function priceTest(int $order, array $lots, ?float $minutes, bool $clear = false, array $kept = []): void
    {
        if (! $this->canRecalculate()) {
            return;
        }

        $done   = [];
        $shared = [];

        foreach ($kept === [] ? [] : $this->costOf($kept) as $cost) {
            $shared[(int) ($cost['deal'] ?? 0)] = true;
        }

        foreach ($this->costOf($lots) as $lot => $cost) {
            $deal = (int) ($cost['deal'] ?? 0);

            if ((int) ($cost['order'] ?? 0) !== $order || isset($done[$deal]) || ($clear && (($cost['test']['minutes'] ?? null) === null || isset($shared[$deal])))) {
                continue;
            }

            // Without a time given the frozen test time stays (the key left out); cleared, it leaves (null). E13b: a completion
            // another passed board shares is priced again with its own test time.
            $answer = apply_filters(self::RECALCULATE_FILTER, null, ($clear || $minutes !== null) && ! isset($shared[$deal]) ? ['lot' => $lot, 'test_minutes' => $clear ? null : $minutes] : ['lot' => $lot]);

            if (is_wp_error($answer) || ! is_array($answer)) {
                throw ManufacturingError::stockRefused(is_wp_error($answer) ? $answer->get_error_message() : __('The stock did not recalculate the price.', 'taxmod-manufacturing'));
            }

            $done[$deal] = true;
        }
    }

    /**
     * D-1624: the parts still without price in the boards' frozen prices — named in the dialog of «Bestanden», with their
     * stock page.
     *
     * @param list<int> $lots
     * @return array<int, string> material → its name
     */
    public function missingPrices(array $lots): array
    {
        $things = [];

        foreach ($this->costOf($lots) as $cost) {
            // Stefan 23.12. «der Fehler wurde beim Fertigstellen trotzdem angezeigt … scheint das nicht neu zu laden»: a value
            // entered in the stock since the completion counts — the stock prices the parts again with today's values, as
            // «Bestanden» will; the frozen parts only where it does not.
            foreach ((array) ($cost['parts_today'] ?? $cost['parts'] ?? []) as $part) {
                if (($part['unit_price'] ?? null) === null) {
                    $things[] = (int) ($part['thing'] ?? 0);
                }
            }
        }

        $things = array_values(array_unique(array_filter($things)));

        return $things === [] ? [] : array_intersect_key($this->labelsOf($things), array_flip($things)) + array_fill_keys($things, '');
    }

    /** D-1624: the last test time per board of a board material, to preset the dialog; null when none was given. */
    public function lastTestMinutes(int $material): ?float
    {
        $answer = $material > 0 && has_filter(self::COST_FILTER) ? apply_filters(self::COST_FILTER, null, ['thing' => $material]) : null;

        return is_array($answer) && is_numeric($answer['test']['minutes'] ?? null) ? (float) $answer['test']['minutes'] : null;
    }

    /** @param callable(): int $work */
    private function inOneAct(callable $work): int
    {
        if (! method_exists(\Taxmod\WordPress\ModelDoor::class, 'inAct')) {
            return $work();
        }

        $answer = \Taxmod\WordPress\ModelDoor::inAct($work);

        // The act's own number, which the undo takes; the stock's answer inside it otherwise.
        return (int) ($answer['act'] ?? 0) ?: (int) $answer['result'];
    }

    /**
     * D-1433 D: «Fertigstellen» — every open board (in test or in rework) passed and moved, one act.
     *
     * @param array<string, string> $later D-1653, {@see passBoards()}
     */
    public function finishAll(int $order, string $today, ?float $testMinutes = null, array $later = []): int
    {
        $open = $this->unfinishedLots($order);

        if ($open === []) {
            throw ManufacturingError::nothingSelected();
        }

        return $this->passBoards($order, $open, $today, $testMinutes, $later);
    }

    /**
     * The boards «Fertigstellen» passes: those on «Test» or «Nacharbeit».
     *
     * @return list<int>
     */
    public function unfinishedLots(int $order): array
    {
        return array_keys(array_filter($this->testLots($order), static fn (array $lot): bool => in_array(Positions::ofLot($lot['state']), [Positions::TEST, Positions::REWORK], true)));
    }

    /**
     * D-1433 D, architecture 18.11.: «Zurück in Fertigung» takes the finished boards back onto «Test», untested; before the
     * completion only the undo goes (D-1410). D-1611: with `$lots` only those passed boards — the row's and the bar's
     * «Zurück in Test».
     *
     * @param list<int>|null $lots null: every passed board still in stock
     */
    public function backToTest(int $order, string $today, ?array $lots = null): int
    {
        $place = has_filter(self::TEST_PLACE_FILTER) ? (int) apply_filters(self::TEST_PLACE_FILTER, null) : 0;
        // D-1611: a passed board still in stock — one gone (sold, used) has nothing to take back.
        $all   = array_keys(array_filter($this->testLots($order), static fn (array $lot): bool => Positions::ofLot($lot['state']) === Positions::DONE && $lot['quantity'] > 0.0));
        $done  = $lots === null ? $all : array_values(array_intersect($all, array_map('intval', $lots)));

        if ($place <= 0) {
            throw ManufacturingError::notConfigured('test_place');
        }

        if ($done === []) {
            throw ManufacturingError::nothingSelected();
        }

        // D-1653: what the boards were delivered without opens again only when every passed board goes back — the others keep it.
        $whole = array_diff($all, $done) === [];

        // D-1611, D-1624: back in test the price is the one before the test — the test time leaves with the move, one act.
        return $this->inOneAct(function () use ($order, $done, $all, $place, $today, $whole, $lots): int {
            $act = $this->moveLots($order, $done, $place, 'untested', $lots === null ? __('Order back to build', 'taxmod-manufacturing') : __('Piece back to test', 'taxmod-manufacturing'), $today);
            // E13b: a board of the same completion that stays passed keeps the test time, and so its price.
            $this->priceTest($order, $done, null, true, array_values(array_diff($all, $done)));

            if ($whole) {
                $built = $this->order($order);
                $this->reopenDeferred($built, array_filter(array_combine(array_map(static fn (Assembly $a): int => $a->id, $built->assemblies), array_map(static fn (Assembly $a): array => $a->notSupplied, $built->assemblies)) ?: []), true);
            }

            return $act;
        });
    }

    /**
     * D-1611, D-1701 «Verschrotten» taken back: the Vorgang «Defekt/Ausschuss» of each chosen scrapped board is cancelled by a
     * Storno — the board comes back where it lay, its test report still «defekt», so it stands in «Nacharbeit». A Vorgang that
     * scrapped several boards goes back whole (one Storno per Vorgang). One act.
     *
     * @param list<int> $lots
     */
    public function unscrapBoards(int $order, array $lots): int
    {
        $deals = $this->scrapDealsOf($order, $lots);

        if ($deals === []) {
            throw ManufacturingError::nothingSelected();
        }

        $who = wp_get_current_user()->display_name;

        return (int) \Taxmod\WordPress\ModelDoor::inAct(function () use ($deals, $who): void {
            foreach ($deals as $deal) {
                $this->stockAnswer(apply_filters(self::CANCEL_LOSS_FILTER, null, ['deal' => $deal, 'who' => $who]));
            }
        })['act'];
    }

    /**
     * D-1611: the open scrap Vorgänge of the order that took one of `$lots`, or with `$lots` null: lot → its Vorgang, for every
     * scrapped board the stock names. Empty from a stock that does not name the lots of a Vorgang.
     *
     * @param list<int>|null $lots
     * @return array<int, int> lot → Vorgang (with `$lots` given: the Vorgänge, keyed by themselves)
     */
    public function scrapDealsOf(int $order, ?array $lots = null): array
    {
        if (! $this->canCancelScrap()) {
            return [];
        }

        $wanted = $lots === null ? null : array_flip(array_map('intval', $lots));
        $out    = [];

        foreach ($this->bookingsOf($order) as $booking) {
            if ($booking['kind'] !== 'scrap' || $booking['cancelled'] || $booking['lots'] === null) {
                continue;
            }

            foreach ($booking['lots'] as $lot) {
                if ($wanted === null) {
                    $out[$lot] = $booking['deal'];
                } elseif (isset($wanted[$lot])) {
                    $out[$booking['deal']] = $booking['deal'];
                }
            }
        }

        return $out;
    }

    /**
     * Stefan 27.12.2026: the picks into the box not yet cancelled — what «Delete» puts back with «Return the container on delete».
     *
     * @return list<array{deal: int, date: string, kind: string, title: string, lines: array<int, float>, positions: list<int>, lots: list<int>|null, reason: string, cancelled: bool, replacements: list<array{deal: int, lines: array<int, float>, cancelled: bool}>}>
     */
    public function openPicks(int $order): array
    {
        return array_values(array_filter($this->picksOf($order), static fn (array $pick): bool => ! $pick['cancelled'] && array_filter($pick['lines'], static fn (float $q): bool => $q > 0.0) !== []));
    }

    /**
     * D-1611, D-1701: picks into the box taken back, each by a Storno of its Umbuchung — refused by the stock when the goods
     * left the box already (built in). One act, nothing half done.
     *
     * @param list<int> $deals
     */
    public function cancelPicks(int $order, array $deals): int
    {
        if (! has_filter(self::CANCEL_TRANSFER_FILTER)) {
            throw ManufacturingError::stockRefused(__('The stock does not offer cancelling transfers yet.', 'taxmod-manufacturing'));
        }

        $own = array_filter($this->picksOf($order), static fn (array $b): bool => ! $b['cancelled'] && in_array($b['deal'], array_map('intval', $deals), true));

        if ($own === []) {
            throw ManufacturingError::nothingSelected();
        }

        $who = wp_get_current_user()->display_name;

        return (int) \Taxmod\WordPress\ModelDoor::inAct(function () use ($own, $who): void {
            foreach ($own as $pick) {
                $this->stockAnswer(apply_filters(self::CANCEL_TRANSFER_FILTER, null, ['deal' => $pick['deal'], 'who' => $who]));
            }
        })['act'];
    }

    /**
     * Stefan 19.12. «das Ablängen … rückgängig machen würde genau alle diese Schritte rückgängig machen»: the Storno of one cut —
     * the strip back to its place, the pieces and rests out again — as one Vorgang at the stock (D-1036, D-1701; the stock refuses
     * while a piece no longer lies where the cut put it, E38). The order's reservations of the pieces' lengths are given free in
     * the same act, so no reservation is left on a piece that is gone. Only before «Test», while the pieces lie loose (D-1611).
     */
    public function cancelCut(int $order, int $deal): int
    {
        if (! has_filter(self::CANCEL_LOSS_FILTER)) {
            throw ManufacturingError::stockRefused(__('The stock does not offer cancelling a cut yet.', 'taxmod-manufacturing'));
        }

        $built = $this->order($order);

        // Stefan 19.12. 23:39: before «Test» the pieces lie loose in the container; from «Test» on they are built in.
        if (! in_array(\TaxmodManufacturing\Core\Positions::orderStep($built, $this->testLots($order)), ['order_planned', 'order_staging', 'order_building'], true)) {
            throw ManufacturingError::stockRefused(__('Built in: first «← Back to build», then cancel.', 'taxmod-manufacturing'));
        }

        $cut = null;

        foreach ($this->bookingsOf($order) as $booking) {
            $signs = array_map(static fn (float $q): int => $q <=> 0.0, $booking['lines']);

            if ($booking['deal'] === $deal && $booking['kind'] === 'consumption' && ! $booking['cancelled'] && in_array(-1, $signs, true) && in_array(1, $signs, true)) {
                $cut = $booking;
            }
        }

        if ($cut === null) {
            throw ManufacturingError::nothingSelected();
        }

        $pieces = array_keys(array_filter($cut['lines'], static fn (float $q): bool => $q > 0.0));
        $held   = array_column(array_filter($this->reservationRows($order), static fn (array $r): bool => in_array($r['thing'], $pieces, true)), 'line');
        $who    = wp_get_current_user()->display_name;

        return (int) \Taxmod\WordPress\ModelDoor::inAct(function () use ($order, $deal, $held, $who): void {
            if ($held !== [] && $this->canRelease()) {
                $this->release($order, $held);
            }

            $this->stockAnswer(apply_filters(self::CANCEL_LOSS_FILTER, null, ['deal' => $deal, 'who' => $who]));
        })['act'];
    }

    /**
     * D-1611: of the ticked boards those in one of `$statuses` — an act of the test list touches only boards it fits.
     *
     * @param list<int> $lots
     * @param list<string> $statuses
     * @return list<int>
     */
    public function lotsIn(int $order, array $lots, array $statuses): array
    {
        $mine = $this->testLots($order);

        return array_values(array_filter(array_map('intval', $lots), static fn (int $lot): bool => isset($mine[$lot]) && in_array(Positions::ofLot($mine[$lot]['state']), $statuses, true)));
    }

    /**
     * Stefan 30.11. 20:35 «von fertig nach Test, von Test nach Bau kann man zurückstellen … dann müssen die Bestände wieder da
     * sein»: the completion taken back — every board of every assembly unfinished again, so the parts go back into the box and
     * the boards out of the stock, the same way a lowered «Fertig» count has always booked (D-1143, D-1302). Only while every
     * board is untested and still lies there; one act.
     */
    public function backToBuild(int $order, string $today): int
    {
        if (! method_exists(\Taxmod\WordPress\ModelDoor::class, 'inAct')) {
            throw ManufacturingError::noActBracket();
        }

        $built = $this->order($order);
        $lots  = $this->testLots($order);

        if (Positions::orderStep($built, $lots) !== 'order_test') {
            throw ManufacturingError::unknownStatus('back_build');
        }

        foreach ($lots as $lot) {
            if (Positions::ofLot($lot['state']) !== Positions::TEST || $lot['quantity'] <= 0.0) {
                throw ManufacturingError::boardsTested($order);
            }
        }

        $answer = \Taxmod\WordPress\ModelDoor::inAct(function () use ($built, $today): void {
            $cancelled = $this->cancelBuildConsumption($built->id, $today);

            foreach ($built->assemblies as $part) {
                if ($part->done > 0) {
                    $this->updateAssembly($built->id, $part->id, [], $part->unused, null, 0, null, $today, null, null, $cancelled);
                }
            }
        });

        return (int) ($answer['act'] ?? 0);
    }

    /** Prüftor 04.12. (D-1701): the stock's Storno of a build's consumption; without it the parts are booked back as before. */
    public const CANCEL_BUILD_FILTER = 'taxmod_stock_cancel_build';

    /**
     * Prüftor 04.12. (D-1701 «Buchungen nur per Storno»): «Zurück in Bau» takes the consumption back by a Storno of each consumption
     * Vorgang, so a second «Bestücken und abschließen» is no double in the stock's check. False — booked back the old way — where the
     * stock offers no Storno yet or the order was given back the old way before (`not_cancellable`).
     */
    private function cancelBuildConsumption(int $order, string $today): bool
    {
        if (! has_filter(self::CANCEL_BUILD_FILTER)) {
            return false;
        }

        $answer = apply_filters(self::CANCEL_BUILD_FILTER, null, ['reference' => $order, 'date' => $today]);

        if (is_wp_error($answer)) {
            if ($answer->get_error_code() === 'taxmod_stock_not_cancellable') {
                return false;
            }

            throw ManufacturingError::stockRefused($answer->get_error_message());
        }

        return is_array($answer);
    }

    /**
     * D-1433 B: rework done, the boards back in «Test» — untested again, the note as Befund.
     *
     * @param list<int> $lots
     */
    public function retest(int $order, array $lots, string $note, string $today): int
    {
        return $this->recordTest($order, $lots, 'untested', $note, $today);
    }

    /**
     * @param list<int>                               $lots
     * @param array<int, list<array<string, mixed>>> $steps lot → step results (B25), [] for none
     */
    private function moveLots(int $order, array $lots, int $place, string $result, string $note, string $today, array $steps = []): int
    {
        $answer = apply_filters(self::MOVE_LOTS_FILTER, null, ['lots' => $lots, 'place' => $place, 'date' => $today, 'title' => $this->order($order)->label, 'reference' => $order, 'result' => $result, 'note' => $note]
            + ($steps === [] ? [] : ['steps' => array_intersect_key($steps, array_flip($lots))]));

        if (is_wp_error($answer) || ! is_int($answer)) {
            throw ManufacturingError::stockRefused(is_wp_error($answer) ? $answer->get_error_message() : __('The stock did not answer.', 'taxmod-manufacturing'));
        }

        return $answer;
    }

    /**
     * B25/N6: the stock's test data of these boards — the plan of each board's revision, its protocols, the first articles and
     * serial numbers; null from a stock without it (before 2.0), so the test works as before.
     *
     * @param list<int> $lots
     * @return array{plan: array<int, list<array<string, mixed>>>, protocols: array<int, list<array<string, mixed>>>, first: list<int>, serials: array<int, string>, keeps: bool}|null
     */
    public function testProtocols(array $lots): ?array
    {
        if ($lots === [] || ! has_filter(self::TEST_PROTOCOLS_FILTER)) {
            return null;
        }

        $answer = apply_filters(self::TEST_PROTOCOLS_FILTER, null, ['lots' => array_values($lots)]);

        if (! is_array($answer)) {
            return null;
        }

        return [
            'plan'      => (array) ($answer['plan'] ?? []),
            'protocols' => (array) ($answer['protocols'] ?? []),
            'first'     => array_values(array_map('intval', (array) ($answer['first'] ?? []))),
            'serials'   => array_map('strval', (array) ($answer['serials'] ?? [])),
            'keeps'     => (bool) ($answer['keeps'] ?? false),
        ];
    }

    /** D-1433 E: the stock's own label button of a board, printed only when pressed (his rule 15.11.); '' without it. */
    public function lotLabelButton(int $lot): string
    {
        $button = has_filter(self::LOT_LABEL_FILTER) ? apply_filters(self::LOT_LABEL_FILTER, '', ['lot' => $lot]) : '';

        return is_string($button) ? $button : '';
    }

    /**
     * D-1419 «Test bestanden» / «Test nicht bestanden …» on the ticked boards; the stock writes the test report, one act.
     *
     * @param list<int> $lots
     * @param 'passed'|'failed'|'untested' $result
     */
    public function recordTest(int $order, array $lots, string $result, string $note, string $today, array $steps = []): int
    {
        $own    = $this->ownLots($order, $lots);
        $answer = apply_filters(self::TEST_RESULT_FILTER, null, ['lots' => $own, 'result' => $result, 'note' => $note, 'date' => $today, 'reference' => $order]
            + ($steps === [] ? [] : ['steps' => array_intersect_key($steps, array_flip($own))]));

        if (is_wp_error($answer) || ! is_int($answer)) {
            throw ManufacturingError::stockRefused(is_wp_error($answer) ? $answer->get_error_message() : __('The stock did not answer.', 'taxmod-manufacturing'));
        }

        return $answer;
    }

    /**
     * D-1419 «Verschrotten …»: the ticked boards leave whole as «Defekt/Ausschuss» with the order as Bezug (D-1420).
     *
     * @param list<int> $lots
     */
    public function scrapBoards(int $order, array $lots, string $reason, string $today): int
    {
        $built  = $this->order($order);
        $answer = apply_filters(self::SCRAP_LOTS_FILTER, null, ['lots' => $this->ownLots($order, $lots), 'reference' => $order, 'reason' => $reason, 'title' => $built->label, 'date' => $today]);

        if (is_wp_error($answer) || ! is_int($answer)) {
            throw ManufacturingError::stockRefused(is_wp_error($answer) ? $answer->get_error_message() : __('The stock did not answer.', 'taxmod-manufacturing'));
        }

        return $answer;
    }

    /**
     * Only boards of this order are acted on, whatever the form sent.
     *
     * @param list<int> $lots
     * @return list<int>
     */
    private function ownLots(int $order, array $lots): array
    {
        $own = array_values(array_intersect(array_map('intval', $lots), array_keys($this->testLots($order))));

        if ($own === []) {
            throw ManufacturingError::nothingSelected();
        }

        return $own;
    }

    /** Whether finished boards go into stock (D-1143): the model knows the material node and the stock module books it. */
    public function canReceive(): bool
    {
        $s = $this->structure();

        return $s->hasNode('hardware') && $s->hasField('assembled_revision') && has_filter(self::OUTPUT_FILTER) && has_filter(self::CREATE_THING_FILTER);
    }

    /**
     * Boards with every used position fitted once these counts are saved (D-1146).
     *
     * @param array<int, int> $fitted
     * @param list<int> $unused
     * @param list<array{id: int, count: float, fitting: string}> $list
     */
    private function boardsAfter(Assembly $part, array $fitted, array $unused, array $list): int
    {
        $counts = [];

        foreach ($list as $position) {
            if ($position['fitting'] === 'no' || in_array($position['id'], $unused, true)) {
                continue;
            }

            // Prüftor 02.01.2027: a piece cut from another position's strip is fitted as that one is (StripCuts::shared()).
            if ((int) ($position['cut_in'] ?? 0) > 0 && ! in_array((int) $position['cut_in'], $unused, true)) {
                continue;
            }

            $counts[] = $fitted[$position['id']] ?? $part->fittedOn($position['id'], (float) $position['count']);
        }

        // Live-Check 21.11. (88226): nothing to fit is fitted on every board (package assumption §4, 7); callers cap at the count.
        return $counts === [] ? PHP_INT_MAX : min($counts);
    }

    /**
     * Finished boards as their own material (D-1143), untested, one lot per piece, onto the stock's place «Test» when one is
     * set, else into the order's box (D-1342); fewer finished give them back.
     */
    /**
     * @param array<string, mixed>|null $cost D-1425: the breakdown per board, the stock freezes it at each new lot
     */
    private function bookOutput(BuildOrder $order, int $revision, int $boards, string $today, ?int $sparte, ?array $cost = null, int $variant = 0): void
    {
        // Stefan 08.12.: a kit's completeness check is its test — kits go onto «Test» untested, like boards.
        $test  = has_filter(self::TEST_PLACE_FILTER) ? (int) apply_filters(self::TEST_PLACE_FILTER, null) : 0;
        $place = $test > 0 ? $test : $order->box;

        if ($place === null) {
            throw ManufacturingError::stockRefused(__('No container is assigned to the order.', 'taxmod-manufacturing'));
        }

        $answer = apply_filters(self::OUTPUT_FILTER, null, ['reference' => $order->id, 'place' => $place, 'lines' => [$this->materialFor($revision, $sparte, $order->kit, $variant) => (float) $boards], 'title' => $order->label, 'date' => $today]
            + ($cost === null ? [] : ['cost' => $cost]));

        if (is_wp_error($answer)) {
            throw ManufacturingError::stockRefused($answer->get_error_message());
        }
    }

    /**
     * The material «assembled board» of a revision (D-1261): the hardware record whose «Revision» names it. Made at the first
     * finished board in the Sparte chosen then — the Sparte is where the record lies, nothing else stores it.
     * D-1460: the plan's «Systeme» are copied into the new record once; an existing record is left as it is.
     * Stefan 01.01.2027: with an assembly variant the material is the variant's own, named «…, bestückt · <Variante>».
     */
    public function materialFor(int $revision, ?int $sparte = null, bool $kit = false, int $variant = 0): int
    {
        $variant  = $this->canVariantMaterial() ? $variant : 0;
        $existing = $this->existingMaterial($revision, $kit, $variant);

        if ($existing !== null) {
            return $existing;
        }

        $s = $this->structure();

        // A variant's own material lies where the revision's other finished material lies — nothing to ask again.
        if (($sparte === null || $sparte <= 0) && $variant > 0) {
            $sibling = $this->existingMaterial($revision, $kit);
            $sparte  = $sibling === null ? null : ($this->modelNodesOf([$sibling])[$sibling] ?? null);
        }

        if ($sparte === null || $sparte <= 0) {
            throw ManufacturingError::sparteNeeded($revision);
        }

        // Earth r136: a Sparte whose node does not carry «Bestückungsvariante» (a copy without act 936152) makes the material as
        // before D-1930 — without the variant, rather than a write the model refuses.
        $carried = $variant > 0 ? array_keys($this->ask(static fn (ModelDoor $door): array => $door->fields($sparte))) : [];
        $kept    = MadeMaterial::storable($variant, $carried, $s->field('assembled_variant'));

        if ($kept !== $variant) {
            error_log(sprintf('taxmod-manufacturing: node %d does not carry the field «Bestückungsvariante»; material of revision %d made without variant %d.', $sparte, $revision, $variant)); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
            $variant = $kept;
        }

        // D-1176: the revision's name with «bestückt»; every other field stays empty until reviewed (D-1250, D-1255).
        $name   = $this->madeName($revision, $kit, $variant);
        $answer = apply_filters(self::CREATE_THING_FILTER, null, ['name' => $name, 'group' => $sparte]);

        if (is_wp_error($answer) || ! is_int($answer)) {
            throw ManufacturingError::stockRefused(is_wp_error($answer) ? $answer->get_error_message() : __('The stock created no material.', 'taxmod-manufacturing'));
        }

        $values = [(string) $s->field('assembled_revision') => (string) $revision];

        if ($variant > 0) {
            $values[(string) $s->field('assembled_variant')] = (string) $variant;
        }

        // D-1460: nothing inherited, nothing kept in step — the plan's value, once; empty stays empty. A kit the same: it is
        // the same putting together, in a bag instead of soldered (his word 19.11. 07:01).
        $systems = $this->planSystems($revision);

        if ($systems !== []) {
            $values[(string) $s->field('hardware_systems')] = ['values' => array_map('strval', $systems)];
        }

        if ($this->canCopySystems()) {
            $this->made[$answer] = $systems;
        }

        // D-1428: the art tells kit and assembled board apart, never the name.
        if ($s->hasField('assembled_art') && $s->hasValue($kit ? 'art_kit' : 'art_fitting')) {
            $values[(string) $s->field('assembled_art')] = (string) $s->value($kit ? 'art_kit' : 'art_fitting');
        }

        $this->modelWrite([['op' => 'set_values', 'record' => (string) $answer, 'values' => $values]]);
        $this->modelMarkForReview([$answer]);

        return $answer;
    }

    /**
     * D-1600, his choice 30.11. «A: Knopf an der Revision»: the assembled or kit material of a revision made from its record,
     * without an order — the same {@see materialFor()} the first finished piece uses, so name, art and «Review nötig» are the
     * same; no lot, no booking. A sale can then be given its material. One act (D-1407), undone in one step.
     *
     * @return int the material's record id — the one there is, else the new one
     */
    public function makeMadeMaterial(int $revision, ?int $sparte, bool $kit, int $variant = 0): int
    {
        if (! $this->canReceive() || ($kit && ! $this->canKit())) {
            throw ManufacturingError::notConfigured($kit ? 'assembled_art' : 'assembled_revision');
        }

        if (! $this->table('board_revision')->has($revision)) {
            throw ManufacturingError::notARevision($revision);
        }

        $have = $this->existingMaterial($revision, $kit, $variant);

        if ($have !== null) {
            return $have;
        }

        $make = fn (): int => $this->materialFor($revision, $sparte, $kit, $variant);

        if (! method_exists(\Taxmod\WordPress\ModelDoor::class, 'inAct')) {
            return $make();
        }

        return (int) (\Taxmod\WordPress\ModelDoor::inAct($make)['result'] ?? 0);
    }

    /** The stock page of a material showing its data; null while the stock module offers none. */
    public function materialUrl(int $thing): ?string
    {
        $page = \TaxmodStock\WordPress\Admin\StockPage::class;

        return class_exists($page) && method_exists($page, 'thingUrl') ? $page::thingUrl($thing, 'daten') : null;
    }

    /**
     * D-1428: the kit and the assembled board of a revision are told apart by their art; one without art is assembled.
     * Stefan 01.01.2027: with a variant, the material naming it ({@see MadeMaterial::choose()}).
     */
    public function existingMaterial(int $revision, bool $kit = false, int $variant = 0): ?int
    {
        $s     = $this->structure();
        $found = $this->modelReferrers([$revision], $s->field('assembled_revision'));
        $arts  = null;

        if ($found !== [] && $s->hasField('assembled_art') && $s->hasValue('art_kit')) {
            $arts  = $this->modelRecords($found);
            $found = array_values(array_filter($found, static fn (int $thing): bool => ((int) ($arts->first($thing, $s->field('assembled_art')) ?? 0) === $s->value('art_kit')) === $kit));
        } elseif ($kit) {
            return null;
        }

        if ($found === [] || ! $this->canVariantMaterial()) {
            return $found === [] ? null : min($found);
        }

        $records = $arts ?? $this->modelRecords($found);
        $of      = [];

        foreach ($found as $thing) {
            $of[$thing] = (int) ($records->first($thing, $s->field('assembled_variant')) ?? 0);
        }

        return MadeMaterial::choose($of, $variant);
    }

    /** D-1176 + D-1930: the name a new finished or kit material of the revision gets — «…, bestückt · <Variante>». */
    public function madeName(int $revision, bool $kit, int $variant = 0): string
    {
        $base = $this->labelsOf([$revision])[$revision] ?? '#' . $revision;
        $made = $kit ? sprintf(__('%s, kit', 'taxmod-manufacturing'), $base) : sprintf(__('%s, fitted', 'taxmod-manufacturing'), $base);

        return MadeMaterial::named($made, $variant > 0 ? MadeMaterial::withoutKnownVersion($this->variantNames([$variant])[$variant] ?? '#' . $variant, $base, $this->versionsOf([$revision])[$revision] ?? '') : '');
    }

    /** Stefan 01.01.2027: whether this site's model lets a finished material name its assembly variant. */
    public function canVariantMaterial(): bool
    {
        return $this->structure()->hasField('assembled_variant');
    }

    /**
     * Stage 1.4, Frage 5 (Stefan 23.12.; L4 entschieden 12.12.): the content of a kit material of a revision — the parts of its
     * parts list that are fitted (not «nicht bestücken», not «extern»), summed per material, and its bare board once. Null for a
     * material that is no kit or names no revision.
     *
     * @return array{revision: int, content: array<int, float>}|null
     */
    public function kitContentOf(int $thing): ?array
    {
        $s = $this->structure();

        if ($thing <= 0 || ! $this->canKit() || ! $s->hasField('assembled_revision')) {
            return null;
        }

        $record   = $this->modelRecords([$thing]);
        $revision = (int) ($record->first($thing, $s->field('assembled_revision')) ?? 0);

        if ((int) ($record->first($thing, $s->field('assembled_art')) ?? 0) !== (int) $s->value('art_kit')) {
            return null;
        }

        // A bought kit marked «Kit» without a revision: a kit whose content is still missing (Stefan 23.12.).
        if ($revision <= 0) {
            return ['revision' => 0, 'content' => []];
        }

        $content = [];
        $board   = $this->bareBoards()[$revision] ?? 0;

        if ($board > 0) {
            $content[$board] = 1.0;
        }

        foreach ($this->partsLists([$revision])[$revision] ?? [] as $line) {
            if ($line['fitting'] === '' && $line['thing'] > 0) {
                $content[$line['thing']] = ($content[$line['thing']] ?? 0.0) + $line['count'];
            }
        }

        return ['revision' => $revision, 'content' => $content];
    }

    /**
     * Stage 1.4, Frage 5 (Stefan 23.12.: bought kits are kits too): marks materials as art «Kit» — what was asked, its label and
     * art now, and, with `$dryRun` false, one act setting the art. A material of a revision is left out (its art is the
     * manufacturing's). Way back: undo the act.
     *
     * @param list<int> $things
     * @return array{rows: list<array{thing: int, label: string, kit: bool, skipped: string}>, act?: int|null}
     */
    public function markKits(array $things, bool $dryRun = true): array
    {
        $s = $this->structure();

        if (! $this->canKit()) {
            throw ManufacturingError::notConfigured('assembled_art');
        }

        $things  = array_values(array_unique(array_filter(array_map('intval', $things))));
        $records = $this->modelRecords($things);
        $labels  = $this->labelsOf($things);
        $kit     = (string) $s->value('art_kit');
        $rows    = [];
        $changes = [];

        foreach ($things as $thing) {
            $is       = (string) ($records->first($thing, $s->field('assembled_art')) ?? '') === $kit;
            $revision = $s->hasField('assembled_revision') ? (int) ($records->first($thing, $s->field('assembled_revision')) ?? 0) : 0;
            $skipped  = ! $records->has($thing) ? 'unknown' : ($revision > 0 ? 'has_revision' : ($is ? 'already_kit' : ''));
            $rows[]   = ['thing' => $thing, 'label' => (string) ($labels[$thing] ?? '#' . $thing), 'kit' => $is, 'skipped' => $skipped];

            if ($skipped === '') {
                $changes[] = ['op' => 'set_values', 'record' => (string) $thing, 'values' => [(string) $s->field('assembled_art') => ['values' => [$kit]]]];
            }
        }

        if ($dryRun || $changes === []) {
            return ['rows' => $rows];
        }

        return ['rows' => $rows, 'act' => $this->modelWrite($changes)['act'] ?? null];
    }

    /**
     * D-1616 (CD-7): {@see existingMaterial()} for many revisions at once — one read of the referrers, one of their records.
     *
     * @param list<int> $revisions
     * @return array<int, ?int> revision → its board material (not the kit), null when none exists yet
     */
    public function existingMaterials(array $revisions): array
    {
        $s     = $this->structure();
        $out   = array_fill_keys($revisions, null);
        $found = $revisions === [] ? [] : $this->modelReferrers($revisions, $s->field('assembled_revision'));

        if ($found === []) {
            return $out;
        }

        $things = $this->modelRecords($found);
        $kitArt = $s->hasField('assembled_art') && $s->hasValue('art_kit');

        foreach ($found as $thing) {
            if ($kitArt && (int) ($things->first($thing, $s->field('assembled_art')) ?? 0) === $s->value('art_kit')) {
                continue;
            }

            $revision = (int) ($things->first($thing, $s->field('assembled_revision')) ?? 0);

            if (array_key_exists($revision, $out)) {
                $out[$revision] = $out[$revision] === null ? $thing : min($out[$revision], $thing);
            }
        }

        return $out;
    }

    /** D-1428: whether this site's model knows the art «Kit» at order and material. */
    public function canKit(): bool
    {
        $s = $this->structure();

        return $s->hasField('order_art') && $s->hasField('assembled_art') && $s->hasValue('art_kit') && $s->hasValue('art_fitting');
    }

    /** The path of the Sparte a made material lies in, below Hardware («Erweiterungskarten › Sonstiges»); null outside it. */
    public function sparteOf(int $material): ?string
    {
        $root  = $this->structure()->node('hardware');
        $node  = $this->modelNodesOf([$material])[$material] ?? null;
        $tree  = $node === null ? [] : $this->modelTree($root);
        $names = [];

        for ($at = $node; $at !== null && $at !== $root && isset($tree[$at]); $at = $tree[$at]['parent']) {
            array_unshift($names, $tree[$at]['name']);
        }

        return $names === [] ? null : implode(' › ', $names);
    }

    /**
     * The Sparte to suggest for a revision without its material yet: where another revision of the same board lies (D-1261).
     */
    public function suggestedSparte(int $revision): ?int
    {
        $s      = $this->structure();
        $boards = $this->modelReferrers([$revision], $s->field('board_revisions'));

        if ($boards === []) {
            return null;
        }

        $table     = $this->modelRecords($boards);
        $revisions = [];

        foreach ($boards as $board) {
            foreach ($table->all($board, $s->field('board_revisions')) as $other) {
                $revisions[] = (int) $other;
            }
        }

        $nodes = $this->modelNodesOf($this->modelReferrers(array_values(array_diff($revisions, [$revision])), $s->field('assembled_revision')));

        return $nodes === [] ? null : (int) reset($nodes);
    }

    public function setBox(int $order, int $box): void
    {
        $this->modelWrite($this->orderChanges()->setBox($this->order($order), $box));
    }

    /** Stage 2.0 item 62: the first picture of a board revision as a URL, '' without one (media id or address). */
    public function revisionImage(int $revision, string $size = 'large'): string
    {
        $s = $this->structure();

        if (! $s->hasField('images')) {
            return '';
        }

        try {
            $first = (string) ($this->table('board_revision')->all($revision, $s->field('images'))[0] ?? '');
        } catch (ManufacturingError) {
            return '';
        }

        // A picture is kept as its attachment id, written «media:<id>» by a module, or as an address.
        $media = preg_match('/^(?:media:)?(\d+)$/', $first, $m) === 1 ? (int) $m[1] : 0;

        return $media > 0 ? (string) wp_get_attachment_image_url($media, $size) : (wp_http_validate_url($first) ? $first : '');
    }

    /**
     * Stefan 24.12.: the schematic and assembly plan of each revision as links, read from its «Quellen» (D-999) in one go;
     * empty while the model lacks the sources or the two categories.
     *
     * @param list<int> $revisions
     * @return array<int, list<array{kind: string, url: string}>> revision → its plans, schematics first
     */
    public function revisionPlans(array $revisions): array
    {
        $s    = $this->structure();
        $need = ['revision_sources', 'source_website', 'source_file', 'source_category'];

        if ($revisions === [] || array_filter($need, static fn (string $k): bool => ! $s->hasField($k)) !== []) {
            return [];
        }

        $categories = [];

        foreach (['category_schematic' => RevisionPlans::SCHEMATIC, 'category_assembly' => RevisionPlans::ASSEMBLY, 'category_gerber' => RevisionPlans::GERBER] as $key => $kind) {
            $s->hasValue($key) && $categories[(string) $s->value($key)] = $kind;
        }

        if ($categories === []) {
            return [];
        }

        $revisions = array_values(array_unique($revisions));
        $revT      = $this->modelRecords($revisions);
        $of        = [];

        foreach ($revisions as $revision) {
            $of[$revision] = array_map('intval', $revT->all($revision, $s->field('revision_sources')));
        }

        $srcT    = $this->modelRecords(array_values(array_unique(array_merge([], ...array_values($of)))));
        $resolve = static function (string $v): string {
            $media = preg_match('/^(?:media:)?(\d+)$/', $v, $m) === 1 ? (int) $m[1] : 0;

            return $media > 0 ? (string) wp_get_attachment_url($media) : (wp_http_validate_url($v) ? $v : '');
        };
        $out = [];

        foreach ($of as $revision => $sources) {
            $rows = array_map(static fn (int $src): array => [
                'category' => (string) ($srcT->first($src, $s->field('source_category')) ?? ''),
                'website'  => (string) ($srcT->first($src, $s->field('source_website')) ?? ''),
                'file'     => (string) ($srcT->first($src, $s->field('source_file')) ?? ''),
            ], $sources);
            $plans = RevisionPlans::of($rows, $categories, $resolve);
            $plans === [] || $out[$revision] = $plans;
        }

        return $out;
    }

    /**
     * Stefan 01.01.2027: the Gerber zip of a revision as a download link, from its «Quellen»; a note where the revision has none.
     *
     * @return list<string> escaped HTML
     */
    public function gerberLinks(int $revision): array
    {
        if ($revision <= 0 || ! $this->structure()->hasValue('category_gerber')) {
            return [];
        }

        $urls = array_column(array_filter($this->revisionPlans([$revision])[$revision] ?? [], static fn (array $p): bool => $p['kind'] === RevisionPlans::GERBER), 'url');

        if ($urls === []) {
            return ['<span class="description">' . esc_html__('No Gerber at the revision (Quellen, category Gerber)', 'taxmod-manufacturing') . '</span>'];
        }

        // Design-Nachtcheck 02.01. (G26): the one link of the modeller, which decides the tab itself.
        return array_map(static fn (string $url): string => \Taxmod\WordPress\Admin\Link::to($url, __('Download Gerber', 'taxmod-manufacturing') . ' · ' . (wp_basename((string) wp_parse_url($url, PHP_URL_PATH)) ?: 'zip')), $urls);
    }

    /**
     * Stefan 2026-12-30: the project's original page and repository as rows of the revision's «Quellen» in the record view, the
     * repository at the tag of the revision's version where there is one ({@see ProjectSources}). [] for any other record, and
     * until the two source categories are set in the structure.
     *
     * @return list<array{label: string, address: string, category: int}>
     */
    public function projectSourceRows(int $revision): array
    {
        $s = $this->structure();

        foreach (['revision_sources', 'source_website', 'source_category', 'label'] as $key) {
            if (! $s->hasField($key)) {
                return [];
            }
        }

        $categories = [];

        foreach (['category_original' => false, 'category_repository' => true] as $key => $repository) {
            $s->hasValue($key) && $categories[$s->value($key)] = $repository;
        }

        $project = $categories === [] ? 0 : $this->projectOfBoard($this->boardsOfRevisions([$revision])[$revision] ?? 0);

        if ($project === 0) {
            return [];
        }

        $own     = $this->modelRecords([$project, $revision]);
        $sources = array_map('intval', $own->all($project, $s->field('revision_sources')));
        $table   = $this->modelRecords($sources);
        $rows    = [];

        foreach ($sources as $source) {
            $category = (int) ($table->first($source, $s->field('source_category')) ?? 0);

            if (isset($categories[$category])) {
                $rows[] = [
                    'label'      => (string) ($table->first($source, $s->field('label')) ?? ''),
                    'address'    => (string) ($table->first($source, $s->field('source_website')) ?? ''),
                    'category'   => $category,
                    'repository' => $categories[$category],
                ];
            }
        }

        $version = $s->hasField('revision_version') ? (string) ($own->first($revision, $s->field('revision_version')) ?? '') : '';

        return $rows === [] ? [] : ProjectSources::rows($rows, $version, $this->gitHubTags(...));
    }

    /** How long a repository's tags are kept, and a failed read (GitHub allows 60 unauthenticated reads an hour). */
    private const TAGS_KEEP  = 12 * HOUR_IN_SECONDS;
    private const TAGS_RETRY = 30 * MINUTE_IN_SECONDS;

    /** GitHub's limit for reads without a token — kept by the modeller's one transport (D-1713); short, the page waits for it. */
    private const TAGS_PER_DAY  = 1000;
    private const TAGS_TIMEOUT  = 2;

    /** @return list<string> the repository's tag names, read from GitHub at most every {@see TAGS_KEEP}; [] when it can not be reached */
    private function gitHubTags(string $owner, string $name): array
    {
        $key  = 'taxmod_mf_tags_' . md5(strtolower($owner . '/' . $name));
        $kept = get_transient($key);

        if (is_array($kept)) {
            return array_values(array_filter($kept, 'is_string'));
        }

        $transport = \Taxmod\WordPress\Http\WpHttpTransport::limited(
            static fn (string $why): \Throwable => new \RuntimeException($why),
            new \Taxmod\Core\Http\CallLimit('github', 0.0, self::TAGS_PER_DAY),
            static fn (string $why, mixed $limit): \Throwable => new \RuntimeException($why),
            timeout: self::TAGS_TIMEOUT,
        );

        try {
            $answer = $transport->send(new \Taxmod\Core\Http\HttpRequest('GET', 'https://api.github.com/repos/' . rawurlencode($owner) . '/' . rawurlencode($name) . '/tags?per_page=100', [
                'Accept'     => 'application/vnd.github+json',
                'User-Agent' => 'taxmod-manufacturing',
            ]));
            // 403 and 429 are GitHub's «too many» without a token: unreachable, like no answer.
            $list = $answer->status === 200 ? json_decode($answer->body, true) : null;
        } catch (\RuntimeException) {
            $list = null;
        }

        $tags = is_array($list) ? array_values(array_filter(array_map(static fn (mixed $t): mixed => is_array($t) ? ($t['name'] ?? null) : null, $list), 'is_string')) : [];

        set_transient($key, $tags, is_array($list) ? self::TAGS_KEEP : self::TAGS_RETRY);

        return $tags;
    }

    /** How long a fetched assembly plan is kept (it changes only with a new revision), and a failed fetch. */
    private const PLAN_KEEP  = 12 * HOUR_IN_SECONDS;
    private const PLAN_RETRY = 10 * MINUTE_IN_SECONDS;
    private const PLAN_LIMIT = 8 * MB_IN_BYTES;

    /**
     * Stefan 26.12.: whether the revision names an interactive assembly plan — read from its sources only, nothing fetched,
     * so the step appears at once; the frame's endpoint fetches the plan (the board photo there when that fails).
     */
    public function hasAssemblyPlan(int $revision): bool
    {
        return $this->assemblyPlanUrl($revision) !== '';
    }

    private function assemblyPlanUrl(int $revision): string
    {
        $urls = array_column(array_filter($this->revisionPlans([$revision])[$revision] ?? [], static fn (array $p): bool => $p['kind'] === RevisionPlans::ASSEMBLY), 'url');

        return (string) ($urls[0] ?? '');
    }

    /**
     * Stefan 26.12.: the revision's interactive assembly plan as its own document, the given parts marked; '' without a plan,
     * when it can not be fetched or is no InteractiveHtmlBom page.
     */
    public function assemblyPlanDocument(int $revision, string $designators): string
    {
        $file = $this->assemblyPlanFile($revision);
        $plan = $file === null ? false : file_get_contents($file);
        $js   = add_query_arg('ver', (string) TAXMOD_MANUFACTURING_VERSION, plugins_url('assets/assembly-plan.js', dirname(__DIR__, 2) . '/wp_tax_manufacturing.php'));

        return $plan === false ? '' : (AssemblyPlanFrame::document($plan, AssemblyPlanFrame::references($designators), $js) ?? '');
    }

    /**
     * The kept copy of the revision's plan page, fetched when missing or old; null without a plan. Kept as a file under
     * uploads/taxmod-cache like the modeller's snapshots, not as an option row (a plan is 0.3–3 MB). A failed fetch leaves an
     * empty file, so a step does not wait on it again for a while.
     */
    private function assemblyPlanFile(int $revision): ?string
    {
        $url = $this->assemblyPlanUrl($revision);
        $dir = $url === '' ? null : self::cacheDir();

        if ($dir === null) {
            return null;
        }

        $file = $dir . '/assembly-plan-' . md5($url) . '.html';
        $age  = is_file($file) ? time() - (int) filemtime($file) : PHP_INT_MAX;
        $size = is_file($file) ? (int) filesize($file) : 0;

        if ($age > ($size > 0 ? self::PLAN_KEEP : self::PLAN_RETRY)) {
            $answer = wp_safe_remote_get($url, ['timeout' => 8, 'limit_response_size' => self::PLAN_LIMIT]);
            $html   = ! is_wp_error($answer) && wp_remote_retrieve_response_code($answer) === 200 ? (string) wp_remote_retrieve_body($answer) : '';
            $html   = AssemblyPlanFrame::isPlan($html) ? $html : '';
            $size   = file_put_contents($file, $html) === false ? 0 : strlen($html);
        }

        return $size > 0 ? $file : null;
    }

    /** uploads/taxmod-cache, made once with the modeller's guards (no web access); null when it can not be written. */
    private static function cacheDir(): ?string
    {
        $base = wp_upload_dir(null, false);

        if (! empty($base['error']) || ! is_string($base['basedir'] ?? null) || $base['basedir'] === '') {
            return null;
        }

        $dir = rtrim($base['basedir'], '/') . '/taxmod-cache';

        if (! is_dir($dir) && ! wp_mkdir_p($dir)) {
            return null;
        }

        if (! is_file($dir . '/.htaccess')) {
            file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
            file_put_contents($dir . '/index.php', "<?php // Silence is golden.\n");
        }

        return is_writable($dir) ? $dir : null;
    }

    /** N19c with N10 (2.0, provisional): the stock's workplaces — places with the function «Arbeitsplatz». */
    public const WORKPLACES_FILTER = 'taxmod_stock_places_with_function';

    /** N19c: whether an order can name its workplace — the field is in the model and the stock knows workplaces. */
    public function canChooseWorkplace(): bool
    {
        return $this->structure()->hasField('order_workplace') && has_filter(self::WORKPLACES_FILTER);
    }

    /**
     * N19c: the workplaces to choose from, place → name; empty while none has the function.
     *
     * @return array<int, string>
     */
    public function workplaces(): array
    {
        $places = $this->canChooseWorkplace() ? apply_filters(self::WORKPLACES_FILTER, null, ['function' => 'workplace']) : [];
        $places = is_array($places) ? array_values(array_filter(array_map('intval', $places))) : [];

        return $places === [] ? [] : $this->labelsOf($places);
    }

    /** N19c: the workplace an order names, 0 for none. */
    public function workplaceOf(int $order): int
    {
        return $this->canChooseWorkplace() ? (int) ($this->table('order')->first($order, $this->structure()->field('order_workplace')) ?? 0) : 0;
    }

    /** N19c: names the order's workplace, 0 takes it off; one act. */
    public function setWorkplace(int $order, int $place): void
    {
        $this->modelWrite([['op' => 'set_values', 'record' => (string) $order, 'values' => [(string) $this->structure()->field('order_workplace') => $place > 0 ? (string) $place : '']]]);
    }

    /**
     * One stock service per request (review F1): its cache hangs on the object, so a new one per call never hits it. Like the
     * stock's own reader it is renewed once the request has written into the model since (`ModelDoor::writes()`, D-1644).
     */
    private function stock(): \TaxmodStock\WordPress\StockService
    {
        $writes = ModelDoor::writes();

        if (self::$stock === null || self::$stockReadAt !== $writes) {
            self::$stock       = new \TaxmodStock\WordPress\StockService();
            self::$stockReadAt = $writes;
        }

        return self::$stock;
    }

    /**
     * What lies in a box and every place in it, as the stock module counts it (D-1139) — thing → pieces. Empty without
     * the stock module.
     *
     * @return array<int, float>
     */
    public function presentIn(?int $box): array
    {
        $stock = \TaxmodStock\WordPress\StockService::class;

        if ($box === null || ! class_exists($stock) || ! method_exists($stock, 'presentIn')) {
            return [];
        }

        return array_map('floatval', $this->stock()->presentIn($box));
    }

    /**
     * What lies in each of these boxes, for a list of orders. One ledger and one place tree for all boxes, not one stock read
     * per order (CD-7): the stock module's own batch where it has one, else its ledger counted once per box.
     *
     * @param list<int> $boxes
     * @return array<int, array<int, float>> box → thing → pieces
     */
    public function presentInEach(array $boxes): array
    {
        $boxes = array_values(array_unique(array_filter($boxes)));
        $stock = \TaxmodStock\WordPress\StockService::class;

        if ($boxes === [] || ! class_exists($stock)) {
            return [];
        }

        $service = $this->stock();

        if (method_exists($service, 'presentInEach')) {
            return array_map(static fn (array $things): array => array_map('floatval', $things), (array) $service->presentInEach($boxes));
        }

        $bill = \TaxmodStock\Core\ProjectBill::class;

        if (! method_exists($service, 'ledger') || ! method_exists($service, 'locationTree') || ! class_exists($bill)) {
            return array_combine($boxes, array_map(fn (int $box): array => $this->presentIn($box), $boxes));
        }

        $ledger = $service->ledger();
        $tree   = $service->locationTree();
        $out    = [];

        foreach ($boxes as $box) {
            $out[$box] = array_map('floatval', $bill::present($ledger, $tree->withAllBelow($box)));
        }

        return $out;
    }

    /** D-1325: the project boxes with their project and contents, read by the stock module in one go (CD-7). */
    public const PROJECT_BOXES_FILTER = 'taxmod_stock_project_boxes';

    /**
     * D-1601: the boxes of other projects than this order's — taken from only by booking over, never reserved where they lie.
     *
     * @return list<int>
     */
    public function foreignBoxes(?int $box): array
    {
        return array_values(array_filter(array_keys($this->projectBoxes()), static fn (int $place): bool => $place !== $box));
    }

    /**
     * Every project box (D-1030, D-1325): its project, its name and how many pieces lie in it. The stock module answers;
     * without it the boxes come from the places in the model, without contents.
     *
     * @return array<int, array{project: int, label: string, pieces: ?float}> place → box
     */
    public function projectBoxes(): array
    {
        // Profiled 11.12. (order page «Bereitstellung», 4 s): asked once per material row through projectOfBox(); held for the
        // request until it writes into the model (D-1644).
        $writes = ModelDoor::writes();

        if (self::$boxes !== null && self::$boxes[0] === $writes) {
            return self::$boxes[1];
        }

        self::$boxes = [$writes, $this->projectBoxesNow()];

        return self::$boxes[1];
    }

    /** @return array<int, array{project: int, label: string, pieces: float|null}> */
    private function projectBoxesNow(bool $pieces = true): array
    {
        if (has_filter(self::PROJECT_BOXES_FILTER)) {
            $answer = apply_filters(self::PROJECT_BOXES_FILTER, null, $pieces ? [] : ['pieces' => false]);
            $out    = [];

            foreach (is_array($answer) ? $answer : [] as $place => $box) {
                if (is_array($box) && (int) ($box['project'] ?? 0) > 0) {
                    $out[(int) $place] = ['project' => (int) $box['project'], 'label' => (string) ($box['label'] ?? '#' . $place), 'pieces' => isset($box['pieces']) ? (float) $box['pieces'] : null];
                }
            }

            return $out;
        }

        $s = $this->structure();

        if (! $s->hasNode('location') || ! $s->hasField('location_project')) {
            return [];
        }

        $places = $this->table('location');
        $out    = [];

        foreach ($places->ids() as $id) {
            $project = (int) $places->first($id, $s->field('location_project'));

            if ($project > 0) {
                $out[$id] = ['project' => $project, 'label' => (string) ($places->first($id, $s->field('label')) ?? '#' . $id), 'pieces' => null];
            }
        }

        return $out;
    }

    /**
     * The places that belong to a project (D-1030 project boxes), for the box of an order.
     *
     * @return array<int, string> place id → label
     */
    public function boxesOf(int $project): array
    {
        $s = $this->structure();

        if (! $s->hasNode('location') || ! $s->hasField('location_project')) {
            return [];
        }

        $places = $this->table('location');
        $out    = [];

        foreach ($places->ids() as $id) {
            if ((int) $places->first($id, $s->field('location_project')) === $project) {
                $out[$id] = (string) ($places->first($id, $s->field('label')) ?? '#' . $id);
            }
        }

        return $out;
    }

    /**
     * The boxes of several projects in one read of the places (e2e 14.12., D-1766: «Neuer Auftrag» chooses the box).
     *
     * @param list<int> $projects
     * @return array<int, array<int, string>> project → box id → name
     */
    public function boxesOfProjects(array $projects): array
    {
        $s = $this->structure();

        if ($projects === [] || ! $s->hasNode('location') || ! $s->hasField('location_project')) {
            return [];
        }

        $wanted = array_flip($projects);
        $places = $this->table('location');
        $out    = [];

        foreach ($places->ids() as $id) {
            $project = (int) $places->first($id, $s->field('location_project'));

            if (isset($wanted[$project])) {
                $out[$project][$id] = (string) ($places->first($id, $s->field('label')) ?? '#' . $id);
            }
        }

        return $out;
    }

    /** @param 'order_staging'|'order_building'|'order_done'|'order_cancelled'|'reopen' $to */
    public function setStep(int $order, string $to, string $today, int $missing = 0, string $reason = ''): void
    {
        $built = $this->order($order);

        // E22 (e2e 11.12.): without a box nothing can be provided nor consumed at «Fertig» — «In Bau» waits for one.
        if ($to === 'order_building' && self::buildPlace($built) === null) {
            throw ManufacturingError::stockRefused(__('No container is assigned to the order: first choose a container in the header, then «In build».', 'taxmod-manufacturing'));
        }

        // D-1419: out of «Test» only once every completed board has passed or is scrapped.
        if ($to === 'order_done' && $built->step === 'order_test' && ! $built->testsSettled(array_column($this->testLots($order), 'state'))) {
            throw ManufacturingError::testsOpen($order);
        }

        $this->modelWrite($this->orderChanges()->setStep($built, $to, $today, $missing, $reason));
    }

    /**
     * D-1598: each revision that names variants — its variants in their order and the variant of each of its positions
     * (0 = always fitted). Two reads, the revisions and the positions (CD-7); empty before the model has the fields.
     *
     * @return array<int, array{variants: list<int>, positions: array<int, int>}>
     */
    public function revisionVariants(): array
    {
        // Nomenklatur 01.01.2027: variantNames() needs the places too — read once a request.
        return $this->revisionVariants ??= $this->readRevisionVariants();
    }

    /** @var array<int, array{variants: list<int>, positions: array<int, int>}>|null */
    private ?array $revisionVariants = null;

    /** @return array<int, array{variants: list<int>, positions: array<int, int>}> */
    private function readRevisionVariants(): array
    {
        $s = $this->structure();

        if (! $s->hasField('revision_variants') || ! $s->hasField('position_variant')) {
            return [];
        }

        $revisions = $this->table('board_revision');
        $fields    = [$s->field('revision_variants'), $s->field('revision_positions'), $s->field('position_variant')];
        // D-1644 S3: only the positions of the revisions that name variants — profiled 03.12. on an order page: all parts-list
        // positions (5 043 rows) for a handful of variant boards.
        $positions = $this->modelRecords(Variants::positionsToRead($revisions, $fields[0], $fields[1]));

        return Variants::ofRevisions($revisions, $positions, ...$fields);
    }

    /**
     * D-1598: the variant an assembly builds; 0 goes back to the revision's default. A variant of another revision is
     * refused (the model's field choice is not limited to the revision).
     *
     * @return 'saved'|'nothing'
     */
    public function setVariant(int $order, int $assembly, int $variant): string
    {
        $built = $this->order($order);
        $part  = $built->assembly($assembly) ?? throw ManufacturingError::assemblyNotOfOrder($assembly, $order);
        $named = $this->revisionVariants()[$part->revision]['variants'] ?? [];

        Variants::assertOffered($named, $variant);

        $changes = $this->orderChanges()->setVariant($built, $part, $variant, $named);

        if ($changes === []) {
            return 'nothing';
        }

        $this->modelWrite($changes);

        return 'saved';
    }

    /**
     * D-1598 + Stefan 01.01.2027 (card «Ja, so»): the names of these variants as «<Revision>-B<n>[.k] · <Kurzname>»
     * ({@see VariantName}) — B<n> is the variant's place at its revision, the version that revision's «Version», «.k» the
     * variant's correction where the model has that field. One read of the variant node, one of the revisions.
     *
     * @param list<int> $variants
     * @return array<int, string>
     */
    public function variantNames(array $variants): array
    {
        $s = $this->structure();

        if ($variants === [] || ! $s->hasNode('variant') || ! $s->hasField('variant_name')) {
            return [];
        }

        $table      = $this->table('variant');
        $correction = $s->hasField('variant_correction') ? $s->field('variant_correction') : 0;
        $place      = [];

        foreach ($this->revisionVariants() as $revision => $named) {
            foreach ($named['variants'] as $i => $variant) {
                $place[$variant] = [$revision, $i + 1];
            }
        }

        $versions = $this->versionsOf(array_values(array_unique(array_map(static fn (array $p): int => $p[0], array_intersect_key($place, array_flip($variants))))));
        $out      = [];

        foreach ($variants as $variant) {
            $label = (string) ($table->first($variant, $s->field('variant_name')) ?? '');

            if (! isset($place[$variant])) {
                $out[$variant] = $label !== '' ? $label : '#' . $variant;

                continue;
            }

            [$revision, $number] = $place[$variant];
            $out[$variant]       = VariantName::of($versions[$revision] ?? '', $number, $correction > 0 ? (int) ($table->first($variant, $correction) ?? 0) : 0, $label);
        }

        return $out;
    }

    /**
     * D-1618: the packaging lines of these revisions — material, quantity and the arts of order each is for; one read of
     * the lines and one of their quantities (CD-7). Empty before the model has the fields.
     *
     * @param list<int>|null $revisions null = every revision
     * @return array<int, list<array{id: int, thing: int, count: float, arts: list<int>}>> revision → lines, in their order
     */
    public function packingLines(?array $revisions = null): array
    {
        $s = $this->structure();

        if (! $s->hasField('revision_packing') || ! $s->hasField('packing_part') || ! $s->hasField('packing_count') || ! $s->hasNode('packing_position')) {
            return [];
        }

        $table = $this->table('board_revision');
        $of    = [];

        foreach ($revisions ?? $table->ids() as $revision) {
            $lines = array_values(array_filter(array_map('intval', $table->all((int) $revision, $s->field('revision_packing')))));

            if ($lines !== []) {
                $of[(int) $revision] = $lines;
            }
        }

        if ($of === []) {
            return [];
        }

        $lines   = $this->table('packing_position');
        $counts  = array_values(array_filter(array_map(static fn (int $line): int => (int) $lines->first($line, $s->field('packing_count')), array_merge(...array_values($of)))));
        $amounts = $counts !== [] && $s->hasField('unit_amount') ? $this->modelRecords($counts) : null;
        $out     = [];

        foreach ($of as $revision => $ids) {
            foreach ($ids as $line) {
                $amount = (int) $lines->first($line, $s->field('packing_count'));
                $count  = $amount > 0 && $amounts !== null ? (float) DecimalText::typed((string) $amounts->first($amount, $s->field('unit_amount'))) : 0.0;

                $out[$revision][] = [
                    'id'    => $line,
                    'thing' => (int) $lines->first($line, $s->field('packing_part')),
                    // A line without a quantity counts one, as a parts list line does.
                    'count' => $count > 0 ? $count : 1.0,
                    'arts'  => $s->hasField('packing_art') ? array_values(array_filter(array_map('intval', $lines->all($line, $s->field('packing_art'))))) : [],
                ];
            }
        }

        return $out;
    }

    /**
     * D-1618: revision → packaging line → the arts it is for, as the orders need it to leave out the lines of another art.
     *
     * @return array<int, array<int, list<int>>>
     */
    private function revisionPackingArts(): array
    {
        return array_map(static fn (array $lines): array => array_column($lines, 'arts', 'id'), $this->packingLines());
    }

    /**
     * Stage 1.4, Frage 6: how each position is fitted — its own field «Bestückart» where the model has it and it is set, else
     * the preset from the material's name and its nodes (SMD → reflow, else by hand). Read once per request.
     *
     * @param list<int>      $positions
     * @param array<int, int> $things position → its material
     * @return array<int, string> position → 'hand'|'reflow'
     */
    public function fittingMethodsOf(array $positions, array $things): array
    {
        $s      = $this->structure();
        $stored = [];

        if ($positions !== [] && $s->hasField('position_method')) {
            $table = $this->table('bom_position');

            foreach ($positions as $position) {
                $value = (string) ($table->first($position, $s->field('position_method')) ?? '');
                $stored[$position] = match (true) {
                    $s->hasValue('method_reflow') && $value === (string) $s->value('method_reflow') => FittingMethod::REFLOW,
                    $s->hasValue('method_hand') && $value === (string) $s->value('method_hand')     => FittingMethod::HAND,
                    $s->hasValue('method_none') && $value === (string) $s->value('method_none')     => FittingMethod::NONE,
                    default                                                                         => '',
                };
            }
        }

        $words = $this->materialWords(array_values(array_unique(array_filter($things))));
        $out   = [];

        foreach ($positions as $position) {
            $out[$position] = FittingMethod::of($stored[$position] ?? '', $words[$things[$position] ?? 0] ?? []);
        }

        return $out;
    }

    /** @var array<string, array<int, list<string>>> */
    private static array $words = [];

    /**
     * A material's name with the names of its node and every node above it, for {@see FittingMethod::preset()}.
     *
     * @param list<int> $things
     * @return array<int, list<string>>
     */
    private function materialWords(array $things): array
    {
        if ($things === [] || ! method_exists(ModelDoor::class, 'roles')) {
            return [];
        }

        $key = ModelDoor::writes() . ':' . implode(',', $things);

        if (isset(self::$words[$key])) {
            return self::$words[$key];
        }

        $door   = ModelDoor::shared();
        $names  = [];
        $parent = [];
        $roots  = class_exists(\TaxmodStock\WordPress\StockService::class) && method_exists(\TaxmodStock\WordPress\StockService::class, 'materialRoots')
            ? $this->stock()->materialRoots() : array_filter([(int) (ModelDoor::roles()->find('nodes', 'material_root') ?? 0)]);

        foreach ($roots as $root) {
            foreach ($door->tree((int) $root) as $at => $row) {
                $parent[(int) $at] = (int) $row['parent'];
                $names[(int) $at]  = (string) $row['name'];
            }
        }

        $nodes  = $door->nodesOf($things);
        $labels = $this->labelsOf($things);
        $out    = [];

        foreach ($things as $thing) {
            $words = [(string) ($labels[$thing] ?? '')];

            for ($at = (int) ($nodes[$thing] ?? 0), $i = 0; $at > 0 && $i < 32; $at = $parent[$at] ?? 0, $i++) {
                $words[] = $names[$at] ?? '';
            }

            $out[$thing] = array_values(array_filter($words));
        }

        return self::$words[$key] = $out;
    }

    /** @return list<int> the positions of a revision's parts list, in their order */
    public function positionsOf(int $revision): array
    {
        return array_map('intval', $this->table('board_revision')->all($revision, $this->structure()->field('revision_positions')));
    }

    /**
     * The positions of these revisions: the part, how many, the reference designators and «Best.» (D-954) — one read of the
     * positions node.
     *
     * @param list<int> $revisions
     * @return array<int, list<array{id: int, thing: int, count: float, fitting: string, ref: string}>> revision → positions
     */
    public function partsLists(array $revisions): array
    {
        $s         = $this->structure();
        // R8 load time (G7, Slot 4 26.12.): these revisions and their positions only — every write of «Zurück in Bau» or
        // «Bestücken» asks again, and whole that read every parts list of every board each time.
        $held      = $this->recordsAt('board_revision', $revisions);
        $listed    = [];

        foreach ($revisions as $revision) {
            $listed[$revision] = array_map('intval', $held->all($revision, $s->field('revision_positions')));
        }

        $positions = $this->recordsAt('bom_position', array_merge(...array_values($listed) ?: [[]]));
        $fitting   = static fn (?string $value): string => match (true) {
            $value !== null && $s->hasValue('fitting_optional') && (string) $s->value('fitting_optional') === $value => 'optional',
            $value !== null && $s->hasValue('fitting_no') && (string) $s->value('fitting_no') === $value              => 'no',
            // «extern»: needed by whoever uses the board (the Arduino under a shield), but not part of the build (D-1323).
            $value !== null && $s->hasValue('fitting_external') && (string) $s->value('fitting_external') === $value  => 'no',
            default                                                                                                     => '',
        };
        $out    = [];
        $all    = array_merge(...array_map(static fn (int $r): array => $listed[$r], $revisions) ?: [[]]);
        $partOf = [];

        foreach ($all as $position) {
            $partOf[$position] = (int) $positions->first($position, $s->field('position_part'));
        }

        $demands = $this->demandsOf($all);
        $alternatives = $this->alternativesOf($positions, $all);
        $counts  = $this->positionCounts($positions, $all);

        // D-1566: a part that already has the position's pins is a cut strip; it counts in pieces.
        $parts    = array_values(array_unique(array_filter($partOf)));
        $partPins = $this->partPins($parts);
        $rawPins  = $this->piecePins($all);
        $poles    = Demand::withoutCutStrips($rawPins, $partOf, $partPins);
        // Live 06.12. (Auftrag 131636): a strip kept in whole strips is needed in whole strips, not in pins.
        [$stripLoss, $inPins] = $poles === [] ? [[], []] : $this->stripStock($parts);
        $partRows = $poles === [] ? [] : $this->partRows($parts);
        // The piece has the rows of its strip; cut only along its length (D-1596).
        $perStrip = Demand::piecesPerStrip($poles, array_map(static fn (int $part): int => $partRows[$part] ?? 1, array_intersect_key($partOf, $poles)), $partOf, $partPins, $partRows, $inPins, $stripLoss);
        // Stefan 02.01.2027: the pieces of one strip share its strips per revision (J2 2×10 + J3 2×5 from one 2×40), not a
        // whole strip per position.
        $shared   = [];
        $leaders  = [];

        foreach ($revisions as $revision) {
            $cuts = [];

            foreach ($listed[$revision] as $position) {
                if (($perStrip[$position] ?? 0.0) > 0.0) {
                    $cuts[$position] = ['part' => $partOf[$position], 'pins' => $poles[$position], 'rows' => $partRows[$partOf[$position]] ?? 1, 'count' => $counts[$position] ?? 1.0];
                }
            }

            $plan     = StripCuts::shared($cuts, $partPins, $partRows, $stripLoss);
            $shared  += $plan['strips'];
            $leaders += $plan['leader'];
        }

        // Stefan 02.01.2027 «warum das immer wieder passiert»: a breakaway strip without «Polzahl» at the position is pointed out.
        $wholeRows = $poles === [] ? $this->partRows($parts) : $partRows;

        foreach ($revisions as $revision) {
            foreach ($listed[$revision] as $position) {
                $piece            = $poles[$position] ?? 0;
                $strips           = $perStrip[$position] ?? 0.0;
                $out[$revision][] = [
                    'id'      => $position,
                    'thing'   => (int) $positions->first($position, $s->field('position_part')),
                    // D-1398: a line with «Polzahl» counts pieces of a strip counted in pins; the need is in pins. A strip kept in
                    // whole strips is needed in whole strips (Auftrag 131636).
                    'count'   => $strips > 0.0 ? ($shared[$position] ?? ceil(($counts[$position] ?? 1.0) / $strips - 1e-9)) : ($counts[$position] ?? 1.0) * ($piece > 0 ? $piece : 1),
                    'piece'   => $strips > 0.0 ? 0 : $piece,
                    // The pins of one piece cut from a whole strip, for the screen only («· 12-polig», «J2 2×10»).
                    'cut'     => $strips > 0.0 ? $piece : 0,
                    'cut_rows' => $strips > 0.0 ? ($partRows[$partOf[$position]] ?? 1) : 0,
                    // Prüftor 02.01.2027: cut from the strip of this position (it holds the whole strips), and the strips it
                    // takes on its own where that position is left out ({@see StripCuts::forBuild()}).
                    'cut_in'  => $leaders[$position] ?? 0,
                    'cut_alone' => $strips > 0.0 ? ceil(($counts[$position] ?? 1.0) / $strips - 1e-9) : 0.0,
                    'whole_strip' => isset($wholeRows[$partOf[$position]]) && StripCuts::wholeStripHint($partPins[$partOf[$position]] ?? 0, $wholeRows[$partOf[$position]], $rawPins[$position] ?? 0),
                    // Stefan 06.12.: the solder joints of the line — its pins, else the part's «Polzahl», else 2 per piece.
                    'joints'  => Demand::joints($counts[$position] ?? 1.0, $piece, $partPins[$partOf[$position]] ?? 0),
                    // Stage 1.4, Frage 6: «Bestückart: nicht bestücken» is «Best.: nein».
                    'fitting' => $s->hasField('position_method') && $s->hasValue('method_none') && (string) $positions->first($position, $s->field('position_method')) === (string) $s->value('method_none')
                        ? 'no' : ($s->hasField('position_fitting') ? $fitting($positions->first($position, $s->field('position_fitting'))) : ''),
                    'ref'     => $s->hasField('position_ref') ? implode(', ', $positions->all($position, $s->field('position_ref'))) : '',
                    // D-1642: what the position demands of its material's key values; none = the guide material itself.
                    'demands' => $demands[$position] ?? [],
                    // D-1737: other materials the position allows; the guide material stays its default.
                    'alternatives' => $alternatives[$position] ?? [],
                ];
            }
        }

        // D-1618: the packaging follows the parts list and is handled like any of its positions — no rule of its own.
        foreach ($this->packingLines($revisions) as $revision => $lines) {
            foreach ($lines as $line) {
                $out[$revision][] = ['id' => $line['id'], 'thing' => $line['thing'], 'count' => $line['count'], 'piece' => 0, 'joints' => 0, 'fitting' => '', 'ref' => ''];
            }
        }

        $loss = $this->cutLoss(array_values(array_unique(array_merge(...array_map(static fn (array $l): array => array_column($l, 'thing'), array_values($out)) ?: [[]]))));

        return $loss === [] ? $out : array_map(static fn (array $list): array => Demand::withCutLoss($list, $loss), $out);
    }

    /**
     * D-1737: the alternatives each of these positions allows, from the positions already read; none while the model has no
     * such field.
     *
     * @param list<int> $positions
     * @return array<int, list<int>> position → materials
     */
    private function alternativesOf(Table $table, array $positions): array
    {
        if (! $this->structure()->hasField('position_alternatives')) {
            return [];
        }

        $field = $this->structure()->field('position_alternatives');
        $out   = [];

        foreach ($positions as $position) {
            $also = array_values(array_filter(array_map('intval', $table->all($position, $field))));

            if ($also !== []) {
                $out[$position] = $also;
            }
        }

        return $out;
    }

    /**
     * D-1642: the demands of these positions — one read of the positions' demand parts (CD-7); none while the model has no demands.
     *
     * @param list<int> $positions
     * @return array<int, list<array{field: int, rule: string, value: ?string}>> position → demands
     */
    private function demandsOf(array $positions): array
    {
        $s = $this->structure();

        if ($positions === [] || ! $s->hasNode('demand') || ! $s->hasField('position_demands') || ! $s->hasField('demand_field') || ! $s->hasField('demand_rule')) {
            return [];
        }

        $table   = $this->table('bom_position');
        $demand  = $this->table('demand');
        $out     = [];

        foreach ($positions as $position) {
            foreach ($table->all($position, $s->field('position_demands')) as $part) {
                $field = (int) $demand->first((int) $part, $s->field('demand_field'));
                $rule  = (string) $demand->first((int) $part, $s->field('demand_rule'));
                $value = $s->hasField('demand_value') ? $demand->first((int) $part, $s->field('demand_value')) : null;

                if ($field > 0) {
                    $out[$position][] = ['field' => $field, 'rule' => $rule === '' ? 'equal' : $rule, 'value' => $value === null || trim($value) === '' ? null : $value];
                }
            }
        }

        return $out;
    }

    /**
     * D-1566: the pins of each part itself — its «Polzahl», a unit value, read with the parts and their amounts in two reads (CD-7).
     *
     * @param list<int> $parts
     * @return array<int, int> part → pins, only where set
     */
    private function partPins(array $parts): array
    {
        $s = $this->structure();

        if ($parts === [] || ! $s->hasField('part_poles') || ! $s->hasField('unit_amount')) {
            return [];
        }

        $table  = $this->modelRecords($parts);
        $values = [];

        foreach ($parts as $part) {
            $value = (int) $table->first($part, $s->field('part_poles'));

            if ($value > 0) {
                $values[$part] = $value;
            }
        }

        $amounts = $values === [] ? null : $this->modelRecords(array_values(array_unique($values)));
        $out     = [];

        foreach ($values as $part => $value) {
            $pins = (int) round((float) DecimalText::typed((string) $amounts?->first($value, $s->field('unit_amount'))));

            if ($pins > 0) {
                $out[$part] = $pins;
            }
        }

        return $out;
    }

    /**
     * D-1724: the rows of each strip («Reihen», a unit value), read like {@see partPins()} (CD-7); one where none is set.
     *
     * @param list<int> $parts
     * @return array<int, int> part → rows, only where set
     */
    private function partRows(array $parts): array
    {
        $s = $this->structure();

        if ($parts === [] || ! $s->hasField('part_rows') || ! $s->hasField('unit_amount')) {
            return [];
        }

        $table  = $this->modelRecords($parts);
        $values = [];

        foreach ($parts as $part) {
            $value = (int) $table->first($part, $s->field('part_rows'));

            if ($value > 0) {
                $values[$part] = $value;
            }
        }

        $amounts = $values === [] ? null : $this->modelRecords(array_values(array_unique($values)));
        $out     = [];

        foreach ($values as $part => $value) {
            $rows = (int) round((float) DecimalText::typed((string) $amounts?->first($value, $s->field('unit_amount'))));

            if ($rows > 0) {
                $out[$part] = $rows;
            }
        }

        return $out;
    }

    /**
     * D-1393/D-1398: the pins of one piece at these BOM lines — «Polzahl» is a unit value, read in one go (CD-7).
     *
     * @param list<int> $positions
     * @return array<int, int> position → pins per piece, only where set
     */
    private function piecePins(array $positions): array
    {
        $s = $this->structure();

        if ($positions === [] || ! $s->hasField('position_poles') || ! $s->hasField('unit_amount')) {
            return [];
        }

        $table  = $this->table('bom_position');
        $values = [];

        foreach ($positions as $position) {
            $value = (int) $table->first($position, $s->field('position_poles'));

            if ($value > 0) {
                $values[$position] = $value;
            }
        }

        if ($values === []) {
            return [];
        }

        $amounts = $this->modelRecords(array_values(array_unique($values)));
        $out     = [];

        foreach ($values as $position => $value) {
            $pins = (int) round((float) DecimalText::typed((string) $amounts->first($value, $s->field('unit_amount'))));

            if ($pins > 0) {
                $out[$position] = $pins;
            }
        }

        return $out;
    }

    /**
     * Pins lost per cut (D-1178) and whether the stock counts in pins — a pack («Packungsinhalt») named at the Lager record, the
     * «Leiste = Packung» of D-1178 — from the stock records of these materials, one read of that node (CD-7).
     *
     * @param list<int> $things
     * @return array{0: array<int, int>, 1: array<int, bool>} thing → pins lost per cut; thing → counted in pins
     */
    private function stripStock(array $things): array
    {
        $s = $this->structure();

        if ($things === [] || ! $s->hasNode('lager') || ! $s->hasField('lager_thing')) {
            return [$this->stockCutLosses($things) ?? [], []];
        }

        $wanted = array_flip($things);
        $table  = $this->modelRecords($this->modelReferrers($things, $s->field('lager_thing')));
        $loss   = [];
        $pins   = [];

        foreach ($table->ids() as $id) {
            $thing = (int) $table->first($id, $s->field('lager_thing'));

            if (! isset($wanted[$thing])) {
                continue;
            }

            $per = $s->hasField('lager_cut_loss') ? (int) $table->first($id, $s->field('lager_cut_loss')) : 0;

            if ($per > 0) {
                $loss[$thing] = $per;
            }

            // ⚠️ *INFERRED: without the field every strip counts in pins, as before.*
            if (! $s->hasField('lager_pack_content') || (int) $table->first($id, $s->field('lager_pack_content')) > 0) {
                $pins[$thing] = true;
            }
        }

        return [$this->stockCutLosses($things) ?? $loss, $pins];
    }

    /**
     * Stefan 20.12.: the pieces lost per cut as the stock reckons them (the group's «Verlust je Schnitt» wins over the Lager
     * record) — only above nothing; null from a stock without that answer, and the caller keeps its own read.
     *
     * @param list<int> $things
     * @return array<int, int>|null
     */
    private function stockCutLosses(array $things): ?array
    {
        if ($things === [] || ! has_filter(self::CUT_LOSSES_FILTER)) {
            return null;
        }

        $answer = apply_filters(self::CUT_LOSSES_FILTER, null, ['things' => $things]);

        if (! is_array($answer)) {
            return null;
        }

        $out = [];

        foreach ($answer as $thing => $per) {
            if ((int) $per > 0) {
                $out[(int) $thing] = (int) $per;
            }
        }

        return $out;
    }

    /**
     * Pins lost per cut (D-1178), from the stock records of these materials — one read of that node.
     *
     * @param list<int> $things
     * @return array<int, int> thing → pins, only above nothing
     */
    private function cutLoss(array $things): array
    {
        $s = $this->structure();

        $stock = $this->stockCutLosses($things);

        if ($stock !== null) {
            return $stock;
        }

        if ($things === [] || ! $s->hasNode('lager') || ! $s->hasField('lager_thing') || ! $s->hasField('lager_cut_loss')) {
            return [];
        }

        // Review F3: only the stock records of these materials, not the whole stock node (D-1195).
        $wanted = array_flip($things);
        $table  = $this->modelRecords($this->modelReferrers($things, $s->field('lager_thing')));
        $out    = [];

        foreach ($table->ids() as $id) {
            $thing = (int) $table->first($id, $s->field('lager_thing'));
            $per   = (int) $table->first($id, $s->field('lager_cut_loss'));

            if ($per > 0 && isset($wanted[$thing])) {
                $out[$thing] = $per;
            }
        }

        return $out;
    }

    /**
     * @param list<int> $records
     * @return array<int, string> record id → its label
     */
    /**
     * The board each revision belongs to: the bare board is stocked as the board record, not as its revision (D-1322).
     *
     * @param list<int> $revisions
     * @return array<int, int> revision → board
     */
    public function boardsOfRevisions(array $revisions): array
    {
        $field  = $this->structure()->field('board_revisions');
        $boards = $this->modelRecords($this->modelReferrers($revisions, $field));
        $want   = array_flip($revisions);
        $out    = [];

        foreach ($boards->ids() as $board) {
            foreach ($boards->all($board, $field) as $revision) {
                if (isset($want[(int) $revision])) {
                    $out[(int) $revision] = $board;
                }
            }
        }

        return $out;
    }

    /** Stefan 01.12. «Projektverwaltung im Logistik-Modul»: the project a board plan belongs to, 0 when none names it. */
    public function projectOfBoard(int $board): int
    {
        return $board > 0 ? (int) ($this->modelReferrers([$board], $this->structure()->field('project_boards'))[0] ?? 0) : 0;
    }

    /**
     * D-1373: every revision of the board a revision belongs to, for changing it while the order is «Angelegt».
     *
     * @return array<int, string> revision id → label
     */
    public function siblingRevisions(int $revision): array
    {
        $board = $this->boardsOfRevisions([$revision])[$revision] ?? 0;

        if ($board === 0) {
            return [];
        }

        $ids = array_map('intval', $this->table('board')->all($board, $this->structure()->field('board_revisions')));

        return $ids === [] ? [] : $this->labelsOf($ids);
    }

    /**
     * Stefan 21.11. 10:34: the plans an order may build — every revision of every board of its project, one row per board for
     * the standard chooser (D-1488); the tables are read once, the labels in one read (CD-7).
     *
     * @return list<array{depth: int, name: string, records: array<int, string>}>
     */
    public function planTree(int $project): array
    {
        $s       = $this->structure();
        $boardT  = $this->table('board');
        $boards  = array_map('intval', $this->table('project')->all($project, $s->field('project_boards')));
        $revs    = [];

        foreach ($boards as $board) {
            $revs[$board] = array_map('intval', $boardT->all($board, $s->field('board_revisions')));
        }

        $labels = $this->labelsOf([...$boards, ...array_merge([], ...array_values($revs))]);
        $rows   = [];

        foreach ($revs as $board => $ids) {
            $records = [];

            foreach ($ids as $rev) {
                $records[$rev] = ($labels[$board] ?? '') . ' · ' . ($labels[$rev] ?? '#' . $rev);
            }

            $rows[] = ['depth' => 0, 'name' => $labels[$board] ?? '#' . $board, 'records' => $records];
        }

        return $rows;
    }

    /**
     * Stefan 21.11. 10:34: the order builds these plans (see {@see OrderChanges::setBoards()}). Stefan 26.12.2026: an order holding
     * reservations may change them too; what no longer fits is given free afterwards ({@see releaseUnfitting()}), named on the page.
     *
     * @param list<int> $revisions
     */
    public function setBoards(int $order, array $revisions): void
    {
        $built = $this->order($order);
        $have  = array_map(static fn (Assembly $a): int => $a->revision, $built->assemblies);

        if (array_diff($have, $revisions) === [] && array_diff($revisions, $have) === []) {
            return;
        }

        $this->modelWrite($this->orderChanges()->setBoards($built, $revisions, $this->boardsOfRevisions(array_values(array_unique([...$have, ...$revisions])))));
    }

    /** D-1300: count in any step before the order is closed, revision while it is «Angelegt» (D-1373). */
    public function setHead(int $order, string $count, ?int $revision, ?string $due = null): void
    {
        $this->modelWrite($this->orderChanges()->setHead($this->order($order), $count, $revision, $due));
    }

    public const RELEASE_FILTER = 'taxmod_stock_release';

    /**
     * D-1300 and Stefan 26.12.2026 (D-1837, card «Behalten, Abgleich jetzt vor 1.0»): after a change of the order — count, variant,
     * options, revision, build plan — the reservations it no longer fits are given free in one Storno, never silently: the
     * lines given free come back so the page names them. What was moved into the box stays until «Box leer räumen».
     *
     * @param array<int, list<array<string, mixed>>> $lists revision → positions, with what is assigned to them
     * @return list<array{thing: int, quantity: float}> the lines given free
     */
    public function releaseUnfitting(BuildOrder $order, array $lists): array
    {
        if (! has_filter(self::RESERVATIONS_FILTER) || ! has_filter(self::RELEASE_FILTER)) {
            return [];
        }

        $lines = [];

        foreach ($this->reservationRows($order->id) as $row) {
            $lines[$row['line']] = ['line' => $row['line'], 'thing' => $row['thing'], 'quantity' => $row['quantity'], 'position' => $row['position']];
        }

        if ($lines === []) {
            return [];
        }

        $box     = $this->presentIn($order->box);
        $release = Demand::unfittingReservations(Demand::of($order->assemblies, $lists, $order->count, $box), $box, array_values($lines));

        if ($release === []) {
            return [];
        }

        $done = apply_filters(self::RELEASE_FILTER, null, ['subject' => $order->id, 'lines' => $release]);
        $this->reservationLines = [];

        if (is_wp_error($done)) {
            throw ManufacturingError::stockRefused($done->get_error_message());
        }

        return array_map(static fn (int $line): array => ['thing' => $lines[$line]['thing'], 'quantity' => $lines[$line]['quantity']], $release);
    }

    /**
     * Stefan 05.12.2026: «Abbrechen» gives way to «Löschen». An order is deleted only out of «Planung» or «Bereitstellung» (or
     * an old «Abgebrochen»); from «Bau» on it goes back to «Bereitstellung» first — one rule instead of one per step.
     */
    public const DELETABLE = ['order_planned', 'order_staging', 'order_cancelled'];

    /**
     * Stefan 05.12.2026: deletes the order — its reservations are cancelled (Storno, D-1701), what was moved into the box stays
     * there (D-1384), the order goes with its own parts. Refused while a booking of its own stands (cancel it first) and, by the
     * modeller, while another record refers to it. The change number brings the order back, without its reservations (D-1611).
     *
     * Stefan 27.12.2026: with `$clear` (setting «Return the container on delete», off by default) the order's open picks are
     * cancelled first, in their own act, so their parts go back to the places they came from; other goods in the box stay.
     *
     * @return int|null the change number, null with a modeller without acts
     */
    public function delete(int $order, bool $clear = false): ?int
    {
        $built = $this->order($order);

        if (! in_array($built->step, self::DELETABLE, true)) {
            throw ManufacturingError::notDeletable($order);
        }

        if (array_filter($this->bookingsOf($order), static fn (array $b): bool => ! $b['cancelled']) !== []) {
            throw ManufacturingError::bookingsLeft($order);
        }

        if ($clear) {
            $open = $this->openPicks($order);

            if ($open !== []) {
                $this->cancelPicks($order, array_column($open, 'deal'));
            }
        }

        // e2e 05.12.: a reservation is a booking, its way back is the Storno (D-1701) — an act holding it cannot be undone. So
        // the reservations are cancelled first, on their own; the act of the deletion holds the order alone and takes it back.
        if ($this->canRelease()) {
            $this->release($order, null);
        }

        $remove = function () use ($order): void {
            $this->modelWrite([['op' => 'remove_record', 'record' => (string) $order]]);
        };

        if (! method_exists(\Taxmod\WordPress\ModelDoor::class, 'inAct')) {
            $remove();

            return null;
        }

        $act = \Taxmod\WordPress\ModelDoor::inAct($remove)['act'] ?? null;

        return $act === null ? null : (int) $act;
    }

    /** D-1373: one step back, until the first fitted board. */
    public function stepBack(int $order): void
    {
        $this->modelWrite($this->orderChanges()->stepBack($this->order($order)));
    }

    /** @return array<int, string> newest revision id => «board · revision», one per board of the project (D-1300) */
    public function boardsOf(int $project): array
    {
        return $this->boardsOfProjects([$project])[$project] ?? [];
    }

    /**
     * Boards of several projects with one read of their labels (CD-7).
     *
     * @param list<int> $projects
     * @return array<int, array<int, string>> project id => (newest revision id => «board · revision»)
     */
    public function boardsOfProjects(array $projects): array
    {
        $changes  = $this->orderChanges();
        $projectT = $this->table('project');
        $boardT   = $this->table('board');
        $newest   = [];
        $ids      = [];

        foreach ($projects as $project) {
            $newest[$project] = $changes->newestRevisions($project, $projectT, $boardT);
            array_push($ids, ...array_keys($newest[$project]), ...array_values($newest[$project]));
        }

        $labels = $ids === [] ? [] : $this->labelsOf($ids);
        $out    = [];

        foreach ($newest as $project => $pairs) {
            foreach ($pairs as $board => $revision) {
                $out[$project][$revision] = $labels[$board] . ' · ' . $labels[$revision];
            }
        }

        return $out;
    }

    /**
     * Stefan 06.12.: the project's posts and links (GitHub …) for the jump from an order and from the project's page — the
     * fields «Beiträge» and «Links» of the project, their media records read in one go (CD-7).
     *
     * @param list<int> $projects
     * @return array<int, list<array{kind: string, label: string, url: string, post: int}>> project → its links, posts first
     */
    public function projectLinks(array $projects): array
    {
        $s      = $this->structure();
        $fields = array_filter([ProjectLinks::POST => 'project_posts', ProjectLinks::LINK => 'project_links'], $s->hasField(...));

        if ($projects === [] || $fields === [] || ! $s->hasField('medium_address')) {
            return [];
        }

        $projT = $this->modelRecords(array_values(array_unique($projects)));
        $items = [];
        $ids   = [];

        foreach ($projects as $project) {
            foreach ($fields as $kind => $key) {
                foreach (array_map('intval', $projT->all($project, $s->field($key))) as $record) {
                    $items[$project][] = [$kind, $record];
                    $ids[]             = $record;
                }
            }
        }

        $mediaT = $this->modelRecords(array_values(array_unique($ids)));
        $label  = $s->hasField('medium_label') ? $s->field('medium_label') : 0;
        $media  = [];

        foreach (array_unique($ids) as $record) {
            $media[$record] = ['url' => (string) ($mediaT->first($record, $s->field('medium_address')) ?? ''), 'label' => $label > 0 ? (string) ($mediaT->first($record, $label) ?? '') : ''];
        }

        $out = [];

        foreach ($items as $project => $list) {
            $out[$project] = ProjectLinks::of($list, $media, home_url());
        }

        return $out;
    }

    /**
     * Stefan 02.01.2027 (overview «Entwicklung & Fertigung»): the projects and revisions the signed-in person opened last, newest
     * first — from the modeller's ring of opened records, kept to the nodes of projects and revisions (and their sub-nodes).
     *
     * @return list<array{record: int, kind: 'project'|'revision', at: int}>
     */
    public function recentlyOpenedPlans(int $limit): array
    {
        $ring = ModelDoor::recentlyOpened();

        if ($ring === [] || $limit <= 0) {
            return [];
        }

        $s     = $this->structure();
        $kinds = [];

        foreach (['project' => 'project', 'board_revision' => 'revision'] as $node => $kind) {
            foreach (array_keys($this->modelTree($s->node($node))) as $each) {
                $kinds[(int) $each] = $kind;
            }
        }

        $nodes = $this->modelNodesOf(array_column($ring, 'record'));
        $out   = [];

        foreach ($ring as $entry) {
            $kind = $kinds[$nodes[$entry['record']] ?? 0] ?? null;

            if ($kind !== null && count($out) < $limit) {
                $out[] = ['record' => $entry['record'], 'kind' => $kind, 'at' => $entry['at']];
            }
        }

        return $out;
    }

    /**
     * Stefan 02.01.2027: when each order was last changed — the order, its assemblies or a fitting of them —, in one query.
     *
     * @param list<BuildOrder> $orders
     * @return array<int, string> order → «Y-m-d H:i:s»; an order the changelog does not name is absent
     */
    public function lastChangedOf(array $orders): array
    {
        $owner = [];

        foreach ($orders as $order) {
            $owner[$order->id] = $order->id;

            foreach ($order->assemblies as $assembly) {
                $owner[$assembly->id] = $order->id;

                foreach ($assembly->fitted as $fit) {
                    $owner[(int) $fit['part']] = $order->id;
                }
            }
        }

        // A new assembly not stored yet carries a negative id ({@see BuildOrder::withRevisions()}); the changelog knows none.
        $records = array_values(array_filter(array_keys($owner), static fn (int $id): bool => $id > 0));
        $out     = [];

        foreach ($records === [] ? [] : ModelDoor::lastChanged($records) as $record => $at) {
            $order = $owner[$record];

            if (! isset($out[$order]) || strcmp($at, $out[$order]) > 0) {
                $out[$order] = $at;
            }
        }

        return $out;
    }

    /**
     * Stefan 02.01.2027: each record's first picture as an address (picture cards); a revision without one shows its project's.
     *
     * @param list<int> $records
     * @return array<int, string>
     */
    public function picturesOf(array $records): array
    {
        $records = array_values(array_unique(array_filter($records)));

        return $records === [] ? [] : $this->ask(static fn (ModelDoor $door): array => $door->picturesOf($records));
    }

    public function labelsOf(array $records): array
    {
        $table = $this->modelRecords(array_values(array_unique($records)));
        $field = $this->structure()->field('label');
        $out   = [];

        foreach ($records as $id) {
            $out[$id] = (string) ($table->first($id, $field) ?? '#' . $id);
        }

        return $out;
    }

    /**
     * The field «Version» of these revisions ({@see RevisionName}), in one read; '' where the model has no such field or none is set.
     *
     * @param list<int> $records
     * @return array<int, string>
     */
    public function versionsOf(array $records): array
    {
        $s = $this->structure();

        if ($records === [] || ! $s->hasField('revision_version')) {
            return [];
        }

        $table = $this->modelRecords(array_values(array_unique($records)));
        $field = $s->field('revision_version');
        $out   = [];

        foreach ($records as $id) {
            $out[$id] = trim((string) ($table->first($id, $field) ?? ''));
        }

        return $out;
    }

    /**
     * Stefan 26.11. «A»: the revisions of every plan of the given projects, for the column «Revisionen» and the list under
     * Fertigung › «Revisionen». The tables are read once, the labels in one read (CD-7).
     *
     * @param list<int> $projects
     * @return array<int, list<array{board: int, board_label: string, revision: int, revision_label: string, version: string, name: string}>> project → revisions in plan order, `name` as {@see RevisionName}
     */
    public function revisionsOfProjects(array $projects): array
    {
        $s      = $this->structure();
        $projT  = $this->table('project');
        $boardT = $this->table('board');
        $plans  = [];
        $ids    = [];

        foreach ($projects as $project) {
            foreach (array_map('intval', $projT->all($project, $s->field('project_boards'))) as $board) {
                $revisions               = array_map('intval', $boardT->all($board, $s->field('board_revisions')));
                $plans[$project][$board] = $revisions;
                array_push($ids, $board, ...$revisions);
            }
        }

        $labels   = $ids === [] ? [] : $this->labelsOf($ids);
        $versions = $ids === [] ? [] : $this->versionsOf($ids);
        $out      = [];

        foreach ($plans as $project => $boards) {
            foreach ($boards as $board => $revisions) {
                foreach ($revisions as $revision) {
                    $boardLabel      = $labels[$board] ?? '#' . $board;
                    $revisionLabel   = $labels[$revision] ?? '#' . $revision;
                    $out[$project][] = ['board' => $board, 'board_label' => $boardLabel, 'revision' => $revision, 'revision_label' => $revisionLabel,
                        'version' => $versions[$revision] ?? '', 'name' => RevisionName::of($boardLabel, $revisionLabel, $versions[$revision] ?? '')];
                }
            }
        }

        return $out;
    }

    /** @return array<int, string> project id → label, sorted */
    public function projects(): array
    {
        $table = $this->table('project');
        $field = $this->structure()->field('label');
        $out   = [];

        foreach ($table->ids() as $id) {
            $out[$id] = (string) ($table->first($id, $field) ?? '#' . $id);
        }

        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    /**
     * Stock questions (Stefan 19.12.2026): where the projects' parts lists use these materials ({@see Usage::of()}), each use
     * with the address of its revision — the projects, their revisions and their parts lists read once for all.
     *
     * @param list<int> $things
     * @return array<int, list<array{project: int, project_label: string, revision: int, revision_label: string, count: float, url: string}>>
     */
    public function usageOf(array $things): array
    {
        if ($things === []) {
            return [];
        }

        $projects  = $this->projects();
        $plans     = $this->revisionsOfProjects(array_keys($projects));
        $revisions = array_values(array_unique(array_merge(...array_map(static fn (array $list): array => array_column($list, 'revision'), array_values($plans)) ?: [[]])));
        $uses      = Usage::of($plans, $projects, $revisions === [] ? [] : $this->partsLists($revisions), $things);

        return array_map(static fn (array $list): array => array_map(static fn (array $use): array => $use + ['url' => ProjectPages::revisionUrl($use['revision'])], $list), $uses);
    }

    /**
     * The model through the one door of the request (D-1644, S1): a refusal in the module's words. The door reads each node once
     * for every module and reads again after any write into the model — the module keeps no table and no door of its own.
     *
     * @template T
     * @param callable(ModelDoor): T $read
     * @return T
     */
    private function ask(callable $read): mixed
    {
        try {
            return $read(ModelDoor::shared());
        } catch (ModelDoorRefused $refused) {
            throw ManufacturingError::fromModel($refused->getMessage());
        }
    }

    private function modelTable(int $node): Table
    {
        return new Table($this->ask(static fn (ModelDoor $door): array => $door->records($node)));
    }

    /** @param list<int> $records */
    private function modelRecords(array $records): Table
    {
        return new Table($records === [] ? [] : $this->ask(static fn (ModelDoor $door): array => $door->valuesOf($records)));
    }

    /**
     * The records whose field `$relation` points at one of these records (D-1195).
     *
     * @param list<int> $records
     * @return list<int>
     */
    private function modelReferrers(array $records, int $relation): array
    {
        return $records === [] ? [] : $this->ask(static fn (ModelDoor $door): array => $door->referrers($records, $relation));
    }

    /**
     * @param list<int> $records
     * @return array<int, int> record → node
     */
    private function modelNodesOf(array $records): array
    {
        return $records === [] ? [] : $this->ask(static fn (ModelDoor $door): array => $door->nodesOf($records));
    }

    /** @return array<int, array{name: string, parent: int, class: string, hidden: bool}> every node under `$node`, itself included */
    private function modelTree(int $node): array
    {
        return $this->ask(static fn (ModelDoor $door): array => $door->tree($node));
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @return array<string, mixed> the modeller's answer, with the new ids under `refs`
     */
    private function modelWrite(array $changes): array
    {
        return $this->ask(static fn (ModelDoor $door): array => $door->write($changes));
    }

    /**
     * Feldkatalog 21.11.: which of these fields already hold unit values.
     *
     * @param list<int> $fields
     * @return list<int>
     */
    /**
     * D-1667: how many each of these positions needs, read through the modeller's own reader of unit values — one read for the
     * parts, one for the few prefixes they name (CD-7).
     *
     * @param list<int> $positions
     * @return array<int, float> position → how many
     */
    private function positionCounts(Table $table, array $positions): array
    {
        $field  = $this->structure()->field('position_count');
        $values = [];

        foreach ($positions as $position) {
            $values[$position] = $table->first($position, $field);
        }

        $amount = method_exists(ModelDoor::class, 'unitValueParts') && $this->modelAmountFields([$field]) !== [];

        if (! $amount) {
            return PositionCounts::of($values, false);
        }

        $ids      = PositionCounts::partsIn($values);
        $parts    = $ids === [] ? [] : $this->ask(static fn (ModelDoor $door): array => $door->unitValueParts($ids));
        $prefixes = PositionCounts::prefixesIn($parts);
        $factors  = $prefixes === [] ? [] : $this->ask(static fn (ModelDoor $door): array => $door->factorsOf($prefixes));

        return PositionCounts::of($values, true, $parts, $factors);
    }

    private function modelAmountFields(array $fields): array
    {
        return $fields === [] ? [] : array_map('intval', $this->ask(static fn (ModelDoor $door): array => $door->amountFields($fields)));
    }

    /**
     * Feldkatalog 21.11.: the unit values of these fields in their base unit, converted by the modeller.
     *
     * @param list<int> $records
     * @param list<int> $fields
     * @return array<int, array<int, float>> record → field → amount
     */
    private function modelAmountsOf(array $records, array $fields): array
    {
        return $records === [] || $fields === [] ? [] : $this->ask(static fn (ModelDoor $door): array => $door->amountsOf($records, $fields));
    }

    private function modelPutAmount(int $record, int $field, float $base): void
    {
        $this->ask(static fn (ModelDoor $door): int => $door->putAmount($record, $field, $base));
    }

    /** @return array<string, float> D-1612: symbol → factor to seconds of the field's units */
    private function modelDurationUnits(int $field): array
    {
        return $this->ask(static fn (ModelDoor $door): array => $door->durationUnits($field));
    }

    /** D-1612: the field that holds since when the stopwatch runs; null: the field has none. */
    private function modelStopwatchPartner(int $field): ?int
    {
        return $this->ask(static fn (ModelDoor $door): ?int => $door->stopwatchPartner($field));
    }

    /**
     * @param list<int> $records
     * @return array<int, array{seconds: float, since: ?string}>
     */
    private function modelStopwatchesOf(array $records, int $field): array
    {
        return $this->ask(static fn (ModelDoor $door): array => $door->stopwatchesOf($records, $field));
    }

    /** D-1612: start or stop, one change each; null when it ran already or was stopped already. */
    private function modelStopwatch(int $record, int $field, bool $start, string $now): ?int
    {
        return $this->ask(static fn (ModelDoor $door): ?int => $start ? $door->startStopwatch($record, $field, $now) : $door->stopStopwatch($record, $field, $now));
    }

    /** D-1612: a typed time into the duration field; refused when not understood, never read as 0. */
    private function modelPutDuration(int $record, int $field, string $typed): void
    {
        try {
            $this->ask(static fn (ModelDoor $door): mixed => $door->putDuration($record, $field, $typed));
        } catch (\Taxmod\Core\Exception\NotADuration) {
            throw ManufacturingError::notADuration($typed);
        }
    }

    /**
     * D-1540: which candidates carry the same key values of their category as the record — one call for all records (CD-7).
     *
     * @param array<int, list<int>> $candidates record → candidates
     * @return array<int, list<int>> record → the candidates that match
     */
    private function modelSameKeyValuesOf(array $candidates): array
    {
        return $candidates === [] ? [] : $this->ask(static fn (ModelDoor $door): array => $door->sameKeyValuesOf($candidates));
    }

    /**
     * D-1642: the candidates that fit a position of a bill of materials under its demands — one call for all positions (CD-7).
     *
     * @param array<int, array{record: int, candidates: list<int>, demands: list<array{field: int, rule: string, value: ?string}>}> $positions
     * @return array<int, list<int>> position → the candidates that fit
     */
    private function modelFittingKeyValuesOf(array $positions): array
    {
        return $positions === [] ? [] : $this->ask(static fn (ModelDoor $door): array => $door->fittingKeyValuesOf($positions));
    }

    /**
     * D-1619 F2: stand-ins that differ in one key value whose rule is «nearest», nearest first, with the deviation in words.
     *
     * @param array<int, list<int>> $candidates record → candidates
     * @return array<int, array<int, array{have: string, want: string}>> record → candidate → the differing value of each
     */
    private function modelNearKeyValuesOf(array $candidates, bool $choice = false): array
    {
        // An older modeller takes no second argument; PHP leaves it out there.
        return $candidates === [] ? [] : $this->ask(static fn (ModelDoor $door): array => $door->nearKeyValuesOf($candidates, $choice));
    }

    /**
     * «Review nötig» on records made with only what could be derived (D-1255).
     *
     * @param list<int> $records
     */
    private function modelMarkForReview(array $records): void
    {
        $this->ask(static fn (ModelDoor $door): mixed => $door->markForReview($records));
    }

    /**
     * Stefan 26.12.2026 (card «Ja, Stückliste = Reihenfolge»): a revision's positions in their stored order — the one fitting
     * order — with what the proposal {@see FittingSequence::proposal()} needs: the material, the designators, how it is fitted
     * and the «Bestückungsklasse» of that method — reflow reads the SMD class (role `fitting_class_smd`), everything else the
     * THT class (`fitting_class_tht`); both set at the material group as live presets (D-1794) and overridden at a material.
     * Without those fields in the model every class is empty. One read each for all positions (CD-7).
     *
     * @return list<array{id: int, thing: int, ref: string, method: string, class: int|null}>
     */
    public function fittingSequence(int $revision): array
    {
        // Every position, also one without a material: the stored order must name them all. The packaging lines (D-1618) are
        // no positions of the list and stay out.
        $listed    = array_flip($this->positionsOf($revision));
        $positions = array_values(array_filter($this->partsLists([$revision])[$revision] ?? [], static fn (array $p): bool => isset($listed[$p['id']])));
        $things    = array_filter(array_column($positions, 'thing', 'id'));
        $methods   = $this->fittingMethodsOf(array_keys($things), $things);
        $classes   = $this->fittingClasses(array_values(array_unique($things)));

        return array_map(static fn (array $p): array => ['id' => $p['id'], 'thing' => $p['thing'], 'ref' => $p['ref'], 'method' => $methods[$p['id']] ?? '',
            'class' => $classes[$p['thing']][($methods[$p['id']] ?? '') === FittingMethod::REFLOW ? FittingMethod::REFLOW : FittingMethod::HAND] ?? null], $positions);
    }

    /**
     * @param list<int> $things
     * @return array<int, array<string, int>> material → method (reflow, hand) → its «Bestückungsklasse», where it has one
     */
    private function fittingClasses(array $things): array
    {
        $s      = $this->structure();
        $fields = $things === [] ? [] : array_filter([
            FittingMethod::REFLOW => $s->hasField('fitting_class_smd') ? $s->field('fitting_class_smd') : 0,
            FittingMethod::HAND   => $s->hasField('fitting_class_tht') ? $s->field('fitting_class_tht') : 0,
        ]);

        if ($fields === []) {
            return [];
        }

        $out = [];

        // The values as read carry the live preset of the material's group (D-1794): one read for all materials.
        foreach ($this->ask(static fn (ModelDoor $door): array => $door->valuesOf($things)) as $thing => $values) {
            foreach ($fields as $method => $field) {
                $value = trim((string) (($values[$field] ?? [])[0] ?? ''));

                if ($value !== '' && is_numeric($value)) {
                    $out[(int) $thing][$method] = (int) $value;
                }
            }
        }

        return $out;
    }

    /**
     * Stores the revision's positions in this order (the modeller's `reorder_values`, D-1404): one act, undone under Taxonomy
     * Modeller › Changes. The order must name every position the revision holds, each once — else the modeller refuses and
     * nothing is written. Positions without a material stay where the order puts them.
     *
     * @param list<int> $order
     * @return int|null the act's change number
     */
    public function reorderPositions(int $revision, array $order): ?int
    {
        if ($revision <= 0 || ! $this->structure()->hasField('revision_positions')) {
            throw ManufacturingError::notARevision($revision);
        }

        $answer = $this->modelWrite([['op' => 'reorder_values', 'record' => $revision, 'field' => $this->structure()->field('revision_positions'), 'order' => array_values(array_map('intval', $order))]]);

        return isset($answer['act']) ? (int) $answer['act'] : null;
    }
}
