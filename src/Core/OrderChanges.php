<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * The change lists for `taxmod/write-data` that keep build orders: new order, an assembly's step and missing positions,
 * closing, cancelling and taking an order up again. Every step can be taken back by the next one (project rule: each
 * user step undoable) — nothing here removes a record.
 *
 * ```mermaid
 * flowchart LR
 *   P["Projekt"] -->|each board: newest revision| N["new order + one assembly per board"]
 *   N -->|first position fitted| B["order «in Bau», Begonnen am"]
 *   B -->|every board of every assembly «fertig»| D["order may close: «fertig», Fertig am"]
 * ```
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/NewConcept/90-decision-log.md D-1142
 */
final class OrderChanges
{
    /**
     * @param array{number: int, unit: int, piece: int}|null $amount N21 (2.0): «Menge» of a fitting as a unit value — its number
     *        field, unit field and the unit «Stück»; null while the field holds plain numbers
     */
    public function __construct(private readonly Structure $s, private readonly ?array $amount = null)
    {
    }

    /**
     * N21: what a fitting's «Menge» gets written — the number itself, or after the act the part the fitting holds (key «0»):
     * its number, and for a new fitting the unit «Stück» (the unit value's default where none is known).
     *
     * @return string|array<string, array<string, string>>
     */
    private function pieces(string $value, bool $new): string|array
    {
        if ($this->amount === null) {
            return $value;
        }

        $part = [(string) $this->amount['number'] => $value];

        if ($new && $this->amount['unit'] > 0 && $this->amount['piece'] > 0) {
            $part[(string) $this->amount['unit']] = (string) $this->amount['piece'];
        }

        return ['0' => $part];
    }

    /** D-1763: a part count as stored — «2», «1.5»; no trailing zeros. */
    public static function decimalOf(float $n): string
    {
        return self::decimal($n);
    }

    /**
     * The revision built for each board of a project: its newest (largest id), as the project-box check reads it (D-1139, INFERRED).
     *
     * @return list<int>
     */
    public function revisionsOf(int $project, Table $projects, Table $boards): array
    {
        return array_values($this->newestRevisions($project, $projects, $boards));
    }

    /** @return array<int, int> board id => its newest revision, for the boards that have one */
    public function newestRevisions(int $project, Table $projects, Table $boards): array
    {
        $s   = $this->s;
        $out = [];

        foreach ($projects->all($project, $s->field('project_boards')) as $board) {
            $ids = array_map('intval', $boards->all((int) $board, $s->field('board_revisions')));

            if ($ids !== []) {
                $out[(int) $board] = max($ids);
            }
        }

        return $out;
    }

