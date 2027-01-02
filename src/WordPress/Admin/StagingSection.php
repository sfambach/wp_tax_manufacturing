<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\Table;
use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\ListPage;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\Core\Staging;
use TaxmodManufacturing\Core\StripCuts;
use TaxmodManufacturing\WordPress\ManufacturingService;

/**
 * The staging section of an order's page: one line per material with need, box, reserved and missing, beneath it the places
 * it can come from; one bar whose bulk choices act on the ticked rows (specification §3, D-1301, D-1387, D-1403).
 *
 * ```mermaid
 * flowchart TB
 *   M["material: Bedarf · Im Gebinde · Reserviert · Fehlt · Status"] --> R["↳ reserviert an Ort: Menge änderbar"]
 *   M --> F["↳ frei an Ort: Menge zum Nehmen"]
 *   M --> N["↳ nicht zugewiesen"]
 * ```
 *
 * His words 16.11.: «wir haben bestand in der projekt box somit sollte doch alles fein sein», «was soll dort heissen? nehmen
 * ist der status? das muss klarer werden», «reservierung ändern sollte auch möglich sein».
 *
 * @see /mnt/project-files/taxmod-fertigung/spezifikation-fertigungsprozess.md §3
 */
final class StagingSection
{
    public const FORM = 'taxmod-mf-pick';

    /** D-1403: the choices of the one bulk selection. */
    public const PICK    = 'taxmod_manufacturing_pick';
    public const RESERVE = 'taxmod_manufacturing_reserve';
    public const CHANGE  = 'taxmod_manufacturing_change';
    public const RELEASE = 'taxmod_manufacturing_release';
    /** D-1611: a pick into the box taken back by its Storno. */
    public const CANCEL_PICK = 'taxmod_manufacturing_cancel_pick';

    /** D-1737: a stand-in remembered as an alternative of the line's positions, or no longer. */
    public const REMEMBER = 'taxmod_manufacturing_alternative';
    public const FORGET   = 'taxmod_manufacturing_alternative_forget';

    /** Stefan 10.12.: the way back of «Bedarf anmelden» — announced or drafted for the order taken out of purchasing. */
    public const WITHDRAW = 'taxmod_manufacturing_withdraw';
    /** The tick of a row «an keinem Lagerort» for {@see self::WITHDRAW}. */
    public const NEED = 'need:';
    /** Stefan 22.12.: the address switch «Andere Projekte erlauben», off unless the call names it. */
    public const FOREIGN = 'foreign';

    /** @var array<int, list<int>> material → the others its positions allow (D-1737) */
    private array $allowed = [];

    /** @var array<int, int> line material that is an alternative → the parts list's material (D-1737) */
    private array $alternativeOf = [];

    /** @var array<int, string> material → its unit word, as the stock names it */
    private array $units = [];

    /** @var array<int, int> material → pins per piece where it is counted in pins (its quantities then carry «Pins») */
    private array $pinned = [];

    /** Whether other projects' boxes are offered in this call ({@see self::FOREIGN}). */
    private bool $foreign = false;

    /** Stage 1.4 (Variante A): the order builds without a container — parts are reserved where they lie, never transferred. */
    private bool $boxless = false;

    public function __construct(
        private readonly ManufacturingService $service,
        private readonly string $nonce,
        private readonly string $action,
        private readonly string $tab,
    ) {
    }

