<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\Table;
use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\StatusBar;
use Taxmod\WordPress\Draw\SelectMarkup;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\Core\Positions;
use TaxmodManufacturing\Core\TestReport;
use TaxmodManufacturing\WordPress\ManufacturingService;

/**
 * The boards of an order with their statuses (D-1433): a bar with the count per status, and each board with what it can do
 * next — «Bestanden» finishes it and moves it to «Wareneingang Produktion», «Nacharbeit …» with a Befund, back «Zurück in
 * Test …», «Verschrotten …» with a reason — through one bar or per row (D-1419, D-1403). The stock holds condition and place
 * and writes every booking (D-1342, D-1420); this section only asks.
 *
 * ```mermaid
 * flowchart LR
 *   T["Test"] -->|"Bestanden"| D["Fertiggestellt · WE-PROD"]
 *   T -->|"Nacharbeit …"| R["Nacharbeit"] -->|"Zurück in Test …"| T
 *   R -->|"Verschrotten …"| S["Verschrottet"]
 *   T -->|"Verschrotten …"| S
 *   D -.->|"← Zurück in Test (D-1611)"| T
 *   S -.->|"Stornieren (D-1611, D-1701)"| R
 * ```
 *
 * @see docs/NewConcept/90-decision-log.md D-1433
 */
final class TestSection
{
    public const PASSED = 'taxmod_manufacturing_test_passed';
    public const FAILED = 'taxmod_manufacturing_test_failed';
    public const SCRAP  = 'taxmod_manufacturing_test_scrap';
    public const RETEST = 'taxmod_manufacturing_test_retest';
    /** D-1611: the way back of «Bestanden» — the passed board back into «Test», untested. */
    public const BACK_TEST = 'taxmod_manufacturing_test_back';
    /** D-1611, D-1701: the way back of «Verschrotten» — its Vorgang cancelled by a Storno, the board back in «Nacharbeit». */
    public const UNSCRAP = 'taxmod_manufacturing_test_unscrap';
    /** D-1609, D-1645 «Preis neu berechnen»: an incomplete or outdated frozen price, priced again with today's values (D-1425). */
    public const RECALCULATE = 'taxmod_manufacturing_recalculate_cost';

    /** B25: the step inputs of «Bestanden …» and «Nacharbeit …» — apart, as the bar's dialogs share one form. */
    public const STEPS_PASSED = 'step';
    public const STEPS_FAILED = 'failstep';

    public const ACTIONS = [self::PASSED, self::FAILED, self::SCRAP, self::RETEST, self::RECALCULATE, self::BACK_TEST, self::UNSCRAP];

    public function __construct(
        private readonly ManufacturingService $service,
        private readonly string $nonce,
        private readonly string $tab,
    ) {
    }

    /**
     * @param array<int, string> $labels
     * @param array<int, array{thing: int, place: int, quantity: float, state: string, tested_on: string, note: string}> $lots the
     *        order's boards as the stock holds them, read once by the page
     * @param array<string, int> $counts status → boards ({@see Positions::counts()})
     */
    public function render(BuildOrder $order, array $labels, array $lots, array $counts): string
    {
        if (! $this->service->canTest()) {
            return '<div class="notice notice-warning inline"><p>' . esc_html__('The stock does not offer the test interface yet (stock from 0.64.110 with «taxmod_stock_test_lots»). The completed pieces lie untested on «Test»; the result can be entered here once the stock is updated.', 'taxmod-manufacturing') . '</p></div>';
        }

        // Stefan 20.11. 19:36: the bar filters the rows — the server shows only the status chosen, «Alle» by default.
        $shown = sanitize_key((string) ($_GET['pos'] ?? ''));
        $shown = in_array($shown, Positions::ALL, true) ? $shown : 'all';
        $bar   = $this->statusBar($order, $counts, $shown);

        if ($lots === []) {
            return $bar . '<p class="description">' . esc_html__('The stock knows no piece of this order yet.', 'taxmod-manufacturing') . '</p>';
        }

        // B25/N6: the plan of each board's revision, its protocols, the first article and serial numbers — one read.
        $this->tests = $this->service->testProtocols(array_keys($lots));
        $costs  = $this->service->costOf(array_keys($lots));
        $parts  = array_merge([], ...array_map(static fn (array $cost): array => [...array_column((array) ($cost['parts'] ?? []), 'thing'), ...array_column((array) ($cost['scrap'] ?? []), 'thing')], array_values($costs)));
        $names  = $labels + $this->service->labelsOf(array_values(array_unique([...array_column($lots, 'thing'), ...array_column($lots, 'place'), ...array_map('intval', $parts)])));
        $priced = $this->service->canPrice() || $costs !== [];
        $form   = 'taxmod-mf-test-' . $order->id;
        $grid   = [];
        // Stefan 30.11. 20:32 «Die Spalte Befund ist auch leer»: a finding is written only at «Nacharbeit …» — the column stands
        // while one of the order's boards has one.
        $noted  = array_filter(array_column($lots, 'note'), static fn ($note): bool => trim((string) $note) !== '') !== [];
        // D-1611: the ways back — a passed board still in stock goes back into «Test»; a scrapped one whose Vorgang the stock names
        // is cancelled by its Storno (D-1701, D-1693: the right to cancel).
        $mayUndo = current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL);
        $scraps  = $mayUndo ? $this->service->scrapDealsOf($order->id) : [];
        $back    = static fn (int $lot, array $row): bool => match (Positions::ofLot($row['state'])) {
            Positions::DONE     => $row['quantity'] > 0.0,
            Positions::SCRAPPED => isset($scraps[$lot]),
            default             => false,
        };
        // The bar counts and sends only boxes named «selected[]» (ListPage::bulkBar); any other name reads as nothing ticked
        // (his report 17.11. 21:56 «test bestanden bulk macht nix … ein item selektiert»).