    /**
     * @param list<int> $revisions from {@see revisionsOf()}
     * @param bool $skipPlanning the order starts in «Bereitstellung» ({@see ProductionSettings::$skipPlanning})
     * @param ?string $due the desired date (Y-m-d), given here or in «Planung» only (Stefan 20.12.)
     * @return list<array<string, mixed>>
     */
    /** @param string $boxRef Stefan 02.01.2027: a box made in the same act («@ort»), in place of `$box` */
    public function create(int $project, array $revisions, string $count, ?int $box, string $title, bool $kit = false, bool $skipPlanning = false, ?string $due = null, string $boxRef = ''): array
    {
        $s = $this->s;
        $skipping = $skipPlanning && $s->hasValue('order_staging');

        // Live 20.12. (Auftrag 138338): skipping planning leaves no step to choose the box in — the order is created with one.
        if ($skipping && ($box === null || $box <= 0) && $boxRef === '') {
            throw ManufacturingError::boxNeededToSkipPlanning();
        }

        if ($due !== null && trim($due) !== '' && \DateTimeImmutable::createFromFormat('!Y-m-d', trim($due)) === false) {
            throw ManufacturingError::dueNotDate($due);
        }

        if ($revisions === []) {
            throw ManufacturingError::projectWithoutBoards($project);
        }

        // D-1830 (Stefan 26.12.2026): «wir produzieren kein Projekt, sondern eine Revision» — one order, one revision (1:1).
        if (count(array_unique($revisions)) > 1) {
            throw ManufacturingError::oneRevisionPerOrder($project);
        }

        if (preg_match('/^\d+$/', trim($count)) !== 1 || (int) $count < 1) {
            throw ManufacturingError::countNotPositive($count);
        }

        $parts = [];

        foreach ($revisions as $i => $revision) {
            $parts['b' . ($i + 1)] = [(string) $s->field('assembly_revision') => (string) $revision];

            // D-1464: with «Fehlgeschlagen» in the model the assembly has no status of its own; before it, the old «offen».
            if (! $s->hasValue('order_failed') && $s->hasField('assembly_status')) {
                $parts['b' . ($i + 1)][(string) $s->field('assembly_status')] = (string) $s->value('build_open');
            }
        }

        $values = [
            (string) $s->field('label')            => $title,
            (string) $s->field('order_project')    => (string) $project,
            (string) $s->field('order_count')      => (string) (int) $count,
            // Stefan 13.12.2026 «Planung überspringen»: straight into «Bereitstellung» where the model has it.
            (string) $s->field('order_status')     => (string) $s->value($skipping ? 'order_staging' : 'order_planned'),
            (string) $s->field('order_assemblies') => $parts,
        ];

        if ($box !== null && $box > 0 && $s->hasField('order_box')) {
            $values[(string) $s->field('order_box')] = (string) $box;
        } elseif ($boxRef !== '' && $s->hasField('order_box')) {
            $values[(string) $s->field('order_box')] = $boxRef;
        }

        if ($due !== null && trim($due) !== '' && $s->hasField('order_due')) {
            $values[(string) $s->field('order_due')] = trim($due);
        }

        // D-1428: «Bestücken» is the default; an order is a kit only when the model knows the art.
        if ($kit) {
            if (! $s->hasField('order_art') || ! $s->hasValue('art_kit')) {
                throw ManufacturingError::notConfigured('order_art');
            }

            $values[(string) $s->field('order_art')] = (string) $s->value('art_kit');
        }

        return [
            ['op' => 'create_record', 'ref' => 'auftrag', 'node' => $s->node('order')],
            ['op' => 'set_values', 'record' => '@auftrag', 'values' => $values],
        ];
    }

    /**
     * An assembly's fitted parts, options left out, tested and finished boards and note; a planned order goes «in Bau»,
     * with today as its start, once anything is fitted (D-1146). A count is a part of the assembly: an existing one is
     * rewritten in place, a new one added — none is removed, a count taken back is written as the lower number.
     * D-1763: the parts are stored as entered, one by one (before, whole boards: R6–R8 stepped 0/3/6).
     *
     * @param array<int, float> $fitted    position → fitted parts
     * @param list<int>         $unused
     * @param list<int>         $positions every position of the revision
     * @param list<int>         $options   the positions that may be left out
     * @param array<int, float> $per       position → parts per board; at most that many per board of the order (1 where unknown)
     * @return list<array<string, mixed>>
     */
    public function updateAssembly(BuildOrder $order, int $assembly, array $fitted, array $unused, array $positions, array $options, ?int $tested, ?int $done, ?string $note, string $today, array $per = []): array
    {
        $s    = $this->s;
        $part = $order->assembly($assembly) ?? throw ManufacturingError::assemblyNotOfOrder($assembly, $order->id);

        foreach ([$tested ?? 0, $done ?? 0] as $boards) {
            if ($boards < 0 || $boards > $order->count) {
                throw ManufacturingError::boardsOutOfRange($boards, $order->count);
            }
        }

        foreach ($fitted as $position => $pieces) {
            $most = ($per[$position] ?? 1.0) * $order->count;

            if ($pieces < 0.0 || $pieces > $most + 1e-9) {
                throw ManufacturingError::piecesOutOfRange((float) $pieces, $most);
            }
        }

        $unused = array_values(array_unique(array_map('intval', $unused)));

        foreach ([...$unused, ...array_keys($fitted)] as $position) {
            if (! in_array($position, in_array($position, $unused, true) ? $options : $positions, true)) {
                throw ManufacturingError::positionNotOnRevision($position, $part->revision);
            }
        }

        $changes = [];
        $added   = [];

        foreach ($fitted as $position => $pieces) {
            $existing = $part->fitted[$position] ?? null;
            $value    = self::decimal((float) $pieces);

            if ($existing !== null) {
                if (abs($existing['pieces'] - $pieces) > 1e-9) {
                    $changes[] = ['op' => 'set_values', 'record' => (string) $existing['part'], 'values' => [(string) $s->field('fitting_pieces') => $this->pieces($value, false)]];
                }
            } elseif ($pieces > 0.0) {
                $added['f' . $position] = [(string) $s->field('fitting_position') => (string) $position, (string) $s->field('fitting_pieces') => $this->pieces($value, true)];
            }
        }

        $values = [];
        $before = array_values(array_unique(array_map('intval', $part->unused)));
        sort($before);
        $now    = $unused;
        sort($now);

        // Review F11: only a changed choice is written, so a save that changes nothing leaves no change behind.
        if ($before !== $now) {
            $values[(string) $s->field('assembly_unused')] = ['values' => array_map('strval', $unused)];
        }

        if ($added !== []) {
            // A non-numeric key adds a new part (taxmod/apply, set_values); the parts already there stay.
            $values[(string) $s->field('assembly_fitted')] = $added;
        }

        foreach (['assembly_tested' => $tested, 'assembly_done' => $done, 'assembly_note' => $note] as $key => $value) {
            if ($value !== null && $s->hasField($key)) {
                $values[(string) $s->field($key)] = is_string($value) ? trim($value) : (string) $value;
            }
        }

        if ($values !== []) {
            array_unshift($changes, ['op' => 'set_values', 'record' => (string) $assembly, 'values' => $values]);
        }

        if (in_array($order->step, ['order_planned', 'order_staging'], true) && array_filter($fitted) !== []) {
            $changes[] = ['op' => 'set_values', 'record' => (string) $order->id, 'values' => $this->stepValues('order_building', $order->started === null ? $today : null, null)];
        }

        return $changes;
    }