    /**
     * @param array<int, list<array{position: int, thing: int, open: float, missing: float}>> $demand from Demand::of
     * @param array<int, list<array<string, mixed>>> $plain revision → positions as the parts list has them
     * @param array<int, float> $box thing → pieces of the box left for this order
     * @param list<array{line: int, thing: int, quantity: float, places: array<int, float>, position: int}> $reservations
     * @param array{0?: int, 1?: int, 2?: int, 3?: float} $take D-1601: position and material just taken in «Aus Bestand wählen», shown with its places
     * @param array<int, string> $labels
     * @param array<int, array<int, float>> $takers Stefan 22.11.: thing → older order of the same box → pieces it took
     */
    public function render(BuildOrder $order, array $demand, array $plain, array $box, array $reservations, array $labels, array $takers = [], array $take = []): string
    {
        $this->takers = $takers;
        // D-1652: a material only open positions need is «später», not «nicht mehr nötig» or «fehlt».
        $this->later  = [];
        $this->picks  = [];
        $this->boards = [];

        foreach ($demand as $assembly => $rows) {
            foreach ($rows as $row) {
                if ($row['later'] ?? false) {
                    $this->later[$row['thing']] = true;
                }

                // e2e 13.12.: the bare board (position 0) stays the first line.
                if ($row['position'] === 0) {
                    $this->boards[] = $row['thing'];
                }

                // D-1652 (Live-Check 100, 87247): «Später bestücken» is marked in «Bereitstellung» too, per material row.
                if (! ($row['unused'] ?? false) && $row['position'] > 0) {
                    $this->picks[$row['thing']][($row['later'] ?? false) ? 'later' : 'now'][] = $assembly . ':' . $row['position'];
                }
            }
        }

        $this->boxless = $order->box === null && ManufacturingService::buildsWithoutBox();

        if (($order->box === null && ! $this->boxless) || $order->isClosed()) {
            return '';
        }

        $things = [];

        foreach ($demand as $rows) {
            foreach ($rows as $row) {
                $things[] = $row['thing'];
            }
        }

        $canPick      = $this->service->canPick();
        $foreign      = $this->service->foreignBoxes($order->box);
        $this->supply = $this->service->supplyOf($order->id);
        $wanted  = array_values(array_unique($things));
        $lines   = Staging::lines($demand, $box, $reservations, $canPick ? $this->service->placesOf($wanted, (int) $order->box) : [], $order->box, $foreign,
            $canPick ? $this->service->blockedPlacesOf($wanted, (int) $order->box) : []);
        // Stefan 22.12. «oben schalter andere projekte erlauben standard mässig aus»: other projects' boxes are offered only for
        // this call; the next opening starts without them again. What is reserved for the order stays in sight.
        $this->foreign = self::foreignAllowed();
        $lines         = $this->foreign ? $lines : Staging::withoutForeign($lines);

        if ($lines === []) {
            return '';
        }

        $needs = [];

        foreach ($lines as $line) {
            foreach ($line['sources'] as $source) {
                if ($source['kind'] === 'none') {
                    $needs[$line['thing']] = $source['quantity'];
                }
            }
        }

        // D-1601: another project's box only gives by «Umbuchen» — its strips are not cut for this order (Live-Check 68).
        $cuts    = $canPick && ! $this->boxless && $needs !== [] ? self::outside($this->service->cutSources($needs, (int) $order->box), $foreign) : [];
        // D-1539: what in the box could stand in for a missing material (same catalog node), offered as «Als Ersatz zuweisen».
        // D-1737: the alternatives the parts list names are offered like stand-ins, marked as such, whatever their node.
        $allowed = Staging::allowed($plain);
        $this->allowed = $allowed;
        $stand   = $this->service->canReserve() ? $this->service->substitutesInBox(array_column($lines, 'missing', 'thing'), array_column($lines, 'thing'), $order->box, $allowed) : [];
        $away    = $this->service->canReserve() ? $this->service->substitutesInStock(array_column($lines, 'missing', 'thing'), array_column($lines, 'thing'), $order->box) : [];

        foreach ($this->service->canReserve() && $allowed !== [] ? $this->service->alternativesInStock(array_column($lines, 'missing', 'thing'), $order->box, $allowed) : [] as $thing => $others) {
            $away[$thing] = $others + ($away[$thing] ?? []);
        }

        $away    = $this->foreign ? $away : Staging::awayWithoutForeign($away, $foreign);
        $taken   = $this->taken($order, $demand, $lines, $take);
        $lines   = Staging::coverByTaken($lines, $taken);
        $this->possible = Staging::standInPossible($lines, $stand, $away);
        $cutList = array_merge([], ...array_values($cuts));
        $ids     = [];

        foreach ($lines as $line) {
            $ids[] = $line['thing'];

            foreach ([...$line['sources'], ...($taken[$line['thing']] ?? [])] as $source) {
                $ids[] = $source['thing'];
                $ids[] = (int) $source['place'];
            }
        }

        foreach ($stand as $others) {
            array_push($ids, ...array_keys($others));
        }

        foreach ($away as $others) {
            foreach ($others as $other => $at) {
                array_push($ids, $other, ...array_keys($at));
            }
        }

        $bomOf = [];

        foreach ($plain as $positions) {
            foreach ($positions as $position) {
                $bomOf[(int) $position['id']] = (int) $position['thing'];
            }
        }

        $this->bomPieces = Staging::bomPieces($demand, $bomOf);
        // D-1737: a line whose material is an alternative of the parts list's one is no strip taken apart; it says whose
        // alternative it is and keeps its way back («Nicht mehr als Alternative führen»), also when it covers the position.
        $this->alternativeOf = [];

        foreach ($this->bomPieces as $thing => $bom) {
            if (in_array($thing, $allowed[$bom] ?? [], true)) {
                $this->alternativeOf[$thing] = $bom;
                unset($this->bomPieces[$thing]);
            }
        }

        array_push($ids, ...array_values($this->alternativeOf));
        array_push($ids, ...array_values($this->bomPieces));
        $missingIds = array_values(array_diff(array_unique(array_filter([...$ids, ...array_column($cutList, 'thing'), ...array_column($cutList, 'place')])), array_keys($labels)));
        $labels    += $missingIds === [] ? [] : $this->service->labelsOf($missingIds);
        [$refs, $first, $piece, $base, $pieces] = $this->positions($demand, $plain);
        // Stefan 21.11. 15:08 «Mengenfeld schon wieder ohne Einheit»: each material's unit from the stock, read once.
        $this->units = $this->service->unitsOf(array_values(array_unique(array_filter($ids))));
        $this->pinned = array_map('intval', $piece);
        $rows      = [];

        // Stefan 26.12.2026: in the parts list's order — the one fitting order; the bare boards (e2e 13.12.) stay the first lines.
        $isBoard = fn (array $line): bool => in_array($line['thing'], $this->boards, true);
        $lines   = [...array_values(array_filter($lines, $isBoard)), ...array_values(array_filter($lines, static fn (array $line): bool => ! $isBoard($line)))];

        foreach ($lines as $band => $line) {
            $from   = count($rows);
            $rows[] = $this->materialRow($order, $line, $labels, $first[$line['thing']] ?? 0, $base);

            $sources = [...$line['sources'], ...($taken[$line['thing']] ?? [])];
            // Stefan 22.12. «anderes Projekt maximal ganz unten»: another project's box after every other way (cut, stand-in).
            $last    = array_filter($sources, static fn (array $source): bool => $source['kind'] === 'foreign');

            foreach (array_diff_key($sources, $last) as $source) {
                $rows[] = $this->sourceRow($order, $source, $labels, $piece[$line['thing']] ?? 0, $line['thing'], $pieces[$line['thing']] ?? []);
            }

            // D9: a strip found nowhere can be cut from a longer one of the same kind; the stock module books the cut.
            foreach ($cuts[$line['thing']] ?? [] as $source) {
                $key    = $line['thing'] . ':' . $source['lot'];
                $rows[] = [
                    ListPage::field(InputKind::Tick, 'selected[]', 'cut:' . $key, ['form' => self::FORM]),
                    '<span class="taxmod-mf-source">' . $this->cutText($source, $this->part((int) $source['thing'], $labels, $order, true), $this->lot((int) $source['thing'], (int) $source['lot'])) . '</span>',
                    $this->where((int) $source['place'], $labels),
                    '', '', '', '',
                    $this->counted((float) $source['left'], $line['thing']),
                    $this->quantity('cutqty[' . $key . ']', $this->stored(\TaxmodManufacturing\Core\Staging::cutDefault((float) ($needs[$line['thing']] ?? 0.0), (int) ($source['gives'] ?? 0))),
                        ($piece[$line['thing']] ?? 0) > 0 ? __('Pins', 'taxmod-manufacturing') : ($this->units[$line['thing']] ?? '')),
                    $this->status('free', ($source['whole'] ?? false) ? __('Single strips', 'taxmod-manufacturing') : __('cut to length', 'taxmod-manufacturing')),
                    $this->rowAction(self::PICK, 'cut:' . $key, ListPage::ICON_TRANSFER, ($source['whole'] ?? false) ? __('Reserve single strips for the position', 'taxmod-manufacturing') : __('Cut to length and transfer into the container', 'taxmod-manufacturing'))
                        . $this->splitLink((int) $source['thing'], (int) $source['lot'], (int) $source['place']),
                ];
            }

            foreach ($stand[$line['thing']] ?? [] as $other => $there) {
                $rows[] = $this->substituteRow($order, $other, (int) $order->box, $there, $line['missing'], $first[$line['thing']] ?? 0, $labels, $this->service->deviationOf($line['thing'], $other), $line['thing']);
            }

            foreach ($away[$line['thing']] ?? [] as $other => $at) {
                foreach ($at as $place => $there) {
                    $rows[] = $this->substituteRow($order, $other, (int) $place, $there, $line['missing'], $first[$line['thing']] ?? 0, $labels, $this->service->deviationOf($line['thing'], $other), $line['thing']);
                }
            }

            foreach ($last as $source) {
                $rows[] = $this->sourceRow($order, $source, $labels, $piece[$line['thing']] ?? 0, $line['thing'], $pieces[$line['thing']] ?? []);
            }

            // Stefan 13.12. «Spalte für die Bezeichnungen auf der Platine … ganz vorne»: R1, R2 … in their own first column,
            // on the material's row only; its places below leave it empty.
            for ($i = $from; $i < count($rows); $i++) {
                array_splice($rows[$i], 1, 0, [$i === $from ? $this->designators($refs[$line['thing']] ?? []) : '']);
            }

            // Stefan 20.11. 20:57 «die Bestandszeilen immer in der gleichen Farbe wie die Position»: the stripes go per material
            // with its places, not per row; every other group carries the band mark the stylesheet colours.
            for ($i = $from; $band % 2 === 1 && $i < count($rows); $i++) {
                $rows[$i][0] = '<span class="taxmod-mf-band" hidden></span>' . $rows[$i][0];
            }
        }

        $num     = \Taxmod\WordPress\Draw\GridMarkup::NUMBER;
        // e2e 13.12. (0.0.221, 1338 px: 672 px frame): the headers break at fixed syllables (soft hyphens in the text) — the test
        // browser has no hyphenation dictionary, so `hyphens: auto` left whole words and the table kept 874 px.
        $columns = [
            [''],
            [__("Fit\u{AD}ting", 'taxmod-manufacturing')],
            // Stefan 20.11. 23:29 «eine eigene Spalte für Platz»: the material and where it lies, each in its own column.
            [__("Mate\u{AD}rial", 'taxmod-manufacturing')],
            [__("Storage\u{AD} place", 'taxmod-manufacturing')],
            [__('Demand', 'taxmod-manufacturing'), $num],
            [__("In con\u{AD}tainer", 'taxmod-manufacturing'), $num],
            [__("Re\u{AD}served", 'taxmod-manufacturing'), $num],
            [__('Missing', 'taxmod-manufacturing'), $num],
            [__("Stock at\u{AD} place", 'taxmod-manufacturing'), $num],
            [__('Quantity', 'taxmod-manufacturing')],
            [__('Status', 'taxmod-manufacturing')],
            [''],
        ];

        wp_enqueue_script('taxmod-mf-assign', $this->asset('assets/assign.js'), [], $this->version(), true);
        wp_enqueue_script('taxmod-mf-page', $this->asset('assets/manufacturing.js'), [], $this->version(), true);
        wp_enqueue_style('taxmod-mf-page', $this->asset('assets/manufacturing.css'), [], $this->version());

        return '<div class="taxmod-mf-pick">'
            . '<h3 class="taxmod-mf-printonly">' . esc_html(sprintf(__('Pick list · %s', 'taxmod-manufacturing'), $order->label)) . '</h3>'
            . '<div class="taxmod-mf-noprint">' . $this->bar($order, $lines, $labels, $canPick, $canPick ? $this->round($order, $demand, $labels) : '') . '</div>'
            . ($canPick ? '' : '<p class="description">' . esc_html__('The stock does not deliver the storage places and transfers yet; the list only shows what is missing.', 'taxmod-manufacturing') . '</p>')
            // Live-Check 38 (1137 px, 85724): the table was 1058 px wide in 701 px; it scrolls in its own frame and the row
            // buttons stay pinned at the right edge, so «Zuweisen» and «Umbuchen» are always in sight.
            . '<div class="taxmod-mf-staging-frame">' . Table::plain($columns, $rows, '', 'taxmod-mf-staging') . '</div>'
            . ($canPick ? $this->cutting($lines, $pieces, $labels) : '')
            . '<p class="description taxmod-mf-noprint">' . esc_html__('Per material: demand = pieces × quantity per piece, not yet built in. Missing = demand − in container − reserved. Below, the storage places: tick rows, choose an action, run it. «Quantity» is what the action takes; reserved quantities are changed via «Lift reservation» and reserving again.', 'taxmod-manufacturing') . '</p>'
            . '</div>';
    }

    /**
     * The one bar (D-1403): the acts on ticked rows as choices of the bulk selection; reordering and printing act on the page
     * and stand as buttons in the same row (architecture 16.11.).
     *
     * @param list<array{thing: int, sources: list<array{kind: string, quantity: float}>}> $lines
     * @param array<int, string> $labels
     */
    private function bar(BuildOrder $order, array $lines, array $labels, bool $canPick, string $round = ''): string
    {
        // Nacht-Review 12.12. (fertigung-b 34): the printer icon of the building blocks beside the word.
        $print = ListPage::button(__('Print', 'taxmod-manufacturing'), attributes: ['type' => 'button', 'data-taxmod-mf-print' => '', 'title' => __('Print pick list', 'taxmod-manufacturing')], icon: ListPage::ICON_PRINT);

        if (! $canPick) {
            return Bar::buttons([$print]);
        }

        $list = '';

        foreach ($lines as $line) {
            foreach ($line['sources'] as $source) {
                // Stefan 07.12.: what purchasing holds already is not asked for again.
                $open = $source['kind'] === 'none' ? $source['quantity'] - $this->held($line['thing']) : 0.0;

                if ($open > 1e-9) {
                    $list .= '<li>' . esc_html($this->countText($open, $line['thing']) . ' × ' . ($labels[$line['thing']] ?? '#' . $line['thing'])) . '</li>';
                }
            }
        }

        $reorder = $list !== '' && $this->service->canReorder()
            ? '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-mf-inline">' . wp_nonce_field($this->nonce, '_wpnonce', true, false)
                . $this->hidden(['action' => $this->action, 'order' => (string) $order->id, 'tab' => $this->tab])
                . ListPage::dialogAction('taxmod-mf-reorder-' . $order->id, __('Reorder missing items', 'taxmod-manufacturing'), sprintf(__('Reorder missing items: %s', 'taxmod-manufacturing'), $order->label),
                    '<p>' . esc_html__('Whatever lies at no storage place goes into purchasing as new demand. You choose pack size and supplier there.', 'taxmod-manufacturing') . '</p><ul>' . $list . '</ul>',
                    'do', 'reorder', __('Create demand', 'taxmod-manufacturing'))
                . '</form>'
            : '';

        $reserving = $this->service->canReserve();
        $releasing = $this->service->canRelease();
        // Live-Check 38 (3): the count names the materials shown, not their place rows («1 Zeile» at two materials).
        $rows      = count($lines);

        $switch = $this->foreignSwitch($order);

        return Bar::bulk(self::FORM, $this->nonce, array_filter([
            self::PICK    => $this->boxless ? '' : __('Transfer into the container', 'taxmod-manufacturing'),
            self::RESERVE => $reserving ? __('Reserve', 'taxmod-manufacturing') : '',
            self::RELEASE => $releasing ? __('Lift reservation', 'taxmod-manufacturing') : '',
            LaterSection::DEFER  => $this->service->canDefer() ? __('Fit later', 'taxmod-manufacturing') : '',
            LaterSection::REFILL => $this->service->canDefer() ? __('Fit now after all', 'taxmod-manufacturing') : '',
            // D-1737: the way back for the ticked rows of an alternative.
            self::FORGET  => $this->service->canRemember() ? __('No longer keep as alternative', 'taxmod-manufacturing') : '',
            // Stefan 10.12.: «Bedarf anmelden» taken back for the ticked materials while nothing is ordered yet.
            self::WITHDRAW => $this->service->canWithdraw() ? __('Withdraw demand', 'taxmod-manufacturing') : '',
        ]), sprintf(_n('%d material', '%d materials', $rows, 'taxmod-manufacturing'), $rows), '<div class="alignleft actions">' . $switch . ' ' . $reorder . ' ' . $round . ' ' . $print . '</div>', false)
            . $this->hidden(['order' => (string) $order->id, 'tab' => $this->tab], self::FORM);
    }