        foreach ($lots as $lot => $row) {
            $status = Positions::ofLot($row['state']);

            if ($shown !== 'all' && $status !== $shown) {
                continue;
            }

            $tick   = in_array($status, Positions::OPEN, true) || $back($lot, $row) ? ListPage::field(InputKind::Tick, 'selected[]', (string) $lot, ['form' => $form, 'label' => __('Select', 'taxmod-manufacturing')]) : '';
            $grid[] = [
                $tick,
                // B25/B6: the piece's serial number and, for the first tested piece of its revision, «Erstmuster».
                $this->lot($lot, $row['thing']) . $this->pieceMarks($lot),
                // Nacht-Review 12.12. (fertigung-b 15): the piece's material opens its stock; the day as the site writes it (fertigung-a 20).
                $this->material((int) $row['thing'], $names),
                $this->place((int) $row['place'], $names),
                $this->state($status),
                esc_html(ListPage::date((string) $row['tested_on']) ?: (string) $row['tested_on']),
                ...($noted ? [esc_html($row['note'])] : []),
                ...($priced ? [isset($costs[$lot]) ? $this->cost($costs[$lot], $names) . $this->recalculate($order, $lot, $costs[$lot]) : '—'] : []),
                $this->rowActions($order, $lot, $status, $row['note'], $names[$row['thing']] ?? '#' . $row['thing'], 'taxmod-mf-findings-' . $order->id, (int) $row['thing'], $back($lot, $row)),
            ];
        }

        // Not «required»: the boxes belong to the bar's form even while their dialog is shut, and an empty required box there
        // blocks every action of the bar without a word (his report 17.11. 21:56). The handler asks for them instead.
        // Stefan 20.11. 19:02: the latest findings to choose from, typing stays free (Prüftor: a datalist at the field).
        $findings = 'taxmod-mf-findings-' . $order->id;
        $note    = static fn (string $name, string $label, string $list = ''): string => '<p><label>' . esc_html($label) . '<br>' . ListPage::field(InputKind::Line, $name, '', ['form' => $form, 'size' => 40, 'list' => $list]) . '</label></p>';
        $dialogs = [
            $form . '-failed' => [__('Rework …', 'taxmod-manufacturing'), ListPage::dialogAction($form . '-failed', __('Rework …', 'taxmod-manufacturing'), __('Rework: selected pieces', 'taxmod-manufacturing'),
                $note('note', __('What was noticed?', 'taxmod-manufacturing'), $findings) . $this->checklist($form, $this->planOf(array_keys($lots)), true, self::STEPS_FAILED) . '<p class="description">' . esc_html__('The pieces wait for rework; then back into the test.', 'taxmod-manufacturing') . '</p>', 'action', self::FAILED, __('Enter', 'taxmod-manufacturing'), $form)],
        ];

        // E13 (e2e 11.12.): «Nacharbeit fertig» is the step of boards in «Nacharbeit» only — named apart from the way back of «Fertig»
        // («← Zurück in Test …»), which it shared its name with, and offered only while such a board is there.
        if (array_filter($lots, static fn (array $row): bool => Positions::ofLot($row['state']) === Positions::REWORK) !== []) {
            $dialogs[$form . '-retest'] = [__('Rework done …', 'taxmod-manufacturing'), ListPage::dialogAction($form . '-retest', __('Rework done …', 'taxmod-manufacturing'), __('Rework done: selected pieces back into the test', 'taxmod-manufacturing'),
                $note('retest_note', __('What was reworked? (optional)', 'taxmod-manufacturing')) . '<p class="description">' . esc_html__('The pieces come back into the test untested.', 'taxmod-manufacturing') . '</p>', 'action', self::RETEST, __('Back to test', 'taxmod-manufacturing'), $form)];
        }
        $dialogs[$form . '-scrap'] = [__('Scrap pieces …', 'taxmod-manufacturing'), ListPage::dialogAction($form . '-scrap', __('Scrap pieces …', 'taxmod-manufacturing'), __('Scrap: selected pieces', 'taxmod-manufacturing'),
            $note('reason', __('Reason', 'taxmod-manufacturing')) . '<p class="description">' . esc_html__('The pieces leave stock entirely as «Defect/scrap», with this order as reference. Back via «Cancel» at the piece.', 'taxmod-manufacturing') . '</p>', 'action', self::SCRAP, __('Scrap pieces', 'taxmod-manufacturing'), $form)];