    /**
     * D-1652, D-1653: the positions an assembly fits later and those its boards are delivered without — written only where
     * they changed. A position stands in at most one of them; one left out («nicht verwenden») in neither.
     *
     * @param list<int> $later
     * @param list<int> $notSupplied
     * @param list<int> $positions every position of the revision
     * @return list<array<string, mixed>>
     */
    public function setDeferred(BuildOrder $order, int $assembly, array $later, array $notSupplied, array $positions): array
    {
        $s    = $this->s;
        $part = $order->assembly($assembly) ?? throw ManufacturingError::assemblyNotOfOrder($assembly, $order->id);
        $norm = static function (array $ids): array {
            $ids = array_values(array_unique(array_map('intval', $ids)));
            sort($ids);

            return $ids;
        };
        // «nicht verwenden» wins: a left-out position is not part of the board, so it is neither open nor missing from delivery.
        $later       = $norm(array_diff($later, $part->unused));
        $notSupplied = $norm(array_diff($notSupplied, $later, $part->unused));

        foreach ([...$later, ...$notSupplied] as $position) {
            if (! in_array($position, $positions, true)) {
                throw ManufacturingError::positionNotOnRevision($position, $part->revision);
            }
        }

        $values = [];

        foreach (['assembly_later' => [$part->later, $later], 'assembly_not_supplied' => [$part->notSupplied, $notSupplied]] as $key => [$before, $now]) {
            if ($norm($before) !== $now) {
                $values[(string) $s->field($key)] = ['values' => array_map('strval', $now)];
            }
        }

        return $values === [] ? [] : [['op' => 'set_values', 'record' => (string) $assembly, 'values' => $values]];
    }

    /**
     * D-1598: the variant an assembly builds; 0 (or the default itself) stores nothing, so the default follows the revision.
     *
     * @param list<int> $variants the revision's variants, in their order
     * @return list<array<string, mixed>>
     */
    public function setVariant(BuildOrder $order, Assembly $part, int $variant, array $variants): array
    {
        if (! in_array($order->step, ['order_planned', 'order_staging'], true)) {
            throw ManufacturingError::headFixed($order->id);
        }

        Variants::assertOffered($variants, $variant);
        $store = $variant === ($variants[0] ?? 0) ? 0 : $variant;

        if (Variants::effective($variants, $store) === $part->variant) {
            return [];
        }

        return [['op' => 'set_values', 'record' => (string) $part->id, 'values' => [(string) $this->s->field('assembly_variant') => $store > 0 ? (string) $store : '']]];
    }