    /**
     * @param array{thing: int, needed: float, box: float, reserved: float, missing: float} $line
     * @param array<int, string> $labels
     * @param list<string> $refs
     * @param array<int, int> $base position → material of the parts list
     * @return list<string>
     */
    /** @var array<int, array<int, float>> thing → other order → pieces it was given in the box (D-1582) */
    private array $takers = [];

    /** @var array<int, true> D-1652: materials of positions fitted later */
    private array $later = [];

    /** @var array<int, array{now?: list<string>, later?: list<string>}> material → its positions as `assembly:position` */
    private array $picks = [];

    /** @var list<int> e2e 13.12.: the bare boards' materials, always the first lines */
    private array $boards = [];

    /** @var array<int, array{announced: float, drafted: float, ordered: float}> Stefan 07.12.: thing → what purchasing holds for the order */
    private array $supply = [];

    /** @var array<int, true> Prüftor 28.12.: missing materials with a stand-in ready — yellow, not counted as missing in the head. */
    private array $possible = [];

    /** @return array<int, true> the missing materials with a stand-in ready, after {@see render()} */
    public function standInPossible(): array
    {
        return $this->possible;
    }

    /** @var array<int, list<string>> strip → the pieces cut from it, «J2 2×10» (Stefan 02.01.2027) */
    private array $cutPieces = [];

    /** @var array<int, list<string>> breakaway strip → designators using it whole, without «Polzahl» (Stefan 02.01.2027) */
    private array $wholeStrip = [];

    /** @var array<int, int> line material → the piece the parts list asks for ({@see Staging::bomPieces()}) */
    private array $bomPieces = [];

    /** Stefan 22.11. (Atari): «davon 2 für Auftrag 68478» — why what lies in the box is not this order's. */
    private function takenBy(int $thing): string
    {
        $parts = [];

        foreach ($this->takers[$thing] ?? [] as $other => $pieces) {
            if ($pieces > 0.0) {
                // Nacht-Review 12.12. (fertigung-b 15): the other order is a reference, so it opens its page.
                /* translators: 1: pieces, 2: the order they are given to (a link) */
                $parts[] = sprintf(esc_html__('%1$s for order %2$s', 'taxmod-manufacturing'), esc_html($this->count($pieces)), OrdersPage::linkTo((new OrdersPage($this->service))->url(['auftrag' => (int) $other]), (string) $other));
            }
        }

        return $parts === [] ? '' : '<br><span class="description">' . sprintf(esc_html__('in the container, but assigned: %s', 'taxmod-manufacturing'), implode(', ', $parts)) . '</span>';
    }

    /** @param list<string> $refs the material's reference designators (R1, R2 …) */
    private function designators(array $refs): string
    {
        return $refs === [] ? '' : '<span class="taxmod-mf-refs">' . esc_html(implode(', ', $refs)) . '</span>';
    }

    private function materialRow(BuildOrder $order, array $line, array $labels, int $position, array $base): array
    {
        $covered = $line['missing'] <= 1e-9;
        $status  = $line['needed'] <= 0.0
            ? $this->status('info', isset($this->later[$line['thing']]) ? __('fit later', 'taxmod-manufacturing') : __('no longer needed', 'taxmod-manufacturing'))
            : ($covered ? $this->status('ok', __('covered', 'taxmod-manufacturing')) : $this->supplyStatus($line['thing'], $line['missing']));

        return [
            $this->deferTick($line['thing']),
            // Live-Check 37 (1137 px): the note why the box lacks it stands under the material, where text wraps; in the number
            // column it widened the table past the screen and pushed the row buttons out of sight.
            '<strong>' . $this->part($this->bomPieces[$line['thing']] ?? $line['thing'], $labels, $order) . '</strong>'
                . $this->fromStrip($line['thing'], $labels, $order)
                . $this->piecesText($line['thing'])
                . (isset($this->alternativeOf[$line['thing']]) ? '<br><span class="description">' . sprintf(
                    /* translators: %s: the parts list's material */
                    esc_html__('Alternative to %s', 'taxmod-manufacturing'),
                    $this->part($this->alternativeOf[$line['thing']], $labels, $order)
                ) . '</span>' : '')
                . ($line['missing'] > 1e-9 ? $this->takenBy($line['thing']) : ''),
            '',
            '<strong>' . $this->counted($line['needed'], $line['thing']) . '</strong>',
            $this->counted($line['box'], $line['thing']),
            $this->counted($line['reserved'], $line['thing']),
            '<strong>' . $this->counted($line['missing'], $line['thing']) . '</strong>',
            '',
            '',
            $status,
            $this->announce($order, $line['thing'], $line['missing'], $labels, Staging::freeThere($line)) . $this->chooser($order, $line['thing'], $position, $labels, $line['missing'], $base) . $this->deferForm($order, $line['thing'])
                . $this->waysBack($line)
                . (isset($this->alternativeOf[$line['thing']]) && $this->service->canRemember()
                    ? ' ' . $this->rowAction(self::FORGET, $this->alternativeOf[$line['thing']] . ':' . $line['thing'], ListPage::ICON_UNDO, __('No longer keep as alternative', 'taxmod-manufacturing'))
                    : ''),
        ];
    }

    /**
     * F56, Stefan 19.12. «ein Button in der Fertigung, hinter jeder Position, die schon abgedeckt ist; vorher braucht es den Button
     * nicht»: the material row's ways back once something covers it — «Bedarf zurücknehmen» while registered or in a supplier's
     * draft (D-1611), «Reservierung aufheben» for every reservation of the material (in the container or at its place).
     *
     * @param array{thing: int, sources: list<array{kind: string, thing: int, place: ?int, line: int}>} $line
     */
    private function waysBack(array $line): string
    {
        $stages = $this->supply[$line['thing']] ?? ['announced' => 0.0, 'drafted' => 0.0, 'ordered' => 0.0];
        $out    = '';

        if ($stages['announced'] + $stages['drafted'] > 1e-9 && $this->service->canWithdraw()) {
            $out .= ' ' . $this->rowAction(self::WITHDRAW, (string) $line['thing'], ListPage::ICON_UNDO, __('Withdraw demand: registered and in order, as long as not ordered', 'taxmod-manufacturing'),
                __('Withdraw demand? The position is removed from the demand and from supplier drafts, together with the item no. and quantity entered there. «Register demand» creates it again.', 'taxmod-manufacturing'));
        }

        $keys = [];

        foreach ($line['sources'] as $source) {
            if (($source['kind'] === 'reserved' || $source['kind'] === 'reserved_box') && $source['line'] > 0) {
                $keys[] = 'res:' . $source['line'] . ':' . $source['thing'] . ':' . (int) $source['place'];
            }
        }

        if ($keys !== [] && $this->service->canRelease()) {
            $out .= ' ' . $this->rowAction(self::RELEASE, implode(',', array_unique($keys)), 'unlock', __('Lift every reservation of this material', 'taxmod-manufacturing'));
        }

        return $out;
    }

    /** Stefan 07.12.: what purchasing holds for the order of this material — announced, in a supplier's draft, ordered. */
    private function held(int $thing): float
    {
        $stages = $this->supply[$thing] ?? ['announced' => 0.0, 'drafted' => 0.0, 'ordered' => 0.0];

        return $stages['announced'] + $stages['drafted'] + $stages['ordered'];
    }