        // D-1624: «Bestanden» asks the test time of all ticked boards; the price becomes final with it.
        $open    = array_keys(array_filter($lots, static fn (array $row): bool => in_array(Positions::ofLot($row['state']), Positions::OPEN, true)));
        $dialogs = [$form . '-passed' => [__('Passed …', 'taxmod-manufacturing'), ListPage::dialogAction($form . '-passed', __('Passed …', 'taxmod-manufacturing'), __('Passed: selected pieces', 'taxmod-manufacturing'),
            $this->checklist($form, $this->planOf($open), count($open) > 1) . $this->testTime($form, $open, (int) ($lots[$open[0] ?? 0]['thing'] ?? 0), true, $order->id) . $this->later()->choices($order, $form) . '<p class="description">' . esc_html__('The pieces are done and go to «Production goods in». Back via «← Back to test» at the piece.', 'taxmod-manufacturing') . '</p>',
            'action', self::PASSED, __('Passed', 'taxmod-manufacturing'), $form)]] + $dialogs;
        // D-1611: the ways back in the bar too.
        if (array_filter($lots, static fn (array $row): bool => Positions::ofLot($row['state']) === Positions::DONE && $row['quantity'] > 0.0) !== []) {
            $dialogs[$form . '-back'] = ['← ' . __('Back to test …', 'taxmod-manufacturing'), ListPage::dialogAction($form . '-back', '← ' . __('Back to test …', 'taxmod-manufacturing'), __('Back to test: selected finished pieces', 'taxmod-manufacturing'),
                '<p class="description">' . esc_html__('The finished pieces go back to «Test» untested; the test time drops out of the price. The stock refuses reserved or sold pieces.', 'taxmod-manufacturing') . '</p>', 'action', self::BACK_TEST, __('Back to test', 'taxmod-manufacturing'), $form)];
        }

        if ($scraps !== [] && \TaxmodManufacturing\WordPress\ManufacturingRights::mayCancelMany()) {
            $dialogs[$form . '-unscrap'] = [__('Cancel scrapping …', 'taxmod-manufacturing'), ListPage::dialogAction($form . '-unscrap', __('Cancel scrapping …', 'taxmod-manufacturing'), __('Cancel scrapping: selected pieces', 'taxmod-manufacturing'),
                '<p class="description">' . esc_html__('Cancellation of the scrap booking: the pieces lie where they lay again and stand in «Rework». If several pieces were scrapped in one transaction, the whole transaction goes back.', 'taxmod-manufacturing') . '</p>', 'action', self::UNSCRAP, __('Cancel booking', 'taxmod-manufacturing'), $form)];
        }

        $actions = Bar::bulk($form, $this->nonce, [], '', '', false, $dialogs)
            . $this->hidden(['order' => (string) $order->id, 'tab' => $this->tab], $form);

        // The lines of a form, not a list: no filter, grouping or actions column (his report 17.11. «button chaos»).
        $offered = '';

        foreach ($this->service->recentFindings() as $finding) {
            $offered .= '<option value="' . esc_attr($finding) . '"></option>';
        }