    /**
     * The box the order's parts lie in (D-1030 project box); 0 takes it away.
     *
     * @return list<array<string, mixed>>
     */
    public function setBox(BuildOrder $order, int $box): array
    {
        return [['op' => 'set_values', 'record' => (string) $order->id, 'values' => [(string) $this->s->field('order_box') => $box > 0 ? (string) $box : '']]];
    }

    /**
     * D-1464: the plan does not work — a «Fertig» order becomes «Fehlgeschlagen», the finding added to its note. A single
     * board that does not work is scrap, not this (his words 18.11. 22:52). «Wieder aufnehmen» takes it back (D-1410 too).
     *
     * @return list<array<string, mixed>>
     */
    public function markFailed(BuildOrder $order, string $finding): array
    {
        $s = $this->s;

        if (! $s->hasValue('order_failed') || $order->step !== 'order_done') {
            throw ManufacturingError::unknownStatus('order_failed');
        }

        if (trim($finding) === '') {
            throw ManufacturingError::textNeeded('finding');
        }

        $values = $this->stepValues('order_failed', null, null);

        if ($s->hasField('order_note')) {
            $values[(string) $s->field('order_note')] = $order->note === '' ? trim($finding) : $order->note . "\n" . trim($finding);
        }

        return [['op' => 'set_values', 'record' => (string) $order->id, 'values' => $values]];
    }

    /**
     * Closing, cancelling or taking up again. «fertig» needs every assembly done; taking up goes back to «in Bau», or to
     * «geplant» while no assembly has left «offen».
     *
     * @param 'order_staging'|'order_building'|'order_test'|'order_done'|'order_cancelled'|'reopen' $to
     * @param string $reason D-1301: why it goes into building although parts are missing; only the reason is kept, what is missing stays derived
     * @return list<array<string, mixed>>
     */
    public function setStep(BuildOrder $order, string $to, string $today, int $missing = 0, string $reason = ''): array
    {
        if ($to === 'order_staging') {
            if ($order->step !== 'order_planned' || ! $this->s->hasValue('order_staging')) {
                throw ManufacturingError::unknownStatus($to);
            }

            return [['op' => 'set_values', 'record' => (string) $order->id, 'values' => $this->stepValues('order_staging', null, null)]];
        }

        if ($to === 'order_building') {
            // D-1300: Angelegt → Bereitstellung → In Fertigung; straight from «Planung» only where the model has no «Bereitstellung».
            $from = $this->s->hasValue('order_staging') ? ['order_staging'] : ['order_planned'];

            if (! in_array($order->step, $from, true)) {
                throw ManufacturingError::unknownStatus($to);
            }

            // D-1301 «das muss eine aktive Entscheidung sein»: with parts missing only with a reason.
            if ($missing > 0 && trim($reason) === '') {
                throw ManufacturingError::shortageWithoutReason($order->id);
            }

            $values = $this->stepValues('order_building', $order->started === null ? $today : null, null);

            if ($this->s->hasField('order_shortage_reason')) {
                $values[(string) $this->s->field('order_shortage_reason')] = $missing > 0 ? trim($reason) : '';
            }

            return [['op' => 'set_values', 'record' => (string) $order->id, 'values' => $values]];
        }

        // D-1419: «Test» once every board of the order is completed; from there, or without that step, «Fertiggestellt».
        if ($to === 'order_test') {
            if ($order->step !== 'order_building' || ! $this->s->hasValue('order_test')) {
                throw ManufacturingError::unknownStatus($to);
            }

            if (! $order->isFinished()) {
                throw ManufacturingError::assembliesNotDone($order->id);
            }

            return [['op' => 'set_values', 'record' => (string) $order->id, 'values' => $this->stepValues('order_test', null, null)]];
        }

        if ($to === 'order_done') {
            if (! $order->isFinished()) {
                throw ManufacturingError::assembliesNotDone($order->id);
            }

            return [['op' => 'set_values', 'record' => (string) $order->id, 'values' => $this->stepValues('order_done', null, $today)]];
        }

        if ($to === 'order_cancelled') {
            return [['op' => 'set_values', 'record' => (string) $order->id, 'values' => $this->stepValues('order_cancelled', null, null)]];
        }

        if ($to === 'reopen') {
            // Nacht-Review 12.12., A9: only an ended order is taken up again — «Abgebrochen», «Fehlgeschlagen», and «Fertig» where
            // the model has no «Test» (with it a finished order goes back by «← Zurück in Test»). Unchecked, an order in «Test»
            // jumped to «In Bau» without its bookings taken back, one in «Bereitstellung» to «Planung» with its reservations left.
            if (! in_array($order->step, ['order_cancelled', 'order_failed'], true) && ($order->step !== 'order_done' || $this->s->hasValue('order_test'))) {
                throw ManufacturingError::unknownStatus($to);
            }

            $started = array_filter($order->assemblies, static fn (Assembly $a): bool => array_filter(array_column($a->fitted, 'pieces')) !== []) !== [];
            return [['op' => 'set_values', 'record' => (string) $order->id, 'values' => $this->stepValues($started ? 'order_building' : 'order_planned', null, '')]];
        }

        throw ManufacturingError::unknownStatus($to);
    }