    /**
     * Stefan 07.12. «das ist da, das ist noch nicht zugewiesen … später dann ist es bestellt. Das würde ich hier gerne sehen»:
     * the missing quantity split into its stages — announced (in a demand), in a supplier's draft, ordered, and what is still
     * open — each linked to its tab in purchasing. What came in is reserved for the order and counts as «reserviert» above.
     */
    private function supplyStatus(int $thing, float $missing): string
    {
        $stages = $this->supply[$thing] ?? ['announced' => 0.0, 'drafted' => 0.0, 'ordered' => 0.0];
        $url    = static fn (string $tab): string => class_exists(\TaxmodStock\WordPress\Admin\PurchasePage::class) ? \TaxmodStock\WordPress\Admin\PurchasePage::url(['tab' => $tab]) : '';
        $chip   = function (string $kind, string $text, string $tab) use ($url): string {
            $link = $url($tab);

            // Nacht-Review 12.12. (fertigung-b 16): through the renderer — purchasing is another area (D-1680).
            return $link === '' ? $this->status($kind, $text) : \Taxmod\WordPress\Admin\Link::to($link, $text, 'taxmod-mf-status taxmod-mf-status-' . $kind);
        };
        $out    = [];

        if ($stages['ordered'] > 1e-9) {
            $out[] = $chip('info', sprintf(__('ordered %s', 'taxmod-manufacturing'), $this->countText($stages['ordered'], $thing)), 'bestellt');
        }

        if ($stages['drafted'] > 1e-9) {
            $out[] = $chip('info', sprintf(__('in order %s', 'taxmod-manufacturing'), $this->countText($stages['drafted'], $thing)), 'bestellen');
        }

        if ($stages['announced'] > 1e-9) {
            $out[] = $chip('info', sprintf(__('registered %s', 'taxmod-manufacturing'), $this->countText($stages['announced'], $thing)), 'bedarf');
        }

        $open = $missing - $this->held($thing);

        if ($open > 1e-9) {
            // Prüftor 28.12.: a stand-in lies ready — yellow «fehlt · Ersatz möglich»; green only once it is assigned.
            $out[] = isset($this->possible[$thing])
                ? $this->status('maybe', sprintf(__('missing %s · replacement possible', 'taxmod-manufacturing'), $this->countText($open, $thing)))
                : $this->status('warn', sprintf(__('missing %s', 'taxmod-manufacturing'), $this->countText($open, $thing)));
        }

        return implode('<br>', $out);
    }

    /**
     * Stefan 07.12. «wenn ich da nichts gefunden habe … würde ich jetzt einfach hier einen Button erwarten, Bedarf anmelden»:
     * the row's own act, for what is missing and not yet held by purchasing, with the order as Bezug — also where free stock
     * lies, which is then only named beneath (Stefan 02.01.2027).
     *
     * @param array<int, string> $labels
     */
    private function announce(BuildOrder $order, int $thing, float $missing, array $labels, float $free = 0.0): string
    {
        $open = $missing - $this->held($thing);

        if ($open <= 1e-9 || ! $this->service->canReorder()) {
            return '';
        }

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-mf-noprint taxmod-mf-inline">' . wp_nonce_field($this->nonce, '_wpnonce', true, false)
            . $this->hidden(['action' => $this->action, 'order' => (string) $order->id, 'tab' => $this->tab, 'do' => 'reorder', 'thing' => (string) $thing])
            /* translators: 1: quantity, 2: material */
            . ListPage::iconButton('cart', sprintf(__('Register demand: %1$s × %2$s', 'taxmod-manufacturing'), $this->countText($open, $thing), $labels[$thing] ?? '#' . $thing), '', '', '', '', primary: true)
            . '</form>'
            // Stefan 02.01.2027: free stock is only a hint — the demand can still be registered, that stock may be meant for something else.
            . ($free > 1e-9 ? '<br><span class="description">' . esc_html(sprintf(
                /* translators: %s: quantity */
                __('%s lie free in stock — demand can still be registered.', 'taxmod-manufacturing'),
                $this->countText($free, $thing)
            )) . '</span>' : '');
    }

    /**
     * D-1652: the material row's «Später bestücken» — all its positions at once — and, once they are «später», «Doch jetzt
     * bestücken». Nothing is finished in «Bereitstellung», so the way back books nothing.
     */
    private function deferForm(BuildOrder $order, int $thing): string
    {
        if (! $this->service->canDefer()) {
            return '';
        }

        $now   = $this->picks[$thing]['now'] ?? [];
        $later = $this->picks[$thing]['later'] ?? [];
        [$picks, $action, $icon, $label] = $now !== []
            ? [$now, LaterSection::DEFER, 'clock', __('Fit later: does not block Done and Test, no longer missing', 'taxmod-manufacturing')]
            : [$later, LaterSection::REFILL, 'undo', __('Fit now after all', 'taxmod-manufacturing')];

        if ($picks === []) {
            return '';
        }

        // The bulk choice (D-1403) reads the ticked material's positions from these, in the bar's form.
        $bulk = '';

        foreach (['defer' => $now, 'undefer' => $later] as $map => $list) {
            foreach ($list as $pick) {
                $bulk .= '<input type="hidden" name="' . esc_attr($map . '[' . $thing . '][]') . '" value="' . esc_attr($pick) . '" form="' . esc_attr(self::FORM) . '">';
            }
        }

        $fields = '';

        foreach ($picks as $pick) {
            $fields .= '<input type="hidden" name="pick[]" value="' . esc_attr($pick) . '">';
        }

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-mf-noprint taxmod-mf-inline">' . wp_nonce_field($this->nonce, '_wpnonce', true, false)
            . $this->hidden(['order' => (string) $order->id, 'tab' => $this->tab]) . $fields
            . ListPage::iconButton($icon, $label, '', 'action', $action) . '</form>' . $bulk;
    }

    /**
     * Stefan 10.12.: the materials {@see self::WITHDRAW} acts on — the row's own, or the ticked rows «an keinem Lagerort» and
     * material rows.
     *
     * @param list<mixed> $selected
     * @return list<int>
     */
    public static function withdrawThings(string $row, array $selected): array
    {
        if ($row !== '') {
            return array_values(array_filter([absint($row)]));
        }

        $things = [];

        foreach ($selected as $key) {
            $key = is_scalar($key) ? (string) $key : '';

            foreach ([self::NEED, LaterSection::MATERIAL] as $prefix) {
                if (str_starts_with($key, $prefix) && absint(substr($key, strlen($prefix))) > 0) {
                    $things[] = absint(substr($key, strlen($prefix)));
                }
            }
        }

        return array_values(array_unique($things));
    }

    /** D-1652, Prüftor 02.12. «einzeln UND als Mehrfachaktion»: the material row's tick for «Später bestücken» in the bar. */
    private function deferTick(int $thing): string
    {
        if (! $this->service->canDefer() || ($this->picks[$thing] ?? []) === []) {
            return '';
        }

        return ListPage::field(InputKind::Tick, 'selected[]', LaterSection::MATERIAL . $thing, ['form' => self::FORM]);
    }