        return $bar . $actions . '<datalist id="' . esc_attr($findings) . '">' . $offered . '</datalist>' . Table::plain([
            [__('Select all', 'taxmod-manufacturing')], [__('Lot', 'taxmod-manufacturing')], [__('Material', 'taxmod-manufacturing')], [__('Storage place', 'taxmod-manufacturing')],
            [__('Status', 'taxmod-manufacturing')], [__('Tested on', 'taxmod-manufacturing')], ...($noted ? [[__('Finding', 'taxmod-manufacturing')]] : []),
            ...($priced ? [[__('Price per piece', 'taxmod-manufacturing')]] : []),
            // Nacht-Review 12.12. (fertigung-a 15): the column of the row's buttons has its name, as in the fitting.
            [__('Functions', 'taxmod-manufacturing')],
        ], $grid, __('No piece in this status.', 'taxmod-manufacturing'), 'taxmod-mf-ticks') . $this->report($lots);
    }

    /**
     * D-1433 A, his word 18.11. «zweiter Statusbalken … wie viele Positionen»: the boards per status, display only. Test and
     * Nacharbeit stand side by side — they hand boards to each other (his word 07:55).
     *
     * @param array<string, int> $counts
     */
    private function statusBar(BuildOrder $order, array $counts, string $shown = 'all'): string
    {
        $step = static fn (string $status, string $label): array => [$status, $label, $counts[$status] ?? 0];
        $ends = [$step(Positions::DONE, __('Done', 'taxmod-manufacturing')), $step(Positions::SCRAPPED, __('Scrapped', 'taxmod-manufacturing'))];
        $bar  = [$step(Positions::BUILDING, __('In build', 'taxmod-manufacturing')), [$step(Positions::TEST, __('In test', 'taxmod-manufacturing')), $step(Positions::REWORK, __('Rework', 'taxmod-manufacturing'))], $ends];

        // Prüftor 20.11.: «Alle» first, with the sum, as a step of its own; each step links `pos`, the chosen one is active.
        // D-1530 (modeller 0.2.183): StatusBar::process puts «Alle» first itself; an older modeller gets it as the first step.
        $all   = ['all', __('All', 'taxmod-manufacturing'), array_sum(array_intersect_key($counts, array_flip(Positions::ALL)))];
        $front = version_compare(\Taxmod\WordPress\Plugin::VERSION, '0.2.183', '>=');

        if (! $front) {
            array_unshift($bar, $all);
        }

        return '<div class="taxmod-mf-positions">' . StatusBar::process($bar, $shown, static function (string $status): string {
            // The notice of the last act stays behind; only the page and the order travel.
            $here = remove_query_arg(['pos', 'msg', 'act', 'err', 'made', 'systems']);

            return $status === 'all' ? $here : add_query_arg('pos', $status, $here);
        }, [], $front ? $all : []) . '</div>';
    }

    /**
     * His words 17.11. 22:04 «bei einzelnen Testpositionen sagen getestet, Nacharbeit», 18.11. «ein Button bestanden oder
     * Nacharbeit» and D-1433: what a board can do next from its status, in a form beside the bar — and its label, printed only
     * when pressed (D-1433 E).
     */
    private function rowActions(BuildOrder $order, int $lot, string $status, string $note, string $board, string $findings = '', int $thing = 0, bool $back = false): string
    {
        $base = 'taxmod-mf-judge-' . $lot;
        $form = fn (string $id, string $inner): string => $this->rowForm($order, $lot, $id, $inner);
        $text   = static fn (string $id, string $name, string $label, string $value, string $hint, bool $required, string $list = ''): string => '<p><label>' . esc_html($label) . '<br>'
            . ListPage::field(InputKind::Line, $name, $value, ['form' => $id, 'size' => 40, 'list' => $list, 'required' => $required]) . '</label></p>'
            . '<p class="description">' . esc_html($hint) . '</p>';
        $act    = static fn (string $id, string $opener, string $title, string $body, string $value, string $submit): string => ListPage::dialogAction($id . '-dialog', $opener, $title, $body, 'action', $value, $submit, $id);
        $inner  = match ($status) {
            // Nacht-Review 12.12. (fertigung-b 12): the opener asks in a dialog, so it reads «Bestanden …» like the bar's choice.
            Positions::TEST => $form($base, $act($base, __('Passed …', 'taxmod-manufacturing'), sprintf(__('Passed: lot #%1$d, %2$s', 'taxmod-manufacturing'), $lot, $board),
                    $this->checklist($base, $this->planOf([$lot]), false) . $this->testTime($base, [$lot], $thing, false, $order->id) . $this->later()->choices($order, $base), self::PASSED, __('Passed', 'taxmod-manufacturing')))
                . $form($base . '-failed', $act($base . '-failed', __('Rework …', 'taxmod-manufacturing'), sprintf(__('Rework: lot #%1$d, %2$s', 'taxmod-manufacturing'), $lot, $board),
                    $text($base . '-failed', 'note', __('Finding', 'taxmod-manufacturing'), $note, __('The piece waits for rework; then back into the test.', 'taxmod-manufacturing'), true, $findings) . $this->checklist($base . '-failed', $this->planOf([$lot]), false, self::STEPS_FAILED), self::FAILED, __('Enter', 'taxmod-manufacturing'))),
            // Nacht-Review 12.12. (fertigung-b 11, E13): the row says «Nacharbeit fertig …» like the bar — «Zurück in Test» is the way back of «Fertig».
            Positions::REWORK => $form($base . '-retest', $act($base . '-retest', __('Rework done …', 'taxmod-manufacturing'), sprintf(__('Rework done: lot #%1$d, %2$s', 'taxmod-manufacturing'), $lot, $board),
                    $text($base . '-retest', 'retest_note', __('What was reworked? (optional)', 'taxmod-manufacturing'), '', __('The piece comes back into the test untested.', 'taxmod-manufacturing'), false), self::RETEST, __('Back to test', 'taxmod-manufacturing')))
                . $form($base . '-scrap', $act($base . '-scrap', __('Scrap pieces …', 'taxmod-manufacturing'), sprintf(__('Scrap: lot #%1$d, %2$s', 'taxmod-manufacturing'), $lot, $board),
                    $text($base . '-scrap', 'reason', __('Reason', 'taxmod-manufacturing'), '', __('The piece leaves stock entirely as «Defect/scrap». Back via «Cancel» at the piece.', 'taxmod-manufacturing'), true), self::SCRAP, __('Scrap pieces', 'taxmod-manufacturing'))),
            // D-1611: the way back of «Bestanden», while the board is still in stock.
            Positions::DONE => $back ? $form($base . '-back', $act($base . '-back', '← ' . __('Back to test', 'taxmod-manufacturing'), sprintf(__('Back to test: lot #%1$d, %2$s', 'taxmod-manufacturing'), $lot, $board),
                    '<p class="description">' . esc_html__('The piece goes back to «Test» untested; the test time drops out of the price.', 'taxmod-manufacturing') . '</p>', self::BACK_TEST, __('Back to test', 'taxmod-manufacturing'))) : '',
            // D-1611, D-1701: the way back of «Verschrotten» — a Storno, never an undo.
            Positions::SCRAPPED => $back ? $form($base . '-unscrap', $act($base . '-unscrap', __('Cancel booking', 'taxmod-manufacturing'), sprintf(__('Cancel scrapping: lot #%1$d, %2$s', 'taxmod-manufacturing'), $lot, $board),
                    '<p class="description">' . esc_html__('Cancellation of the scrap booking: the piece lies where it lay again and stands in «Rework». If several pieces were scrapped in one transaction, the whole transaction goes back.', 'taxmod-manufacturing') . '</p>', self::UNSCRAP, __('Cancel booking', 'taxmod-manufacturing'))) : '',
            default => '',
        };
        $label = $status === Positions::SCRAPPED ? '' : $this->service->lotLabelButton($lot);

        if ($inner === '') {
            return $label;
        }

        // One row of buttons, the label's beside the others; each act and the label's dialog bring a form of their own.
        return '<div class="taxmod-mf-judge">' . $inner . $label . '</div>';
    }

    /**
     * D-1624, his word 01.12. 11:45 «Gesamttest … wie bei dem Bau auch»: the test time of the boards passed now, for all of
     * them (divided) or for one, preset with the material's last test time per board; and the parts still without price,
     * each leading to its stock — passing goes on, the price stays «unvollständig» until «Preis neu berechnen».
     *
     * @param list<int> $lots the boards it may pass
     */
    public function testTime(string $form, array $lots, int $material, bool $several, int $order = 0): string
    {
        if (! $this->service->canRecalculate()) {
            return '';
        }

        // D-1625: the time on the order's test clock first — the time of all boards tested since; else the last per board.
        $recorded = $order > 0 ? $this->service->recordedTestMinutes($order) : null;
        $last     = $recorded ?? $this->service->lastTestMinutes($material);
        $scope    = SelectMarkup::of('time_for', [
            'all' => $several ? __('all selected pieces (is split)', 'taxmod-manufacturing') : __('this piece', 'taxmod-manufacturing'),
            'one' => __('per piece', 'taxmod-manufacturing'),
        ], 'all', false, $form);
        $html  = '<p><label>' . esc_html__('Test time', 'taxmod-manufacturing') . ' '
            . ListPage::field(InputKind::Line, 'test_minutes', $last === null ? '' : TimeText::clock($last), ['form' => $form, 'size' => 8, 'placeholder' => '0:30:00']) . '</label></p>'
            . ($recorded === null ? '' : '<p class="description">' . esc_html(sprintf(__('From the order\'s time entries: %s. Charged when the last open piece has passed.', 'taxmod-manufacturing'), TimeText::clock($recorded))) . '</p>')
            . '<p><label>' . esc_html__('Time applies to', 'taxmod-manufacturing') . ' ' . $scope . '</label></p>'
            . '<p class="description">' . esc_html__('The piece price becomes final: parts at today\'s values + staging + production + test. Empty: without test time.', 'taxmod-manufacturing') . '</p>';
        $missing = $this->service->missingPrices($lots);

        if ($missing === []) {
            return $html;
        }

        $items = '';

        foreach ($missing as $thing => $name) {
            $url    = $this->service->stockUrl($thing);
            $label  = $name === '' ? '#' . $thing : $name;
            $items .= '<li>' . ($url === null ? esc_html($label) : OrdersPage::linkTo($url, $label)) . '</li>';
        }

        return $html . '<div class="notice notice-warning inline"><p>' . esc_html__('Without price — first enter the value per piece in the stock, otherwise the price stays «incomplete» (later «Recalculate price»):', 'taxmod-manufacturing') . '</p><ul>' . $items . '</ul></div>';
    }

    /**
     * 0.0.91, Stefan 20.11. 19:02 «beim ersten Mal nicht gespeichert»: each act of a row is a form of its own, so a box the
     * act needs can be `required` without blocking the others — an empty «Befund» is stopped in the dialog, not refused at
     * the server with a message far up the page.
     */
    private ?LaterSection $later = null;

    /** @var array{plan: array<int, list<array<string, mixed>>>, protocols: array<int, list<array<string, mixed>>>, first: list<int>, serials: array<int, string>, keeps: bool}|null B25: read once per render */
    private ?array $tests = null;

    private function pieceMarks(int $lot): string
    {
        $serial = (string) ($this->tests['serials'][$lot] ?? '');
        $first  = in_array($lot, $this->tests['first'] ?? [], true);

        return ($serial === '' ? '' : '<br><span class="description">' . esc_html($serial) . '</span>')
            . ($first ? '<br><strong>' . esc_html__('First article', 'taxmod-manufacturing') . '</strong>' : '');
    }

    /**
     * B25: the test plan of the first of these boards that has one — an order builds one revision (D-1830), so its boards share it.
     *
     * @param list<int> $lots
     * @return list<array<string, mixed>>
     */
    private function planOf(array $lots): array
    {
        foreach ($lots as $lot) {
            if (($this->tests['plan'][$lot] ?? []) !== []) {
                return array_values($this->tests['plan'][$lot]);
            }
        }

        return [];
    }

    /**
     * B25 (Entwicklung §4): the revision's test steps to fill in — ok / not ok, the measured value of a measuring point (with
     * target ± tolerance) or measurement, the firmware version. Empty stays «not entered»; a failed step refuses «Bestanden».
     * Nothing while the stock keeps no protocols or the revision has no steps.
     *
     * @param list<array<string, mixed>> $plan
     */
    private function checklist(string $form, array $plan, bool $several, string $prefix = self::STEPS_PASSED): string
    {
        if ($plan === [] || ! ($this->tests['keeps'] ?? false)) {
            return '';
        }

        $rows = [];

        foreach ($plan as $n => $step) {
            $name  = $prefix . '[' . $n . ']';
            $kind  = (string) ($step['kind'] ?? 'check');
            $soll  = match ($kind) {
                // translators: 1: target value, 2: tolerance
                'point' => $step['target'] === null ? '' : sprintf(__('Target %1$s ± %2$s', 'taxmod-manufacturing'), ListPage::number((float) $step['target']), ListPage::number((float) ($step['tolerance'] ?? 0.0))),
                default => '',
            };
            // Earth 196: the unit's symbol («V») the stock gives with the step (Lager ≥ 1.9.7), behind the field and the target.
            $unit  = trim((string) ($step['symbol'] ?? ''));
            $soll  = $soll === '' || $unit === '' ? $soll : $soll . ' ' . $unit;
            $input = match ($kind) {
                'point', 'measure' => ListPage::field(InputKind::Decimal, $name . '[value]', '', ['form' => $form, 'size' => 8, 'label' => (string) $step['instruction']]) . ($unit === '' ? '' : ' ' . esc_html($unit)) . ($soll === '' ? '' : ' <span class="description">' . esc_html($soll) . '</span>'),
                'firmware'         => ListPage::field(InputKind::Line, $name . '[version]', (string) ($step['firmware'] ?? ''), ['form' => $form, 'size' => 16, 'label' => (string) $step['instruction']]),
                default            => '',
            };
            $tick  = ListPage::field(InputKind::Choice, $name . '[ok]', '', ['form' => $form, 'choices' => ['ok' => __('ok', 'taxmod-manufacturing'), 'nok' => __('not ok', 'taxmod-manufacturing')]]);
            $rows[] = [esc_html((string) $step['instruction']) . (($step['firmware'] ?? '') !== '' && $kind !== 'firmware' ? ' <span class="description">(' . esc_html((string) $step['firmware']) . ')</span>' : ''), $tick, $input];
        }

        return '<h4>' . esc_html__('Test steps', 'taxmod-manufacturing') . '</h4>'
            . Table::plain([[__('Step', 'taxmod-manufacturing')], [__('Result', 'taxmod-manufacturing')], [__('Value', 'taxmod-manufacturing')]], $rows)
            . '<p class="description">' . esc_html($several
                ? __('Applies to every selected piece. Different measured values per piece: use the piece\'s own button. Empty = not entered.', 'taxmod-manufacturing')
                : __('Empty = not entered. A step outside its tolerance or «not ok» is no pass — then «Rework …».', 'taxmod-manufacturing')) . '</p>';
    }

    /**
     * B25/B27 (Stefan 23.12. «Prüfbericht ohne Nr. am Auftrag, mit Nr. am Stück»): the order's test report from each piece's latest
     * protocol — per step how many passed and failed and the measured range; with serial numbers a column per piece. The first
     * article is named. Nothing until a protocol with steps exists.
     *
     * @param array<int, array<string, mixed>> $lots
     */
    private function report(array $lots): string
    {
        $data = $this->tests;

        if ($data === null || ! $data['keeps']) {
            return '';
        }

        $plan      = $this->planOf(array_keys($lots));
        $protocols = array_intersect_key($data['protocols'], $lots);
        $tested    = array_filter($protocols, static fn (array $list): bool => $list !== []);

        if ($tested === []) {
            return '';
        }

        $rows    = TestReport::rows($plan, $protocols);
        $serials = array_filter(array_intersect_key($data['serials'], $tested), static fn (string $s): bool => $s !== '');
        $first   = array_values(array_intersect($data['first'], array_keys($lots)));
        $number  = static fn (string $cell): string => is_numeric($cell) ? ListPage::number((float) $cell) : $cell;
        $grid    = [];

        if ($serials !== []) {
            $pieces = array_keys($tested);
            $head   = [[__('Step', 'taxmod-manufacturing')], ...array_map(static fn (int $lot): array => [($serials[$lot] ?? '') !== '' ? $serials[$lot] : '#' . $lot], $pieces)];

            foreach ($rows as $row) {
                $grid[] = [esc_html($row['instruction']), ...array_map(static fn (int $lot): string => esc_html($number($row['pieces'][$lot] ?? '—')), $pieces)];
            }
        } else {
            $head = [[__('Step', 'taxmod-manufacturing')], [__('Passed', 'taxmod-manufacturing')], [__('Failed', 'taxmod-manufacturing')], [__('Measured', 'taxmod-manufacturing')]];

            foreach ($rows as $row) {
                $range  = $row['min'] === null ? '—' : ListPage::number($row['min']) . ($row['max'] !== $row['min'] ? ' – ' . ListPage::number((float) $row['max']) : '');
                $unit   = trim((string) ($row['symbol'] ?? ''));
                $grid[] = [esc_html($row['instruction']), esc_html((string) $row['passed']), esc_html((string) $row['failed']), esc_html($range === '—' || $unit === '' ? $range : $range . ' ' . $unit)];
            }
        }

        $firstText = $first === [] ? '' : '<p>' . esc_html__('First article:', 'taxmod-manufacturing') . ' ' . implode(', ', array_map(fn (int $lot): string => $this->lot($lot, (int) ($lots[$lot]['thing'] ?? 0)), $first)) . '</p>';
        /* translators: 1: pieces tested, 2: tests in all */
        $count     = sprintf(__('%1$d pieces tested, %2$d tests in all.', 'taxmod-manufacturing'), count($tested), array_sum(array_map('count', $tested)));

        return '<h3>' . esc_html__('Test report', 'taxmod-manufacturing') . '</h3>' . $firstText . '<p class="description">' . esc_html($count) . '</p>'
            . ($plan === [] ? '' : Table::plain($head, $grid));
    }

    /** D-1653: «Bestanden» asks each position still «später» — refilled or not supplied. */
    private function later(): LaterSection
    {
        return $this->later ??= new LaterSection($this->service, $this->nonce, $this->tab);
    }

    private function rowForm(BuildOrder $order, int $lot, string $id, string $inner): string
    {
        return '<form method="post" id="' . esc_attr($id) . '" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . wp_nonce_field($this->nonce, '_wpnonce', true, false)
            . $this->hidden(['order' => (string) $order->id, 'tab' => $this->tab, 'selected[]' => (string) $lot], $id)
            . $inner . '</form>';
    }

    /**
     * D-1609, Stefan 01.12. «Preis neu berechnen» (D-1425): beside a price marked «unvollständig», and since D-1645 beside one
     * marked «veraltet» (D-1627: a lot the build took is worth otherwise today); one press, no dialog — the parts take today's
     * value of the lots the build took, time and set-up stay, nothing is booked.
     *
     * @param array<string, mixed> $cost
     */
    private function recalculate(BuildOrder $order, int $lot, array $cost): string
    {
        if ((($cost['complete'] ?? true) && ! ($cost['outdated'] ?? false)) || ! $this->service->canRecalculate()) {
            return '';
        }

        $id = 'taxmod-mf-recalculate-' . $lot;

        return $this->rowForm($order, $lot, $id, ListPage::button(__('Recalculate price', 'taxmod-manufacturing'), '', false, 'action', self::RECALCULATE, $id));
    }

    /**
     * Stefan 30.11. 20:31 «Das ist Bestand zum Platz, oder? Sollte da der Link sein»: where the board lies now, leading to that
     * place's stock in the stock module.
     *
     * @param array<int, string> $names
     */
    private function place(int $place, array $names): string
    {
        if ($place <= 0) {
            return '—';
        }

        $url = $this->service->placeUrl($place);

        // Nacht-Review 12.12. (fertigung-b 16): through the renderer, which marks the change of area (D-1680).
        return $url === null ? esc_html($names[$place] ?? '#' . $place) : OrdersPage::linkTo($url, $names[$place] ?? '#' . $place);
    }

    /**
     * The piece's material by its name, leading to its stock (Nacht-Review 12.12., fertigung-b 15).
     *
     * @param array<int, string> $names
     */
    private function material(int $thing, array $names): string
    {
        $url = $this->service->stockUrl($thing);

        return $url === null ? esc_html($names[$thing] ?? '#' . $thing) : OrdersPage::linkTo($url, $names[$thing] ?? '#' . $thing);
    }

    /**
     * D-1425, his word 17.11. «der presi soll transparent sein»: the frozen price of a board, opened to its lines.
     *
     * @param array<string, mixed> $cost
     * @param array<int, string> $names
     */
    private function cost(array $cost, array $names): string
    {
        // D-1500: an amount through the one money block (D-1425 reckons in euro).
        $money  = static fn (float|int|string|null $n): string => ListPage::money((float) $n, 'EUR');
        $number = static fn (float|int|string|null $n): string => ListPage::number((float) $n);
        $lines  = '';

        foreach ((array) ($cost['parts'] ?? []) as $part) {
            $name   = $names[(int) ($part['thing'] ?? 0)] ?? '#' . (int) ($part['thing'] ?? 0);
            $price  = $part['unit_price'] === null ? __('without price', 'taxmod-manufacturing') : $money($part['unit_price']) . ' = ' . $money((float) $part['quantity'] * (float) $part['unit_price']);
            $marker = ($part['source'] ?? '') === 'last_purchase' ? ' ' . __('(price of the last order item)', 'taxmod-manufacturing') : '';
            $lines .= '<li>' . esc_html($number($part['quantity']) . ' × ' . $name . ': ' . $price . $marker) . '</li>';
        }

        $setup = (array) ($cost['setup'] ?? []);
        $work  = (array) ($cost['work'] ?? []);
        /* translators: 1: hours, 2: wage, 3: boards, 4: amount */
        $lines .= '<li>' . esc_html(sprintf(__('Staging: %1$s h × %2$s ÷ %3$d pieces = %4$s', 'taxmod-manufacturing'), $number($setup['hours'] ?? 0), $money($setup['wage'] ?? 0), (int) ($setup['divisor'] ?? 1), $money($setup['amount'] ?? 0))) . '</li>';
        /* translators: 1: minutes, 2: wage, 3: amount */
        $lines .= '<li>' . esc_html(sprintf(__('Labour: %1$s min × %2$s per hour = %3$s', 'taxmod-manufacturing'), $number($work['minutes'] ?? 0), $money($work['wage'] ?? 0), $money($work['amount'] ?? 0))) . '</li>';

        // Stefan 06.12.2026: the flat consumables per solder joint.
        if (is_array($cost['consumables'] ?? null) && (float) ($cost['consumables']['amount'] ?? 0) > 0) {
            $use = $cost['consumables'];
            /* translators: 1: joints, 2: amount */
            $lines .= '<li>' . esc_html(sprintf(__('Consumables: %1$d solder joints, flat rate = %2$s', 'taxmod-manufacturing'), (int) ($use['joints'] ?? 0), $money($use['amount']))) . '</li>';
        }

        // D-1624: the test time, once the board passed.
        if (is_numeric($cost['test']['minutes'] ?? null)) {
            /* translators: 1: minutes, 2: wage, 3: amount */
            $lines .= '<li>' . esc_html(sprintf(__('Test: %1$s min × %2$s per hour = %3$s', 'taxmod-manufacturing'), $number($cost['test']['minutes']), $money($cost['test']['wage'] ?? 0), $money($cost['test']['amount'] ?? 0))) . '</li>';
        }

        foreach ((array) ($cost['scrap'] ?? []) as $scrap) {
            $lines .= '<li>' . esc_html(sprintf(__('Scrap (not included): %1$s × %2$s', 'taxmod-manufacturing'), $number($scrap['quantity'] ?? 0), $names[(int) ($scrap['thing'] ?? 0)] ?? '#' . (int) ($scrap['thing'] ?? 0))) . '</li>';
        }

        $total = $money($cost['total'] ?? 0) . match (true) {
            ! ($cost['complete'] ?? true) => ' ' . __('(incomplete)', 'taxmod-manufacturing'),
            // D-1645, D-1627: frozen, but a lot the build took is worth otherwise today.
            (bool) ($cost['outdated'] ?? false) => ' ' . __('(outdated)', 'taxmod-manufacturing'),
            default => '',
        };

        return '<details><summary>' . esc_html($total) . '</summary><ul>' . $lines . '</ul></details>';
    }

    private function state(string $status): string
    {
        [$word, $class] = match ($status) {
            Positions::DONE     => [__('Done', 'taxmod-manufacturing'), 'ok'],
            Positions::REWORK   => [__('Rework', 'taxmod-manufacturing'), 'warn'],
            Positions::SCRAPPED => [__('Scrapped', 'taxmod-manufacturing'), 'info'],
            default             => [__('In test', 'taxmod-manufacturing'), 'info'],
        };

        return '<span class="taxmod-mf-status taxmod-mf-status-' . esc_attr($class) . '">' . esc_html($word) . '</span>';
    }

    /** The lot's own line in its material's stock page (his rule 15.11.: stock objects link to the stock module). */
    private function lot(int $lot, int $thing): string
    {
        $page = \TaxmodStock\WordPress\Admin\StockPage::class;

        if (! class_exists($page) || ! method_exists($page, 'lotUrl')) {
            return esc_html('#' . $lot);
        }

        return OrdersPage::linkTo($page::lotUrl($thing, $lot), '#' . $lot);
    }

    /** @param array<string, string> $fields */
    private function hidden(array $fields, string $form): string
    {
        $html = '';

        foreach ($fields as $name => $value) {
            $html .= '<input type="hidden" form="' . esc_attr($form) . '" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
        }

        return $html;
    }
}