    /**
     * D-1300: the count may rise and fall in any step before the order is closed, never below the finished boards; the board's
     * revision (D-1373) only while it is «Angelegt» — one revision per order for now, so a new one replaces that of an order
     * with a single assembly.
     *
     * @return list<array<string, mixed>>
     */
    public function setHead(BuildOrder $order, string $count, ?int $revision, ?string $due = null): array
    {
        if ($order->isClosed()) {
            throw ManufacturingError::headFixed($order->id);
        }

        if (preg_match('/^\d+$/', trim($count)) !== 1 || (int) $count < 1) {
            throw ManufacturingError::countNotPositive($count);
        }

        $finished = max([0, ...array_map(static fn (Assembly $a): int => $a->done, $order->assemblies)]);

        if ((int) $count < $finished) {
            throw ManufacturingError::countBelowDone((int) $count, $finished);
        }

        $values = [(string) $this->s->field('order_count') => (string) (int) $count];

        // D-1300: the wished date is optional; '' clears it, null leaves it as it is. Stefan 20.12.: set in «Planung» only.
        if ($due !== null && $order->step === 'order_planned' && $this->s->hasField('order_due') && trim($due) !== (string) $order->due) {
            if (trim($due) !== '' && \DateTimeImmutable::createFromFormat('!Y-m-d', trim($due)) === false) {
                throw ManufacturingError::dueNotDate($due);
            }

            $values[(string) $this->s->field('order_due')] = trim($due);
        }

        $changes = [['op' => 'set_values', 'record' => (string) $order->id, 'values' => $values]];

        if ($order->step === 'order_planned' && $revision !== null && count($order->assemblies) === 1 && $order->assemblies[0]->revision !== $revision) {
            $changes[] = ['op' => 'set_values', 'record' => (string) $order->assemblies[0]->id, 'values' => [(string) $this->s->field('assembly_revision') => (string) $revision]];
        }

        return $changes;
    }