    /**
     * @param array{kind: string, thing: int, place: ?int, there: float, quantity: float, line: int, position: int} $source
     * @param array<int, string> $labels
     * @param array<int, int> $cuts D-1535 (P1): pins per piece → pieces of all this material's lengths
     * @return list<string>
     */
    private function sourceRow(BuildOrder $order, array $source, array $labels, int $piece, int $material, array $cuts = []): array
    {
        $place = $source['place'] === null ? '—' : $this->where((int) $source['place'], $labels);
        // D-1737: a source of an alternative names the parts list's material it stands for; its way back is on the row and in the bulk choice.
        $altOf = $source['thing'] !== $material && in_array($source['thing'], $this->allowed[$material] ?? [], true) ? $material
            : ($source['thing'] === $material ? ($this->alternativeOf[$material] ?? 0) : 0);
        $name  = $source['thing'] !== $material ? $this->part($source['thing'], $labels, $order, true) . ' ' . ($altOf > 0 ? esc_html__('(alternative)', 'taxmod-manufacturing') : esc_html__('(replacement)', 'taxmod-manufacturing')) : '';
        $forget = $altOf > 0 && $this->service->canRemember() && $source['kind'] !== 'none'
            ? ' ' . $this->rowAction(self::FORGET, $altOf . ':' . $source['thing'], ListPage::ICON_UNDO, __('No longer keep as alternative', 'taxmod-manufacturing'))
            : '';

        if ($source['kind'] === 'blocked') {
            return $this->blockedRow($source, $labels, $place);
        }

        if ($source['kind'] === 'none') {
            $stages = $this->supply[$source['thing']] ?? ['announced' => 0.0, 'drafted' => 0.0, 'ordered' => 0.0];
            // Stefan 10.12. «dann sollte das nicht zugewiesen verschwinden und ein wartet auf Lieferung bekommen».
            $status = $this->held($source['thing']) + 1e-9 >= $source['quantity']
                ? $this->status('info', __('awaiting delivery', 'taxmod-manufacturing'))
                : $this->status('warn', __('not assigned', 'taxmod-manufacturing'));
            // Stefan 10.12.: the way back of «Bedarf anmelden» while it is only announced or in a draft (D-1611).
            $back   = $stages['announced'] + $stages['drafted'] > 1e-9 && $this->service->canWithdraw();

            return [$back ? ListPage::field(InputKind::Tick, 'selected[]', self::NEED . $source['thing'], ['form' => self::FORM]) : '', '',
                '<span class="taxmod-mf-source">' . esc_html__('at no storage place', 'taxmod-manufacturing') . '</span>', '', '', '', '', '',
                $this->counted((float) $source['quantity'], (int) $source['thing']), $status,
                $back ? $this->rowAction(self::WITHDRAW, (string) $source['thing'], ListPage::ICON_UNDO, __('Withdraw demand: registered and in order, as long as not ordered', 'taxmod-manufacturing'),
                    __('Withdraw demand? The position is removed from the demand and from supplier drafts, together with the item no. and quantity entered there. «Register demand» creates it again.', 'taxmod-manufacturing')) : ''];
        }

        $held = $source['kind'] === 'reserved' || $source['kind'] === 'reserved_box';
        $key  = $source['kind'] === 'free' || $source['kind'] === 'foreign'
            ? $source['thing'] . ':' . (int) $source['place']
            : 'res:' . $source['line'] . ':' . $source['thing'] . ':' . (int) $source['place'];

        return [
            ListPage::field(InputKind::Tick, 'selected[]', $key, ['form' => self::FORM]),
            $name === '' ? '' : '<span class="taxmod-mf-source">' . $name . '</span>',
            $place,
            '', '', '', '',
            $this->counted((float) $source['there'], (int) $source['thing'], $piece > 0),
            // Stefan 30.11. 19:29 «trotz reserviert ist das mengen feld noch offen?»: a reservation's quantity is shown, not
            // edited; it is changed by «Reservierung aufheben» and reserving anew. The hidden field carries it for «Umbuchen».
            ($held ? $this->shownQuantity('qty[' . $key . ']', $this->stored($source['quantity']),
                $piece > 0 ? __('Pins', 'taxmod-manufacturing') : ($this->units[$source['thing']] ?? ''))
            : $this->quantity('qty[' . $key . ']', $this->stored($source['quantity']),
                $piece > 0 ? __('Pins', 'taxmod-manufacturing') : ($this->units[$source['thing']] ?? '')))
                . ($piece > 0 ? '<input type="hidden" form="' . self::FORM . '" name="piece[' . esc_attr($key) . ']" value="' . esc_attr((string) $piece) . '">' : '')
                . ($cuts !== [] && $source['kind'] !== 'reserved' && $source['kind'] !== 'reserved_box' ? '<input type="hidden" form="' . self::FORM . '" name="cuts[' . esc_attr($key) . ']" value="' . esc_attr(self::cutsText($cuts)) . '">' : '')
                . ($source['position'] > 0 ? '<input type="hidden" form="' . self::FORM . '" name="position[' . esc_attr($key) . ']" value="' . esc_attr((string) $source['position']) . '">' : '')
                . ($forget !== '' ? '<input type="hidden" form="' . self::FORM . '" name="altof[' . esc_attr($key) . ']" value="' . esc_attr((string) $altOf) . '">' : ''),
            match ($source['kind']) {
                'reserved'     => $this->status('ok', __('reserved', 'taxmod-manufacturing')),
                'reserved_box' => $this->status('ok', __('reserved, in the container', 'taxmod-manufacturing')),
                // D-1601: another project's box — it can be booked over, it is not reserved for this order.
                'foreign'      => $this->status('info', __('other project, transfer only', 'taxmod-manufacturing')),
                default        => $this->status('info', (int) $source['place'] === (int) $order->box ? __('free, in the container', 'taxmod-manufacturing') : __('free', 'taxmod-manufacturing')),
            },
            // Stefan 20.11. 20:39: «da ist dann kein Button, was man machen könnte» — per found place: take it for the order
            // (a reservation, it stays where it lies) or take it and book it into the box; the bulk choice keeps doing both for many.
            match ($source['kind']) {
                // Stefan 19.12. «taster ist im gebinde aber er will immer noch umbuchen?»: free stock in the order's own box is
                // only reserved, never transferred into the box it already lies in.
                'free'     => (int) $source['place'] === (int) $order->box
                    ? ($this->service->canReserve() ? $this->rowAction(self::RESERVE, $key, 'paperclip', __('Reserve (already in the container)', 'taxmod-manufacturing')) : '')
                    : ($this->service->canReserve() ? $this->rowAction(self::RESERVE, $key, 'paperclip', __('Reserve (stays at the storage place)', 'taxmod-manufacturing')) . ' ' : '')
                    . $this->pickAction($key, __('Assign and transfer into the container', 'taxmod-manufacturing')),
                'foreign'  => $this->pickAction($key, __('Transfer from the other project into the container', 'taxmod-manufacturing')),
                // Stefan 30.11. 19:29 «reservierung entfernen für positionen die nicht im gebinde sind fehlt».
                'reserved' => $this->pickAction($key, __('Transfer into the container', 'taxmod-manufacturing'))
                    . ($this->service->canRelease() ? ' ' . $this->rowAction(self::RELEASE, $key, ListPage::ICON_UNDO, __('Lift reservation', 'taxmod-manufacturing')) : ''),
                // F56: a reservation in the container has its way back on the row as well.
                // Stefan 19.12. «dann sollte der Umbuchen-Button zu sehen sein»: out of the container again, in the stock.
                'reserved_box' => ($this->service->canRelease() ? $this->rowAction(self::RELEASE, $key, ListPage::ICON_UNDO, __('Lift reservation', 'taxmod-manufacturing')) : '')
                    . (($move = $this->service->transferUrl($source['thing'])) === null ? '' : ' ' . ListPage::iconLink(ListPage::ICON_TRANSFER, __('Transfer out of the container (in the stock)', 'taxmod-manufacturing'), $move)),
                default    => '',
            } . $forget,
        ];
    }

    /**
     * Stefan 23.12. «einer der Posten gesperrt ist, aber … steht da frei» (order 141164, lot 138191 «ungetestet»): stock in a
     * blocked lot is shown with its reason and lot, without a tick or a quantity — every booking refuses it (D-1342). Its way
     * on is the test result in the stock module's «Test» list.
     *
     * @param array{thing: int, place: ?int, there: float, lots?: list<array{lot: int, quantity: float, reason: string, note?: string}>} $source
     * @param array<int, string> $labels
     * @return list<string>
     */
    private function blockedRow(array $source, array $labels, string $place): array
    {
        $lots    = $source['lots'] ?? [];
        $notes   = array_values(array_unique(array_filter(array_map(static fn (array $lot): string => ($lot['reason'] ?? '') === 'blocked' ? (string) ($lot['note'] ?? '') : '', $lots))));
        // Stage 2.0: a lot blocked with a reason (Sperrgrund) says it; a test result does not release it.
        $why     = $notes !== []
            ? sprintf(/* translators: %s: the block reasons */ __('blocked: %s', 'taxmod-manufacturing'), implode(', ', $notes))
            : (in_array('untested', array_column($lots, 'reason'), true) ? __('blocked: untested', 'taxmod-manufacturing') : __('blocked: test pending', 'taxmod-manufacturing'));
        $names   = implode(', ', array_map(fn (array $lot): string => $this->lot($source['thing'], $lot['lot']), $lots));
        $test    = $notes !== [] && count($notes) === count($lots) ? null : $this->service->testListUrl();

        return ['', '<span class="taxmod-mf-source">' . $names . '</span>', $place, '', '', '', '', $this->counted((float) $source['there'], (int) $source['thing']), '',
            $this->status('warn', $why),
            $test === null ? '' : ListPage::iconLink('yes-alt', __('Release by a test result (Goods in › Test)', 'taxmod-manufacturing'), $test)];
    }

    /**
     * D-1601, Stefan 30.11. «dann übernehme ich das Material … dann erscheint das da in der Position und dann kann ich sagen,
     * reservieren oder umbuchen», 19:34 «ein Bestand besteht ja aus Material, Ort»: the stock just taken (its place, or every
     * place when only the material came) under the line of its position as ordinary rows, with the quantity chosen — each with
     * «Reservieren» and «Umbuchen», another project's box with «Umbuchen» only. Places the line already offers are left out.
     *
     * @param list<array{thing: int, needed: float, box: float, reserved: float, missing: float, sources: list<array{kind: string, thing: int, place: ?int, there: float, quantity: float, line: int, position: int}>}> $lines
     * @param array<int, list<array{position: int, thing: int}>> $demand
     * @param array{0?: int, 1?: int, 2?: int, 3?: float} $take
     * @return array<int, list<array{kind: string, thing: int, place: ?int, there: float, quantity: float, line: int, position: int}>> line's material → sources
     */
    private function taken(BuildOrder $order, array $demand, array $lines, array $take): array
    {
        [$position, $thing, $chosen, $amount] = [(int) ($take[0] ?? 0), (int) ($take[1] ?? 0), (int) ($take[2] ?? 0), (float) ($take[3] ?? 0.0)];

        if ($thing === 0 || ! $this->service->canPick()) {
            return [];
        }

        $base = 0;

        foreach ($demand as $rows) {
            foreach ($rows as $row) {
                $base = $row['position'] === $position ? $row['thing'] : $base;
            }
        }

        $target = null;

        foreach ($lines as $line) {
            if ($line['thing'] === ($base ?: $thing)) {
                $target = $line;
            }
        }

        if ($target === null) {
            return [];
        }

        $shown   = array_map(static fn (array $s): string => $s['thing'] . ':' . (int) $s['place'], $target['sources']);
        $foreign = $this->service->foreignBoxes($order->box);
        $out     = [];

        // Stefan 01.12. 08:36: the picker offers the project's places too (`within`, D-1582); the taken row reads the same source,
        // or a stock chosen there finds no place and the row stays empty.
        // D-1582: like the picker, an order of a project may take what lies in its own box too.
        $project = $this->service->projectOfBox($order->box);

        foreach ($this->service->placesOf([$thing], $project > 0 ? 0 : (int) $order->box, $project)[$thing] ?? [] as $place => $there) {
            if (($chosen === 0 || $place === $chosen) && ! in_array($thing . ':' . $place, $shown, true)) {
                $out[$target['thing']][] = ['kind' => in_array($place, $foreign, true) ? 'foreign' : 'free', 'thing' => $thing, 'place' => $place,
                    'there' => $there, 'quantity' => min($amount > 0.0 ? $amount : max($target['missing'], 0.0), $there), 'line' => 0, 'position' => $position];
            }
        }

        return $out;
    }

    /**
     * D-1539, Stefan 20.11. 21:23 «natürlich sollte es möglich sein Ersatzprodukte zu wählen»: another material of the same
     * kind that lies in the box. Taking it reserves it there for the position (D-1387), so the position counts with it; the
     * parts list stays as it is.
     *
     * @param array<int, string> $labels
     * @return list<string>
     */
    /** @param array{have: string, want: string}|null $deviation D-1619 F2: how a near stand-in differs; null for the same key values */
    private function substituteRow(BuildOrder $order, int $thing, int $place, float $there, float $missing, int $position, array $labels, ?array $deviation = null, int $for = 0): array
    {
        $key   = $thing . ':' . $place;
        $where = $place === (int) $order->box ? esc_html__('in the container', 'taxmod-manufacturing') : $this->where($place, $labels);
        // D-1737: an alternative the parts list names is no stand-in; it says so and can be forgotten, a stand-in remembered.
        $named = $for > 0 && in_array($thing, $this->allowed[$for] ?? [], true);
        // D-1619 F2, Stefan 01.12. «Vorschlag ja … muss am Ende der Benutzer entscheiden»: a near stand-in says how it differs.
        $mark  = $named ? esc_html__('(alternative)', 'taxmod-manufacturing') : ($deviation === null || $deviation['have'] === '' ? esc_html__('(replacement)', 'taxmod-manufacturing')
            /* translators: 1: the stand-in's value, 2: the missing material's value, e.g. «250 mA statt 200 mA» */
            : esc_html(sprintf(__('(replacement: %1$s instead of %2$s)', 'taxmod-manufacturing'), $deviation['have'], $deviation['want'])));
        $alt   = $for > 0 && $this->service->canRemember()
            ? ($named
                ? $this->rowAction(self::FORGET, $for . ':' . $thing, ListPage::ICON_UNDO, __('No longer keep as alternative', 'taxmod-manufacturing'))
                : $this->rowAction(self::REMEMBER, $for . ':' . $thing, 'star-empty', __('Note as alternative: allowed at all positions with this material', 'taxmod-manufacturing')))
            : '';

        return [
            '',
            '<span class="taxmod-mf-source">' . $this->part($thing, $labels, $order, true) . ' ' . $mark . '</span>',
            $where,
            '', '', '', '',
            $this->counted((float) $there, $thing),
            $this->quantity('qty[' . $key . ']', $this->stored(min($missing, $there)), $this->units[$thing] ?? '')
                . ($position > 0 ? '<input type="hidden" form="' . self::FORM . '" name="position[' . esc_attr($key) . ']" value="' . esc_attr((string) $position) . '">' : ''),
            $this->status('info', $named ? __('Alternative', 'taxmod-manufacturing') : __('Replacement possible', 'taxmod-manufacturing')),
            $this->rowAction(self::RESERVE, $key, 'paperclip', $named ? __('Assign alternative', 'taxmod-manufacturing') : __('Assign as replacement', 'taxmod-manufacturing')) . $alt,
        ];
    }

    /**
     * One row's act as an icon square (D-1500): it submits the bulk form with its own choice and names its row in the address,
     * so the row counts whether it is ticked or not and its «Menge» is what is taken.
     */
    /** Stage 1.4: «Umbuchen» into the container — greyed out with its reason where the order builds without one. */
    private function pickAction(string $key, string $label): string
    {
        return $this->boxless
            ? ListPage::iconButton(ListPage::ICON_TRANSFER, $label, disabled: __('The order builds without a container: reserve the part, it is used up where it lies.', 'taxmod-manufacturing'))
            : $this->rowAction(self::PICK, $key, ListPage::ICON_TRANSFER, $label);
    }

    private function rowAction(string $action, string $key, string $icon, string $label, string $confirm = ''): string
    {
        // Review 10.12.: an act that removes something elsewhere asks first, in the shared dialog (D-1186).
        $asks = $confirm === '' ? [] : ['data-taxmod-confirm' => $confirm];

        if ($confirm !== '') {
            ListPage::confirm($confirm);
        }

        return ListPage::iconButton($icon, $label, '', 'action', $action, self::FORM, formAction: add_query_arg('row', rawurlencode($key), admin_url('admin-post.php')), attributes: $asks);
    }

    /**
     * «Aus Bestand wählen» (D-1387): the stock's material search, prefilled with the position's material; it also changes
     * where a reservation comes from or which material (a substitute).
     *
     * @param array<int, string> $labels
     * @param array<int, int> $base position → material of the parts list
     */
    private function chooser(BuildOrder $order, int $thing, int $position, array $labels, float $missing, array $base): string
    {
        if (! has_filter('taxmod_stock_material_picker') || ! $this->service->canReserve()) {
            return '';
        }

        $wanted  = $position === 0 ? $thing : ($base[$position] ?? $thing);
        $key     = 'taxmod-mf-assign-' . $order->id . '-' . $position . '-' . $thing;
        // D-1582, Stefan 22.11.: in its project's box an order may be given what lies there — the box is offered, not left out.
        $project = $this->service->projectOfBox($order->box);
        $picker  = (string) apply_filters('taxmod_stock_material_picker', '', [
            'key'       => $key,
            'name'      => 'assign',
            'term'      => $labels[$wanted] ?? '',
            'preferred' => [$wanted],
            'except'    => $project > 0 ? 0 : (int) $order->box,
            'within'    => $project,
            'quantity'  => max($missing, 0.0),
            'label'     => __('Add stock', 'taxmod-manufacturing'),
            /* translators: %s: the position's material */
            'title'     => sprintf(__('Add stock: %s', 'taxmod-manufacturing'), $labels[$wanted] ?? '#' . $wanted),
        ]);

        $form = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-mf-noprint taxmod-mf-assign">' . wp_nonce_field($this->nonce, '_wpnonce', true, false)
            . $this->hidden(['action' => $this->action, 'order' => (string) $order->id, 'position' => (string) $position, 'tab' => $this->tab]);

        // D-1619, Stefan 01.12. «überall immer nur diesen einen Dialog … auch beim Bestand hinzufügen»: the stock's picker opens the
        // modeller's tree dialog itself; a chosen stock is taken at once (assign.js), as before with «Übernehmen».
        if (defined(\TaxmodStock\WordPress\Admin\MaterialPicker::class . '::OPENS_TREE')) {
            return $form . $picker . '</form>';
        }

        return $form
            . ListPage::dialogAction($key . '-dialog', __('Add stock', 'taxmod-manufacturing'), sprintf(__('Add stock: %s', 'taxmod-manufacturing'), $labels[$wanted] ?? '#' . $wanted), $picker, 'do', 'assign', __('Apply', 'taxmod-manufacturing'),
                // D-1539, Stefan 20.11. 21:23 «der Dialog ist zu klein»: the modeller's wide dialog, from 0.2.192 on.
                ...(version_compare(\Taxmod\WordPress\Plugin::VERSION, '0.2.192', '>=') ? ['wide' => true] : []))
            . '</form>';
    }

    /**
     * D-1615: «Bestand hinzufügen» in the fitting — the same material search as «Aus Bestand wählen», prefilled with the
     * position's material, but what is chosen goes into the box at once (`do=add_stock`), the order as its Bezug.
     *
     * @param array<int, string> $labels
     */
    public function addStock(BuildOrder $order, int $thing, int $position, array $labels, float $missing): string
    {
        if (! has_filter('taxmod_stock_material_picker') || ! $this->service->canPick() || $order->box === null) {
            return '';
        }

        $key     = 'taxmod-mf-addstock-' . $order->id . '-' . $position . '-' . $thing;
        $project = $this->service->projectOfBox($order->box);
        $picker  = (string) apply_filters('taxmod_stock_material_picker', '', [
            'key'       => $key,
            'name'      => 'assign',
            'term'      => $labels[$thing] ?? '',
            'preferred' => [$thing],
            'except'    => (int) $order->box,
            'within'    => $project,
            // E45 (e2e): what this order reserved counts as free for it — a cut piece sent back by a Storno comes into the box again.
            'for'       => $order->id,
            'quantity'  => max($missing, 1.0),
            'label'     => __('Add stock …', 'taxmod-manufacturing'),
            /* translators: %s: the position's material */
            'title'     => sprintf(__('Add stock: %s', 'taxmod-manufacturing'), $labels[$thing] ?? '#' . $thing),
            // D-1615: this one books, so the tree dialog asks with its own button before the form goes.
            'ok'        => __('Transfer into the container', 'taxmod-manufacturing'),
        ]);
        $form    = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-mf-noprint taxmod-mf-addstock">' . wp_nonce_field($this->nonce, '_wpnonce', true, false)
            . $this->hidden(['action' => $this->action, 'do' => 'add_stock', 'order' => (string) $order->id, 'position' => (string) $position, 'tab' => $this->tab]);

        // D-1619: the one tree dialog, no dialog of its own around it.
        if (defined(\TaxmodStock\WordPress\Admin\MaterialPicker::class . '::OPENS_TREE')) {
            return $form . $picker . '</form>';
        }

        return $form
            . ListPage::dialogAction($key . '-dialog', __('Add stock …', 'taxmod-manufacturing'), sprintf(__('Add stock: %s', 'taxmod-manufacturing'), $labels[$thing] ?? '#' . $thing),
                $picker . '<p class="description">' . esc_html__('The chosen stock is transferred into the container at once, with this order as reference.', 'taxmod-manufacturing') . '</p>',
                'do', 'add_stock', __('Transfer into the container', 'taxmod-manufacturing'), '', ListPage::ICON_NEW,
                version_compare(\Taxmod\WordPress\Plugin::VERSION, '0.2.192', '>='), tooltip: __('Add stock: find material in stock and transfer it into the container', 'taxmod-manufacturing'))
            . '</form>';
    }