    /**
     * Stefan 21.11. 10:34 «Baupläne hinzufügen, entfernen»: the order builds exactly these plans. A plan it gains is a new
     * assembly, one it drops is removed; another revision of a board it already builds keeps that assembly and changes its
     * revision (D-1373). Only while planned, and never down to no plan.
     *
     * @param list<int>       $revisions the plans chosen
     * @param array<int, int> $boardOf   revision → its board
     * @return list<array<string, mixed>>
     */
    public function setBoards(BuildOrder $order, array $revisions, array $boardOf): array
    {
        if ($order->step !== 'order_planned') {
            throw ManufacturingError::boardsFixed($order->id);
        }

        $revisions = array_values(array_unique(array_filter($revisions, static fn (int $r): bool => $r > 0)));

        if ($revisions === []) {
            throw ManufacturingError::noBoardChosen($order->project);
        }

        // Stefan 26.12.2026: one revision per order; an old order with several may only come down to one.
        if (count($revisions) > 1 && count($revisions) > count($order->assemblies)) {
            throw ManufacturingError::oneRevisionPerOrder($order->project);
        }

        $s       = $this->s;
        $changes = [];
        $new     = array_values(array_diff($revisions, array_map(static fn (Assembly $a): int => $a->revision, $order->assemblies)));
        $parts   = [];

        foreach ($order->assemblies as $assembly) {
            if (in_array($assembly->revision, $revisions, true)) {
                continue;
            }

            $board = $boardOf[$assembly->revision] ?? 0;
            $swap  = array_values(array_filter($new, static fn (int $r): bool => $board > 0 && ($boardOf[$r] ?? 0) === $board));

            if ($swap !== []) {
                $new       = array_values(array_diff($new, [$swap[0]]));
                $changes[] = ['op' => 'set_values', 'record' => (string) $assembly->id, 'values' => [(string) $s->field('assembly_revision') => (string) $swap[0]]];
            } else {
                $changes[] = ['op' => 'remove_record', 'record' => (string) $assembly->id];
            }
        }

        foreach ($new as $i => $revision) {
            $parts['n' . ($i + 1)] = [(string) $s->field('assembly_revision') => (string) $revision];

            if (! $s->hasValue('order_failed') && $s->hasField('assembly_status')) {
                $parts['n' . ($i + 1)][(string) $s->field('assembly_status')] = (string) $s->value('build_open');
            }
        }

        if ($parts !== []) {
            $changes[] = ['op' => 'set_values', 'record' => (string) $order->id, 'values' => [(string) $s->field('order_assemblies') => $parts]];
        }

        return $changes;
    }

    /**
     * D-1373: one step back — «Bereitstellung» to «Angelegt», «In Fertigung» to the step before while nothing is fitted yet.
     *
     * @return list<array<string, mixed>>
     */
    public function stepBack(BuildOrder $order): array
    {
        $fitted = array_filter($order->assemblies, static fn (Assembly $a): bool => array_filter(array_column($a->fitted, 'pieces')) !== []) !== [];
        $to     = match ($order->step) {
            'order_staging'  => 'order_planned',
            'order_building' => $fitted ? null : ($this->s->hasValue('order_staging') ? 'order_staging' : 'order_planned'),
            default          => null,
        };

        if ($to === null) {
            throw ManufacturingError::noStepBack($order->id);
        }

        return [['op' => 'set_values', 'record' => (string) $order->id, 'values' => $this->stepValues($to, null, null)]];
    }

    /**
     * @param string|null $finished '' clears it
     * @return array<string, string>
     */
    private function stepValues(string $step, ?string $started, ?string $finished): array
    {
        $s      = $this->s;
        $values = [(string) $s->field('order_status') => (string) $s->value($step)];

        if ($started !== null && $s->hasField('order_started')) {
            $values[(string) $s->field('order_started')] = $started;
        }

        if ($finished !== null && $s->hasField('order_finished')) {
            $values[(string) $s->field('order_finished')] = $finished;
        }

        return $values;
    }

    /**
     * D-1763, once: the counts stored before as whole boards (D-1146) become the parts they stand for — boards × the position's
     * parts per board, as the page takes them (with what is assigned). A position whose count is unknown keeps its number.
     *
     * @param array<int, list<array{id: int, count: float}>> $lists revision → positions as the order takes them
     * @return list<array<string, mixed>>
     */
    public function piecesFromBoards(BuildOrder $order, array $lists): array
    {
        $field   = (string) $this->s->field('fitting_pieces');
        $changes = [];

        foreach ($order->assemblies as $assembly) {
            $per = array_column($lists[$assembly->revision] ?? [], 'count', 'id');

            foreach ($assembly->fitted as $position => $fitted) {
                $each = (float) ($per[$position] ?? 1.0);

                if ($fitted['pieces'] > 0.0 && abs($each - 1.0) > 1e-9) {
                    $changes[] = ['op' => 'set_values', 'record' => (string) $fitted['part'], 'values' => [$field => $this->pieces(self::decimal($fitted['pieces'] * $each), false)]];
                }
            }
        }

        return $changes;
    }

    /** D-1763: a part count as stored — «2», «1.5»; no trailing zeros. */
    private static function decimal(float $n): string
    {
        return rtrim(rtrim(sprintf('%.4F', $n), '0'), '.');
    }
}