    /**
     * Per material: its reference designators, its first position (for «Aus Bestand wählen»), pins per piece (D-1398) and
     * the parts list's own material per position.
     *
     * @param array<int, list<array{position: int, thing: int}>> $demand
     * @param array<int, list<array<string, mixed>>> $plain
     * @return array{0: array<int, list<string>>, 1: array<int, int>, 2: array<int, int>, 3: array<int, int>, 4: array<int, array<int, int>>}
     */
    private function positions(array $demand, array $plain): array
    {
        $byId = [];

        foreach ($plain as $positions) {
            foreach ($positions as $position) {
                $byId[(int) $position['id']] = $position;
            }
        }

        $refs  = [];
        $first = [];
        $piece = [];
        $pins  = [];
        $base  = [];
        $this->cutPieces  = [];
        $this->wholeStrip = [];

        foreach ($byId as $id => $position) {
            $base[$id] = (int) $position['thing'];
        }

        foreach ($demand as $rows) {
            foreach ($rows as $row) {
                $at = $byId[$row['position']] ?? null;
                $first[$row['thing']] ??= $row['position'];

                if ($at !== null && trim((string) ($at['ref'] ?? '')) !== '') {
                    $refs[$row['thing']][] = trim((string) $at['ref']);
                }

                if ($at !== null && (int) ($at['piece'] ?? 0) > 0) {
                    $piece[$row['thing']] ??= (int) $at['piece'];
                    $pins[$row['position']] = (int) $at['piece'];
                }

                // Stefan 02.01.2027 «wir brauchen keine 40 Pins»: the pieces cut from the strip, by designator.
                if ($at !== null && (int) ($at['cut'] ?? 0) > 0 && $row['thing'] === (int) $at['thing']) {
                    $cutLabel = trim(trim((string) ($at['ref'] ?? '')) . ' ' . StripCuts::label((int) $at['cut'], (int) ($at['cut_rows'] ?? 1)));
                    $head     = $byId[(int) ($at['cut_in'] ?? 0)] ?? null;
                    // Prüftor 02.01.2027: a piece without strips of its own names the position whose strip it is cut from.
                    $this->cutPieces[$row['thing']][] = $head === null ? $cutLabel : sprintf(
                        /* translators: 1: the piece, e.g. «J3 2×5», 2: the position holding the strip, e.g. «J2» */
                        __('%1$s from the strip of %2$s', 'taxmod-manufacturing'),
                        $cutLabel,
                        trim((string) ($head['ref'] ?? '')) ?: '#' . (int) $at['cut_in']
                    );
                }

                if ($at !== null && ($at['whole_strip'] ?? false) && $row['thing'] === (int) $at['thing']) {
                    $this->wholeStrip[$row['thing']][] = trim((string) ($at['ref'] ?? '')) ?: '#' . $row['position'];
                }
            }
        }

        return [$refs, $first, $piece, $base, Staging::pieces($demand, $pins)];
    }

    /**
     * D-1535 (P4) «Rundkontakt statt eckig», for the whole order: every position still missing a plain strip that has a
     * round-contact counterpart gets that counterpart reserved (a substitute, D-1387; undone by «Reservierung aufheben»).
     * Shown only where some strip has a counterpart.
     *
     * @param array<int, list<array{position: int, thing: int, missing: float}>> $demand
     * @param array<int, string> $labels
     */
    private function round(BuildOrder $order, array $demand, array $labels): string
    {
        $missing = [];

        foreach ($demand as $rows) {
            foreach ($rows as $row) {
                if ($row['missing'] > 0.000001) {
                    $missing[$row['position']] = ['thing' => $row['thing'], 'quantity' => $row['missing']];
                }
            }
        }

        $round = $missing === [] ? [] : $this->service->roundCounterparts(array_values(array_unique(array_column($missing, 'thing'))));

        if ($round === []) {
            return '';
        }

        $labels += $this->service->labelsOf(array_values(array_diff(array_unique(array_values($round)), array_keys($labels))));
        $list    = '';
        $fields  = [];
        $plain   = [];

        foreach ($missing as $position => $want) {
            if (isset($round[$want['thing']])) {
                $fields['round[' . $position . ']'] = $want['thing'] . ':' . $this->count($want['quantity']);
                $plain[$want['thing']]              = true;
            }
        }

        foreach (array_keys($plain) as $thing) {
            $list .= '<li>' . esc_html(sprintf(__('%1$s → %2$s', 'taxmod-manufacturing'), $labels[$thing] ?? '#' . $thing, $labels[$round[$thing]] ?? '#' . $round[$thing])) . '</li>';
        }

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-mf-inline">' . wp_nonce_field($this->nonce, '_wpnonce', true, false)
            . $this->hidden(['action' => $this->action, 'order' => (string) $order->id, 'tab' => $this->tab] + $fields)
            . ListPage::dialogAction('taxmod-mf-round-' . $order->id, __('Round pins instead of square', 'taxmod-manufacturing'), sprintf(__('Round pins instead of square: %s', 'taxmod-manufacturing'), $order->label),
                '<p>' . esc_html__('Whatever is still missing of these strips is reserved as a round-pin strip of the same kind. The parts list stays; back via «Lift reservation».', 'taxmod-manufacturing') . '</p><ul>' . $list . '</ul>',
                'do', 'round', __('Reserve', 'taxmod-manufacturing'))
            . '</form>';
    }

    /**
     * D-1535 (P1) «Leisten zuschneiden»: per strip counted in pins, the stock's one plan for all its missing pieces
     * at the first free place they fit — which strip (rest or whole) gives which pieces, what goes back, what is scrap.
     * He looks into the box of rests first anyway; the plan only says what to cut when nothing there fits.
     *
     * @param list<array{thing: int, sources: list<array{kind: string, place: ?int}>}> $lines
     * @param array<int, array<int, int>> $pieces material → pins per piece → pieces
     * @param array<int, string> $labels
     */
    private function cutting(array $lines, array $pieces, array $labels): string
    {
        $items = [];
        $split = $this->service->splittable(array_keys(array_filter($pieces)));

        foreach ($lines as $line) {
            $cuts = $pieces[$line['thing']] ?? [];

            if ($cuts === []) {
                continue;
            }

            $places = [];

            foreach ($line['sources'] as $source) {
                if ($source['kind'] === 'free' && $source['place'] !== null) {
                    $places[] = (int) $source['place'];
                }
            }

            $plans = $this->service->pinCutPlans($line['thing'], array_values(array_unique($places)), $cuts);
            $want  = esc_html(sprintf(__('%1$s: %2$s', 'taxmod-manufacturing'), $labels[$line['thing']] ?? '#' . $line['thing'], self::shapes($cuts)));

            if ($plans === []) {
                // D-1596: without a plan in pins a strip that can be split by hand still opens the stock's «Zerlegen».
                $url = isset($split[$line['thing']]) && $places !== [] ? $this->service->splitUrl($line['thing'], 0, $places[0]) : null;

                $items[] = '<li>' . $want . ' · ' . $this->status('warn', __('not enough in one piece at any storage place', 'taxmod-manufacturing'))
                    . ($url === null ? '' : ' ' . ListPage::iconLink('image-crop', __('Split by hand in the stock', 'taxmod-manufacturing'), $url)) . '</li>';
                continue;
            }

            $place = (int) array_key_first($plans);
            $plan  = $plans[$place];
            $steps = [];

            foreach ($plan['strips'] as $strip) {
                $steps[] = '<li>' . esc_html(sprintf(
                    $strip['whole'] ? __('whole strip %1$d-pin → %2$s', 'taxmod-manufacturing') : __('rest %1$d-pin → %2$s', 'taxmod-manufacturing'),
                    $strip['pins'],
                    self::shapes($strip['cuts']),
                ))
                    . ($strip['rest'] > 0 ? ' · ' . esc_html(sprintf(__('rest %d-pin back', 'taxmod-manufacturing'), $strip['rest'])) : '')
                    . ($strip['scrap'] > 0 ? ' · ' . $this->status('warn', sprintf(__('%d pin scrap', 'taxmod-manufacturing'), $strip['scrap'])) : '')
                    . '</li>';
            }

            $items[] = '<li>' . $want . ' · ' . esc_html(sprintf(__('from %1$s, open %2$d whole strip(s)', 'taxmod-manufacturing'), $labels[$place] ?? '#' . $place, $plan['opened'])) . '<ul>' . implode('', $steps) . '</ul></li>';
        }

        if ($items === []) {
            return '';
        }

        return '<div class="taxmod-mf-cutting">'
            . '<h3>' . esc_html__('Cut strips', 'taxmod-manufacturing') . '</h3>'
            . '<p class="description">' . esc_html__('First look for fitting pieces in the box of leftovers. Otherwise cut like this: longest pieces first, leftovers before whole strips, no leftover below 2 pins. Booking happens when the row is transferred into the container.', 'taxmod-manufacturing') . '</p>'
            . '<ul>' . implode('', $items) . '</ul>'
            . '</div>';
    }

    /**
     * @param array<int, list<array{thing: int, pins: int, lot: int, place: int, left: float}>> $cuts
     * @param list<int> $foreign
     * @return array<int, list<array{thing: int, pins: int, lot: int, place: int, left: float}>>
     */
    private static function outside(array $cuts, array $foreign): array
    {
        foreach ($cuts as $thing => $sources) {
            $cuts[$thing] = array_values(array_filter($sources, static fn (array $source): bool => ! in_array($source['place'], $foreign, true)));
        }

        return array_filter($cuts);
    }

    /** D-1596: «Zerlegen» by hand is the stock module's one dialog; here only the way there, opened on this lot. */
    private function splitLink(int $thing, int $lot, int $place): string
    {
        $url = $this->service->splitUrl($thing, $lot, $place);

        return $url === null ? '' : ' ' . ListPage::iconLink('image-crop', __('Split by hand in the stock', 'taxmod-manufacturing'), $url);
    }

    /** @param array<int, int> $cuts pins per piece → pieces, shown «2 × 5 polig, 3 × 2 polig» */
    private static function shapes(array $cuts): string
    {
        $out = [];

        foreach ($cuts as $pins => $count) {
            $out[] = sprintf(__('%1$d × %2$d-pin', 'taxmod-manufacturing'), $count, $pins);
        }

        return implode(', ', $out);
    }

    /** @param array<int, int> $cuts pins per piece → pieces, sent as «5:2,2:3» */
    private static function cutsText(array $cuts): string
    {
        $out = [];

        foreach ($cuts as $pins => $count) {
            $out[] = $pins . ':' . $count;
        }

        return implode(',', $out);
    }

    /** @param 'ok'|'warn'|'info'|'free' $kind */
    private function status(string $kind, string $text): string
    {
        return '<span class="taxmod-mf-status taxmod-mf-status-' . esc_attr($kind) . '">' . esc_html($text) . '</span>';
    }

    /**
     * A part's name, linked to its stock page (his word 2026-11-05; D-1179 origin arguments).
     *
     * @param array<int, string> $labels
     */
    /**
     * Stefan 02.01.2027 (J2 2×10 + J3 2×5 showed as «2×40»): the pieces the positions cut from this strip, and a hint where a
     * breakaway strip is used whole because «Polzahl» is missing at the position.
     */
    private function piecesText(int $thing): string
    {
        $out = '';

        if (($this->cutPieces[$thing] ?? []) !== []) {
            $out .= '<br><span class="description">' . sprintf(
                /* translators: %s: the pieces, e.g. «J2 2×10, J3 2×5» */
                esc_html__('Cut to length: %s (quantities in whole strips)', 'taxmod-manufacturing'),
                '<strong>' . esc_html(implode(', ', $this->cutPieces[$thing])) . '</strong>'
            ) . '</span>';
        }

        if (($this->wholeStrip[$thing] ?? []) !== []) {
            $out .= '<br>' . $this->status('maybe', sprintf(
                /* translators: %s: reference designators */
                __('%s: no pin count at the position, the whole strip is used', 'taxmod-manufacturing'),
                implode(', ', $this->wholeStrip[$thing])
            ));
        }

        return $out;
    }

    /** Stefan 07.12.: under the piece of the parts list, the strip it is taken from; the numbers of the line count that strip. */
    private function fromStrip(int $thing, array $labels, BuildOrder $order): string
    {
        if (! isset($this->bomPieces[$thing])) {
            return '';
        }

        return '<br><span class="description">' . sprintf(
            /* translators: %s: the strip the piece is taken from */
            esc_html__('from %s (quantities in these strips)', 'taxmod-manufacturing'),
            $this->part($thing, $labels, $order)
        ) . '</span>';
    }

    /**
     * A storage place by its name, leading to its stock in the stock module (Nacht-Review 12.12., fertigung-b 15: a reference is a link).
     *
     * @param array<int, string> $labels
     */
    private function where(int $place, array $labels): string
    {
        $name = $labels[$place] ?? '#' . $place;
        $url  = $place > 0 ? $this->service->placeUrl($place) : null;

        return $url === null ? esc_html($name) : OrdersPage::linkTo($url, $name);
    }

    private function part(int $thing, array $labels, BuildOrder $order, bool $withId = false): string
    {
        // Review 10.12.: a material without a name still shows a link with text (live: 58979).
        $name = trim((string) ($labels[$thing] ?? '')) ?: '#' . $thing;
        // Stefan 19.12.: stand-ins of the same name differ only by their place — their number tells them apart.
        $name = $withId && ! str_starts_with($name, '#') ? $name . ' · #' . $thing : $name;
        $url  = $this->service->stockUrl($thing);

        if ($url === null) {
            return esc_html($name);
        }

        $here = remove_query_arg(['taxmod_from', 'taxmod_from_label', 'taxmod_nav'], wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '')));

        // Nacht-Review 12.12. (fertigung-b 16): through the renderer, which marks the change of area (D-1680).
        return OrdersPage::linkTo(add_query_arg(['taxmod_from' => rawurlencode($here), 'taxmod_from_label' => rawurlencode($order->label)], $url), $name);
    }

    /** A quantity as a field holds it: a point, no thousands sign (the field shows the site's decimal sign itself). */
    private function stored(float $n): string
    {
        return \Taxmod\Core\Renderer\DecimalText::stored($n, 2);
    }

    /**
     * Live-Check 4 (3), Prüftor 21.11.: the standard quantity box (D-1500, 6em, unit beside it) — the bare decimal field took the
     * browser's default width and pushed the grid past its page. No unit when the stock names none (nothing guessed).
     */
    private function quantity(string $name, string $stored, string $unit): string
    {
        $shown = \Taxmod\Core\Renderer\DecimalText::shown($stored, \Taxmod\WordPress\Plugin::siteDecimalSeparator());

        return ListPage::quantity($name, $unit, $shown, ['form' => self::FORM]);
    }

    /** A quantity that is shown, not edited, and still sent with the row (D-1601). */
    private function shownQuantity(string $name, string $stored, string $unit): string
    {
        $shown = \Taxmod\Core\Renderer\DecimalText::shown($stored, \Taxmod\WordPress\Plugin::siteDecimalSeparator());

        return '<span class="taxmod-quantity">' . esc_html($shown) . ' <span class="taxmod-quantity-unit">' . esc_html($unit) . '</span></span>'
            . '<input type="hidden" form="' . self::FORM . '" name="' . esc_attr($name) . '" value="' . esc_attr($stored) . '">';
    }

    /**
     * 2.0 R5 (B14, «Einheit an allen Mengen»): a shown number of the staging with the material's unit — «Pins» where the
     * material is counted in pins, as its quantity field says; escaped HTML.
     */
    private function counted(float $n, int $thing, ?bool $pins = null): string
    {
        $unit = $this->unitOf($thing, $pins);

        return esc_html($this->count($n)) . ($unit === '' ? '' : ' <span class="taxmod-quantity-unit">' . esc_html($unit) . '</span>');
    }

    /** R9 (Earth 26.12.): the same as plain text, for a status chip such as «missing 2 m» — escaped by the chip. */
    private function countText(float $n, int $thing): string
    {
        $unit = $this->unitOf($thing);

        return $this->count($n) . ($unit === '' ? '' : ' ' . $unit);
    }

    private function unitOf(int $thing, ?bool $pins = null): string
    {
        return ($pins ?? ($this->pinned[$thing] ?? 0) > 0) ? __('Pins', 'taxmod-manufacturing') : trim((string) ($this->units[$thing] ?? ''));
    }

    private function count(float $n): string
    {
        return ListPage::number($n, 2);
    }

    /** Stefan 22.12.: the switch «Andere Projekte erlauben» is asked for in the address of this call only, off by default. */
    private static function foreignAllowed(): bool
    {
        return isset($_GET[self::FOREIGN]) && sanitize_key(wp_unslash((string) $_GET[self::FOREIGN])) === '1';
    }

    /** The switch at the top of the staging: a GET form that loads the order with or without other projects' boxes. */
    private function foreignSwitch(BuildOrder $order): string
    {
        // Earth 22.12.: one value only — the switch's hidden «0» would go along with the ticked «1»; unticked, nothing goes.
        return '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="taxmod-mf-inline taxmod-mf-foreign">'
            . $this->hidden(array_map('strval', self::switchArgs($order->id, $this->tab)))
            . '<label class="taxmod-toggle">'
            . '<input type="checkbox" class="taxmod-toggle-input" name="' . esc_attr(self::FOREIGN) . '" value="1"' . ($this->foreign ? ' checked' : '') . '>'
            . \Taxmod\WordPress\Draw\ToggleMarkup::track($this->foreign) . '</label> '
            . '<span>' . esc_html__('Allow other projects', 'taxmod-manufacturing') . '</span>'
            . '</form>';
    }

    /**
     * Where the switch loads: the order on its own module page and view, as {@see OrdersPage::url()} links it.
     *
     * @return array<string, mixed>
     */
    public static function switchArgs(int $order, string $tab): array
    {
        return OrdersPage::args(['auftrag' => $order, 'tab' => $tab]);
    }

    /** @param array<string, string> $fields */
    private function hidden(array $fields, string $form = ''): string
    {
        $html = '';

        foreach ($fields as $name => $value) {
            $html .= '<input type="hidden"' . ($form === '' ? '' : ' form="' . esc_attr($form) . '"') . ' name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }

        return $html;
    }

    private function asset(string $path): string
    {
        return plugins_url($path, dirname(__DIR__, 3) . '/wp_tax_manufacturing.php');
    }

    private function version(): ?string
    {
        return defined('TAXMOD_MANUFACTURING_VERSION') ? (string) TAXMOD_MANUFACTURING_VERSION : null;
    }

    /**
     * D-1724: the text of an «Ablängen» row; single strips for a piece of more rows say how many make one piece.
     *
     * @param array{single?: int, whole?: bool} $source
     */
    /** @param string $label the strip as HTML (a link), $lot its lot as HTML; the sentence around them is escaped here */
    private function cutText(array $source, string $label, string $lot = ''): string
    {
        $single = (int) ($source['single'] ?? 0);
        $text   = static fn (string $format, string ...$args): string => vsprintf(esc_html($format), $args);

        if ($single < 1) {
            $out = $text(/* translators: %s: the longer strip */ __('cut to length from %s', 'taxmod-manufacturing'), $label);
        } else {
            $out = ($source['whole'] ?? false)
                ? $text(/* translators: 1: strips per piece, 2: the single strip */ __('per piece %1$d × %2$s', 'taxmod-manufacturing'), (string) $single, $label)
                : $text(/* translators: 1: the single strip, 2: single pieces per piece */ __('cut to length from %1$s, per piece %2$d single strips', 'taxmod-manufacturing'), $label, (string) $single);
        }

        return $lot === '' ? $out : $out . ' · ' . $lot;
    }

    /** Stefan 19.12.: the lot a strip is cut from, as «Posten #…» linked to its row in the material's stock. */
    private function lot(int $thing, int $lot): string
    {
        if ($lot < 1) {
            return '';
        }

        /* translators: %d: the lot's number */
        $name = sprintf(__('Lot #%d', 'taxmod-manufacturing'), $lot);
        $url  = $this->service->stockUrl($thing);

        return $url === null ? esc_html($name) : OrdersPage::linkTo(add_query_arg('leere', '1', $url) . '#taxmod-stock-lot-' . $lot, $name);
    }
}
