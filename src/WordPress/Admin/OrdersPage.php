<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\WordPress\Admin\Table;
use Taxmod\Core\Renderer\DecimalText;
use Taxmod\Core\Renderer\Control;
use Taxmod\WordPress\Draw\ControlMarkup;
use Taxmod\WordPress\Draw\GridMarkup;
use Taxmod\WordPress\Draw\SelectMarkup;
use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\StatusBar;
use Taxmod\WordPress\Admin\RecordPick;
use TaxmodManufacturing\Core\AssemblyOrder;
use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\Core\Demand;
use TaxmodManufacturing\Core\Staging;
use TaxmodManufacturing\Core\Stopwatch;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\Core\Positions;
use TaxmodManufacturing\Core\ProjectLinks;
use TaxmodManufacturing\Core\ProjectOverview;
use TaxmodManufacturing\WordPress\ManufacturingService;

/**
 * Fertigung › Aufträge (D-1142): the build orders in the shared list template (D-989). A row's details show the order's
 * box and, board by board, its step, note and parts list with needed · in the box · missing (D-1145, D-1146); every act on the
 * order stands behind a dialog (D-1063). Returns strings (CD-8).
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/fertigung/konzept.md
 */
final class OrdersPage
{
    public const SLUG = \TaxmodManufacturing\WordPress\Plugin::ORDERS_PAGE;

    /**
     * His word 2026-11-14: the menu under Fertigung holds the points of the process bar. Each point is a module page of its own,
     * all drawn by this page; the open view follows from the page's slug, so menu and arrow are the same place.
     */
    public const VIEWS = [
        'boxes'          => self::SLUG,
        'revisions'      => self::SLUG . '-revisionen',
        'order_planned'  => self::SLUG . '-angelegt',
        'order_staging'  => self::SLUG . '-bereitstellung',
        'order_building' => self::SLUG . '-in-fertigung',
        'order_test'     => self::SLUG . '-test',
        'order_done'     => self::SLUG . '-fertiggestellt',
        'order_failed'   => self::SLUG . '-fehlgeschlagen',
        'cancelled'      => self::SLUG . '-abgebrochen',
    ];

    /** @return array<string, string> view → its name, the same for the menu point and the arrow */
    public static function viewLabels(): array
    {
        return [
            // Stefan 26.11. «A»: «Projekte» replaces «Projektgebinde» — orders grow out of the project, not out of its box.
            'boxes'          => __('Projekte', 'taxmod-manufacturing'),
            'revisions'      => __('Revisionen', 'taxmod-manufacturing'),
            'order_planned'  => __('In Planung', 'taxmod-manufacturing'),
            'order_staging'  => __('In Bereitstellung', 'taxmod-manufacturing'),
            'order_building' => __('In Bau', 'taxmod-manufacturing'),
            'order_test'     => __('In Test', 'taxmod-manufacturing'),
            // Prüftor 20.11. (3b): the orders with a board in «Nacharbeit» — a view stacked under «In Test», no status, no menu point.
            'order_rework'   => __('Nacharbeit', 'taxmod-manufacturing'),
            'order_done'     => __('Fertig', 'taxmod-manufacturing'),
            'order_failed'   => __('Fehlgeschlagen', 'taxmod-manufacturing'),
            'cancelled'      => __('Abgebrochen', 'taxmod-manufacturing'),
        ];
    }

    /** Every view the list knows; «open», «done» and «all» stay for old links. */
    public const TABS = ['boxes', 'revisions', 'open', 'done', 'cancelled', 'all', 'order_planned', 'order_staging', 'order_building', 'order_test', 'order_rework', 'order_done', 'order_failed'];

    public const ACTION = 'taxmod_manufacturing';

    public const BULK_DELETE = 'taxmod_manufacturing_delete';

    public const BULK_REOPEN = 'taxmod_manufacturing_reopen';

    /** Stefan 21.11. 10:30 «zurück in Planung und vor in Bau, dass das klar ist»: the steps as bulk choices. */
    public const BULK_STAGING = 'taxmod_manufacturing_to_staging';

    public const BULK_BUILDING = 'taxmod_manufacturing_to_building';

    public const BULK_BACK = 'taxmod_manufacturing_back';
    /** Stefan 01.12. 06:40 «Es gibt keinen Weg, um zurück nach Tests zu gehen. Weder als Mehrfachaktion noch als Button.» */
    public const BULK_BACK_TEST = 'taxmod_manufacturing_back_test';
    /** Stefan 01.12. 06:59: the row's steps as icons — dashicons, each with its tooltip. */
    private const ICON_BACK    = 'arrow-left-alt';
    private const ICON_FORWARD = 'arrow-right-alt';
    private const ICON_DELETE  = 'trash';
    // Stefan 13.12.: «Ausschuss …» read as «Position löschen» under the bin — scrap has its own sign.
    private const ICON_SCRAP   = 'warning';
    private const ICON_CREATE  = 'plus-alt2';
    /** D-1611: every step has its way back, as a button and as a bulk action — here «Test» → «Bau». */
    public const BULK_BACK_BUILD = 'taxmod_manufacturing_back_build';
    /** D-1616 with D-1611 (Live-Check 80): «In Test →» as a button and as a bulk action — every open piece fitted, then finished. */
    public const BULK_FIT_FINISH = 'taxmod_manufacturing_fit_finish';
    /** Stefan 08.12. «drüber gehen … ja, alles ist da»: «Fertigstellen» of many orders in «Test» at once (D-1433 D as a bulk action). */
    public const BULK_FINISH_ALL = 'taxmod_manufacturing_finish_all';

    /**
     * The messages whose act holds no booking, so the change number takes it back (Nacht-Review 12.12., A7; D-1701: a booking
     * goes back by Storno or its step back, never by undo).
     */
    private const UNDOABLE = ['head', 'deleted', 'timer_started', 'timer_stopped', 'price_recalculated', 'price_still_incomplete'];

    public const STEPPING = [self::BULK_STAGING, self::BULK_BUILDING, self::BULK_BACK];

    /** @var list<string> the admin-post actions this page answers */
    /** D-1403: the pick list's choices of its one bulk selection. */
    public const BULK_PICK = StagingSection::PICK;

    public const BULK_RESERVE = StagingSection::RESERVE;

    /** D-1403: the fitting table's choices of its one bulk selection (his word 17.11. «keine kästchen am anfang für bulk operation»). */
    public const BULK_FIT_FULL = 'taxmod_manufacturing_fit_full';

    public const BULK_FIT_NONE = 'taxmod_manufacturing_fit_none';

    public const BULK_UNUSE = 'taxmod_manufacturing_unuse';

    public const BULK_USE = 'taxmod_manufacturing_use';

    /** D-1652: «Später bestücken» and its way back «Doch jetzt bestücken» (a refill: the finished boards' parts are booked). */
    public const BULK_LATER = 'taxmod_manufacturing_later';

    public const BULK_NOW = 'taxmod_manufacturing_now';

    public const FITTING = [self::BULK_FIT_FULL, self::BULK_FIT_NONE, self::BULK_UNUSE, self::BULK_USE, self::BULK_LATER, self::BULK_NOW];

    /** D-1615: scrap of positions in a dialog, and its Storno with the replacement from the head's «Gebucht». */
    public const BULK_SCRAP = 'taxmod_manufacturing_scrap_parts';

    public const CANCEL_SCRAP = 'taxmod_manufacturing_cancel_scrap';

    public const ACTIONS = [self::ACTION, self::BULK_DELETE, self::BULK_REOPEN, self::BULK_BACK_TEST, self::BULK_BACK_BUILD, self::BULK_FIT_FINISH, self::BULK_FINISH_ALL, ...self::STEPPING, StagingSection::PICK, StagingSection::RESERVE, StagingSection::CHANGE, StagingSection::RELEASE, StagingSection::REMEMBER, StagingSection::FORGET, StagingSection::WITHDRAW, ...self::FITTING, ...TestSection::ACTIONS, self::BULK_SCRAP, self::CANCEL_SCRAP, StagingSection::CANCEL_PICK, ...LaterSection::ACTIONS];

    public const NONCE = 'taxmod_manufacturing';

    private const FORM = 'taxmod-mf-bulk';

    /** @var array<int, string>|null read once per page, however many «Neuer Auftrag» dialogs it draws (CD-7) */
    /** The process bar of the list, drawn by {@see self::content()} and placed by the page into its first card. */
    private string $processBar = '';

    /**
     * An order opened as the modeller's record page (D-1665, D-1675), kept by the content and drawn by render().
     *
     * @var array<string, mixed>|null
     */
    private ?array $opened = null;

    private ?array $projects = null;

    /** @var array<int, array<int, string>>|null */
    private ?array $boards = null;
    /** @var array<string, string> Review F5: order:assembly → its category chooser, drawn once per page */
    private array $choosers = [];

    /** @var array<int, ?int> revision → its board material, as the list read them once (D-1616) */
    private array $materials = [];

    public function __construct(private readonly ManufacturingService $service = new ManufacturingService())
    {
    }

    public function render(): string
    {
        if (! class_exists(ListPage::class)) {
            return '<div class="notice notice-error"><p>' . esc_html__('Der Taxonomy Modeller ist zu alt: die gemeinsame Listenansicht fehlt.', 'taxmod-manufacturing') . '</p></div>';
        }

        $base    = dirname(__DIR__, 3) . '/wp_tax_manufacturing.php';
        $version = (string) TAXMOD_MANUFACTURING_VERSION;
        wp_enqueue_style('taxmod-mf-page', plugins_url('assets/manufacturing.css', $base), [], $version);
        wp_enqueue_script('taxmod-mf-page', plugins_url('assets/manufacturing.js', $base), [], $version, true);
        // D-1615: «Bestand hinzufügen» in the fitting uses the material search's script, whether the staging is drawn or not.
        wp_enqueue_script('taxmod-mf-assign', plugins_url('assets/assign.js', $base), [], $version, true);

        // D-1373, D-1186: the page stands in the modeller's template, not in a frame of its own.
        // Live-Check 38: «Projekte» and «Revisionen» are no list of orders and carry their own name; an order's page stays «Aufträge».
        $view  = absint($_GET['auftrag'] ?? 0) === 0 ? $this->tab() : '';
        $title = in_array($view, ['boxes', 'revisions'], true) ? self::viewLabels()[$view] : __('Aufträge', 'taxmod-manufacturing');

        $content = $this->content();

        if ($this->opened !== null) {
            $record            = $this->opened;
            $record['summary'] = $content . $record['summary'];

            return Screen::record(__('Fertigung', 'taxmod-manufacturing'), $record, (string) TAXMOD_MANUFACTURING_VERSION, __('Logistik', 'taxmod-manufacturing'));
        }

        // D-1675: the process bar stands in the first card, under the head with the log line.
        // D-1675 (1), final drawing: «Logistik › Fertigung – …» — the module is the logistics menu, Fertigung its area.
        return ListPage::page(__('Fertigung', 'taxmod-manufacturing') . ' – ' . $title, [], [['html' => $content]], (string) TAXMOD_MANUFACTURING_VERSION, __('Logistik', 'taxmod-manufacturing'), '', $this->processBar);
    }

    private function content(): string
    {
        $html = $this->notice();

        $missing = $this->service->structure()->missing();

        if ($missing !== []) {
            return $html . '<div class="notice notice-warning"><p>' . esc_html__('Das Modell der Fertigung ist noch nicht eingespielt. Es fehlen:', 'taxmod-manufacturing') . ' <code>' . esc_html(implode(', ', $missing)) . '</code></p></div>';
        }

        $asked = sanitize_key((string) ($_GET['tab'] ?? ''));

        if ($asked !== '' && ! in_array($asked, self::TABS, true)) {
            return $html . '<div class="notice notice-error"><p>' . esc_html__('Diese Ansicht gibt es nicht.', 'taxmod-manufacturing')
                . ' ' . self::linkTo($this->url(['tab' => 'boxes']), __('Zu den Projekten', 'taxmod-manufacturing')) . '</p></div>';
        }

        // Stefan 01.12. «Projektverwaltung im Logistik-Modul»: a project and a revision open on the module's own page.
        $revision = $this->tab() === 'revisions' ? absint($_GET['revision'] ?? 0) : 0;
        $project  = $this->tab() === 'boxes' ? absint($_GET['projekt'] ?? 0) : 0;

        if ($revision > 0) {
            $board = $this->service->boardsOfRevisions([$revision])[$revision] ?? 0;

            if ($board > 0) {
                $this->opened = $this->pages()->revision($revision, $this->createFor($this->service->projectOfBoard($board)));

                return $html;
            }

            return $html . '<div class="notice notice-error"><p>' . esc_html(sprintf(__('#%s ist keine Revision eines Bauplans.', 'taxmod-manufacturing'), $revision)) . '</p></div>' . $this->revisionList();
        }

        if ($this->tab() === 'revisions') {
            return $html . $this->revisionList();
        }

        if ($project > 0) {
            $this->projects ??= $this->service->projects();

            if (! isset($this->projects[$project])) {
                return $html . '<div class="notice notice-error"><p>' . esc_html(sprintf(__('#%s ist kein Projekt.', 'taxmod-manufacturing'), $project)) . '</p></div>';
            }

            try {
                // Nacht-Review 12.12. (fertigung-a 6): the step the boards give, so an order's link names the menu point of its step.
                $open = array_values(array_filter($this->service->derived($this->service->orders()), static fn (BuildOrder $o): bool => $o->project === $project && ! $o->isClosed()));
            } catch (ManufacturingError $error) {
                return $html . '<div class="notice notice-error"><p>' . esc_html($this->message($error)) . '</p></div>';
            }

            $orders = $open === [] ? '<p>—</p>' : '<ul>' . implode('', array_map(fn (BuildOrder $o): string => '<li>' . self::linkTo($this->orderUrl($o), $o->label) . '</li>', $open)) . '</ul>';

            $this->opened = $this->pages()->project($project, $this->createFor($project), $this->revisionList($project), $orders);

            return $html;
        }

        try {
            $orders = $this->service->orders();
        } catch (ManufacturingError $error) {
            return $html . '<div class="notice notice-error"><p>' . esc_html($this->message($error)) . '</p></div>';
        }

        $detail = absint($_GET['auftrag'] ?? 0);

        if ($detail !== 0) {
            return $html . $this->detail($orders, $detail);
        }

        // D-1433 A: the steps from «In Fertigung» on are what the boards say, read for all orders at once.
        $orders = $this->service->derived($orders);

        $tab   = $this->tab();
        $in    = static fn (string $step): int => count(array_filter($orders, static fn (BuildOrder $o): bool => $o->step === $step));
        // D-1300, D-1197, D-1325: the process as arrow tiles with their counts, starting at the project boxes an order grows
        // out of; «Abgebrochen» ends it beside «Fertiggestellt». «Offen» fell away: it counted what «Angelegt» counts (his word 13.11.).
        $boxes = $this->service->projectBoxes();
        $this->projects ??= $this->service->projects();
        $name  = self::viewLabels();
        $steps = array_values(array_filter([
            ['boxes', $name['boxes'], count($this->projects)],
            ['order_planned', $name['order_planned'], $in('order_planned')],
            $this->service->structure()->hasValue('order_staging') ? ['order_staging', $name['order_staging'], $in('order_staging')] : null,
            ['order_building', $name['order_building'], $in('order_building')],
            $this->service->structure()->hasValue('order_test')
                ? [['order_test', $name['order_test'], $in('order_test')], ['order_rework', $name['order_rework'], count(array_filter($orders, fn (BuildOrder $o): bool => $this->inTab($o, 'order_rework')))]]
                : null,
        ]));
        $ends   = array_values(array_filter([['order_done', $name['order_done'], $in('order_done')],
            // Stefan 05.12.2026: no more cancelling; «Abgebrochen» stays only while old cancelled orders are there.
            $this->service->canFail() ? ['order_failed', $name['order_failed'], $in('order_failed')] : null, $in('order_cancelled') > 0 || $tab === 'cancelled' ? ['cancelled', $name['cancelled'], $in('order_cancelled')] : null]));
        // D-1346: the two ends side by side came with the modeller 0.2.86; before it «Abgebrochen» stands beside as a tab.
        $stacked = version_compare(\Taxmod\WordPress\Plugin::VERSION, '0.2.86', '>=');
        $steps[] = $stacked ? $ends : $ends[0];
        $beside  = $stacked ? [] : array_slice($ends, 1);
        $shown = array_values(array_filter($orders, fn (BuildOrder $o): bool => $this->inTab($o, $tab)));

        // D-1526 (his word 20.11. 18:21 «eine Toolbar»): the bar, then the one row — bulk actions, «Neuer Auftrag», the count.
        $this->processBar = StatusBar::process($steps, $tab, fn (string $slug): string => $this->url(['tab' => $slug]), $beside, ['all', __('Alle', 'taxmod-manufacturing'), count($orders)]);
        $html .= $this->chooseBoards();

        // Nacht-Review 12.12., A15: «Projekte» lists projects — the bar counts them («113 Projekte», not «4 Aufträge») and offers
        // no bulk action of the orders, which could reach none of its rows.
        if ($tab === 'boxes') {
            return $html . Bar::list(sprintf(_n('%d Projekt', '%d Projekte', count($this->projects), 'taxmod-manufacturing'), count($this->projects)), '', '', false, $this->createAction())
                . $this->projectList($orders, $boxes);
        }

        $html .= Bar::bulk(self::FORM, self::NONCE, $this->bulkChoices($tab),
            sprintf(_n('%d Auftrag', '%d Aufträge', count($shown), 'taxmod-manufacturing'), count($shown)), '<div class="alignleft actions taxmod-list-buttons">' . $this->createAction() . '</div>',
            // Live check 21.11. C3: the rows no longer open (Stefan 21.11. 10:32 «aufklappen weg»), so «Expand all» went with them (D-1183).
            false, match ($tab) { 'order_building' => $this->fitFinishBulk(), 'order_test', 'order_rework' => $this->finishAllBulk(), default => [] })
            // Nacht-Review 12.12. (fertigung-a 4): the bulk form names its list, so the act comes back to it, not to «Projekte».
            . $this->hidden(['tab' => $tab], self::FORM);

        // The orders sharing a box with a shown one count too: the box serves them in turn (his word 16.11., Atari).
        $boxes            = array_flip(array_filter(array_map(static fn (BuildOrder $o): int => (int) $o->box, $shown)));
        $related          = array_values(array_filter($orders, static fn (BuildOrder $o): bool => in_array($o, $shown, true) || (! $o->isClosed() && isset($boxes[(int) $o->box]))));
        [$lists, $labels] = $this->context($related);
        $ids              = array_map(static fn (BuildOrder $o): int => $o->id, $related);
        $reserved         = $this->service->reservedFor($ids, array_combine($ids, array_map(static fn (BuildOrder $o): ?int => $o->box, $related)));
        // His word 2026-11-15 «warum braucht er so lange … angelegt»: the boxes' contents in one read, not the ledger per order.
        $present          = $this->service->presentInEach(array_values(array_keys($boxes)));
        $assigned         = $this->service->assignments($ids);
        $own              = [];

        foreach ($related as $order) {
            $own[$order->id] = $this->service->assignedLists($order, $lists, $assigned[$order->id] ?? [], false);
        }

        // D-1642: what fits the positions' demands, from each box — one comparison for all orders (CD-7).
        $own = $this->service->fittingLists($own, array_map(static fn (BuildOrder $o): array => $present[(int) $o->box] ?? [], array_column(array_map(static fn (BuildOrder $o): array => [$o->id, $o], $related), 1, 0)));

        $given  = $this->service->givenInBox($ids, array_combine($ids, array_map(static fn (BuildOrder $o): ?int => $o->box, $related)));
        $shares = Demand::boxShares($related, $present, $given);
        $rows   = '';
        // His report 18.11. «3 Atari Card Reader … nicht ersichtlich, welcher es denn ist»: the board each order builds, read once.
        $made   = $this->boardNames(array_values(array_unique(array_merge([], ...array_map(static fn (BuildOrder $o): array => array_column($o->assemblies, 'revision'), $shown)))), $labels);
        // D-1616, Prüftor (CD-7): the board materials of every order in «Bau» on this page, read once for the «→ In Test» dialogs.
        $building        = array_filter($shown, static fn (BuildOrder $o): bool => $o->step === 'order_building' && ! $o->kit);
        $this->materials = $building === [] || ! $this->service->canReceive() ? [] : $this->service->existingMaterials(array_values(array_unique(array_merge([], ...array_map(static fn (BuildOrder $o): array => array_column($o->assemblies, 'revision'), $building)))));

        foreach ($shown as $order) {
            $rows .= $this->row($order, $labels, $made, $own[$order->id], Demand::of($order->assemblies, $own[$order->id], $order->count, $this->service->available($order, $reserved[$order->id] ?? [], $shares[$order->id] ?? [])));
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="10">' . esc_html__('Keine Aufträge.', 'taxmod-manufacturing') . '</td></tr>';
        }

        // Stefan 30.11.: short values get narrow columns with a breaking head, the text columns the room (ListPage::FIT, Modeller ≥ the release that has it).
        $fit = defined(ListPage::class . '::FIT') ? ListPage::FIT : '';

        return $html . Table::list([
            [__('Auftrag', 'taxmod-manufacturing')],
            [__('Projekt', 'taxmod-manufacturing')],
            [__('Stück', 'taxmod-manufacturing'), $fit ?: '5em'],
            [__('Status', 'taxmod-manufacturing'), $fit ?: '8em'],
            [__('Bestückt/Fertig', 'taxmod-manufacturing'), $fit ?: '9em'],
            [__('Gebinde', 'taxmod-manufacturing')],
            ...($this->endTab() ? [] : [[__('Fehlende Pos.', 'taxmod-manufacturing'), $fit ?: '8em']]),
            [__('Begonnen', 'taxmod-manufacturing'), $fit ?: '8em'],
        ], $rows);
    }

    /**
     * One order on its own page (D-1376): the status on top, the step back and forward, the order's fields — count and revision
     * while it is «Angelegt» — and below them what belongs to its status: the pick list, the fitting.
     *
     * @param list<BuildOrder> $orders
     */
    private function detail(array $orders, int $id): string
    {
        $found = array_values(array_filter($orders, static fn (BuildOrder $o): bool => $o->id === $id));
        $list  = $this->url(['tab' => $this->tab()]);

        if ($found === []) {
            return '<div class="notice notice-error"><p>' . esc_html__('Diesen Auftrag gibt es nicht.', 'taxmod-manufacturing')
                . ' ' . self::linkTo($list, __('Zur Liste', 'taxmod-manufacturing')) . '</p></div>';
        }

        // D-1433: the boards of the order, read once — their statuses, the order's step derived from them, the positions' list.
        $lots    = [];

        if (in_array($found[0]->step, ['order_building', 'order_test', 'order_done', 'order_failed'], true) && $this->service->canTest()) {
            try {
                $lots = $this->service->testLots($found[0]->id);
            } catch (ManufacturingError) {
                $lots = [];
            }
        }

        $order     = Positions::derive($found[0], $lots);
        // D-1551: a plan chosen and not yet saved is shown — the positions below follow the choice (Stefan 21.11. 10:34).
        $order     = $order->step === 'order_planned' && isset($_GET['taxmod_chosen']) ? $order->withRevisions($this->chosenPlans($order)) : $order;
        $counts    = Positions::counts($order, $lots);
        // Nacht-Review 12.12. (fertigung-a 6): opened from «Projekte» or by a bare link, «← Aufträge» leads to the list of the
        // order's step, not to the projects.
        $list      = $this->tab() === 'boxes' ? $this->url(['tab' => self::stepTab($order->step)]) : $list;
        // D-1624: «Fertigstellen» asks the test time of the boards it passes.
        $unfinished = array_keys(array_filter($lots, static fn (array $lot): bool => in_array(Positions::ofLot($lot['state']), [Positions::TEST, Positions::REWORK], true)));
        [$plain, $labels] = $this->context([$order]);
        $assigned = $this->service->assignments([$order->id])[$order->id] ?? [];
        $lists    = $this->service->assignedLists($order, $plain, $assigned);
        $share   = $this->boxShare($orders, $order) ?? $this->service->presentIn($order->box);
        $held    = $this->service->reservationRows($order->id);
        // Spec. §3: what counts as there is the box and what is reserved outside it; a reserved lot in the box counts once.
        $demand  = Demand::of($order->assemblies, $lists, $order->count, Staging::available($share, $held, $order->box));
        // E41 (e2e 12.12., «#94033» for FE2010A): a material that came in by assignment, mix or fit has its name too, in one read.
        $labels += $this->namesBeyond($labels, $lists, $held, array_keys($share));
        // Stefan 13.12. «zwischen Material und Bedarf»: where the parts of the fitting lie — the box and the reserved places.
        $where   = self::placesOfParts($order->box, $share, $held);
        $places  = array_values(array_diff(array_unique(array_merge([], ...array_values($where))), array_keys($labels)));
        $labels += $places === [] ? [] : $this->service->labelsOf($places);
        $missing = Demand::missingRows($demand);
        $name    = self::viewLabels();
        $staging = $this->service->structure()->hasValue('order_staging');
        $fitted  = self::isFitted($order);
        $started = in_array($order->step, ['order_building', 'order_test', 'order_done'], true) || ($order->step === 'order_cancelled' && $order->started !== null);
        $form    = 'taxmod-mf-step-' . $order->id;
        $steps   = array_values(array_filter([
            ['order_planned', $name['order_planned']],
            $staging ? ['order_staging', $name['order_staging']] : null,
            ['order_building', $name['order_building']],
            $this->service->structure()->hasValue('order_test') ? [['order_test', $name['order_test']], ['order_rework', $name['order_rework']]] : null,
            array_values(array_filter([['order_done', $name['order_done']], $this->service->canFail() ? ['order_failed', $name['order_failed']] : null, $order->step === 'order_cancelled' ? ['order_cancelled', $name['cancelled']] : null])),
        ]));

        // D-1376: the step back while nothing is fitted; else the left place leads to the list.
        $previous = match (true) {
            $order->step === 'order_staging'                => 'order_planned',
            $order->step === 'order_building' && ! $fitted => $staging ? 'order_staging' : 'order_planned',
            default                                         => '',
        };
        // His word 16.11. «wenn was reserviert ist kann ich das nicht mehr ändern, selbst wenn ich es zurück in angelegt schiebe»:
        // back to «Angelegt» gives the order's reservations free (D-1384: picking belongs to «Bereitstellung»); the box keeps its parts.
        // Nacht-Review 12.12. (Rückwege, D-1611): in «Test» with a piece tested (passed, in rework or scrapped) the way back to
        // «Bau» stays visible, greyed out with its reason — it was hidden or replaced by «← Übersicht», while the list's row offered it.
        $noBuild = self::refused('← ' . __('Zurück in Bau', 'taxmod-manufacturing'), __('Zurück in Bau geht nur, solange alle Stücke ungetestet auf «Test» liegen: fertige Stücke erst «← Zurück in Test», Stücke in Nacharbeit erst «Nacharbeit fertig …», verschrottete erst stornieren.', 'taxmod-manufacturing'));
        $back = match (true) {
            // D-1433 D, architecture 18.11.: the finished boards go back onto «Test», untested; before the completion only the undo.
            $counts[Positions::DONE] > 0 && in_array($order->step, ['order_test', 'order_done'], true) => $this->dialogForm('back_test', $order, '← ' . __('Zurück in Test', 'taxmod-manufacturing'), __('Zurück in Test', 'taxmod-manufacturing'),
                // Nacht-Review 12.12., A7 (D-1701): a booking goes back by its own step or Storno, never by the change number.
                esc_html(sprintf(_n('%d fertiges Stück geht zurück auf «Test», ungetestet. Wieder vor geht es mit «Bestanden» oder «Fertigstellen →».', '%d fertige Stück gehen zurück auf «Test», ungetestet. Wieder vor geht es mit «Bestanden» oder «Fertigstellen →».', $counts[Positions::DONE], 'taxmod-manufacturing'), $counts[Positions::DONE])),
                tooltip: __('Fertige Stücke zurück auf «Test», ungetestet.', 'taxmod-manufacturing')) . ($order->step === 'order_test' ? ' ' . $noBuild : ''),
            // Stefan 30.11. 20:35 «von fertig nach Test, von Test nach Bau kann man zurückstellen … dann müssen die Bestände wieder da
            // sein»: while no board is tested, the completion is taken back — the parts into the box, the boards out of the stock.
            $order->step === 'order_test' && $counts[Positions::DONE] === 0 && $counts[Positions::REWORK] === 0 && $counts[Positions::TEST] > 0
                => $this->dialogForm('back_build', $order, '← ' . __('Zurück in Bau', 'taxmod-manufacturing'), __('Zurück in Bau', 'taxmod-manufacturing'),
                    esc_html(sprintf(_n('Die Fertigmeldung wird zurückgenommen: %d Stück geht aus dem Bestand, die verbrauchten Teile kommen zurück ins Gebinde. Danach neu abschließen, mit Zeit und Preis.', 'Die Fertigmeldung wird zurückgenommen: %d Stück gehen aus dem Bestand, die verbrauchten Teile kommen zurück ins Gebinde. Danach neu abschließen, mit Zeit und Preis.', $counts[Positions::TEST], 'taxmod-manufacturing'), $counts[Positions::TEST])),
                    tooltip: __('Fertigmeldung zurücknehmen: Stücke aus dem Bestand, Teile zurück ins Gebinde.', 'taxmod-manufacturing')),
            $order->step === 'order_test'                          => $noBuild,
            // D-1611: a way back that cannot go now is refused with its reason, not hidden.
            $order->step === 'order_building' && $fitted          => self::refused('← ' . $name[$staging ? 'order_staging' : 'order_planned'], __('Zurück geht nur, solange nichts bestückt ist: zuerst die Bestückung je Position zurücknehmen (Positionen markieren → «Bestückt auf 0»).', 'taxmod-manufacturing')),
            // Nacht-Review 12.12. (fertigung-a 21): without a step back the page's own «← Aufträge» is the one way to the list.
            $previous === ''                                       => '',
            // Stefan 30.11. 20:04: «wenn der auf in Planung zurückklickt, dann soll irgendwie ein Hinweisdialog kommen, alle
            // Reservierungen werden gelöscht und müssen später neu zugeordnet werden»; what lies in the box is named (D-1384).
            $previous === 'order_planned' && $order->step === 'order_staging' => $this->dialogForm('back', $order, '← ' . $name[$previous], sprintf(__('Zurück nach «%s»', 'taxmod-manufacturing'), $name[$previous]),
                esc_html(self::backNote(count($held), count(array_filter($share, static fn (float $q): bool => $q > 0.0)))),
                tooltip: __('Zurück in die Planung; die Reservierungen werden freigegeben.', 'taxmod-manufacturing')),
            // Nacht-Review 12.12. (fertigung-b 23): out of «Bau» the page asks like the list's row does.
            default                                                => $this->dialogForm('back', $order, '← ' . $name[$previous], sprintf(__('Zurück nach «%s»', 'taxmod-manufacturing'), $name[$previous]),
                esc_html__('Der Auftrag geht einen Schritt zurück; Reservierungen und Gebinde bleiben.', 'taxmod-manufacturing'), tooltip: sprintf(__('Zurück nach «%s».', 'taxmod-manufacturing'), $name[$previous])),
        };

        $forward = match (true) {
            // Nacht-Review 12.12. (D-1683): the step forward stands in the page's bar, so it is no filled blue button.
            $order->step === 'order_planned' && $staging => ListPage::button($name['order_staging'] . ' →', '', false, 'do', 'staging', $form),
            in_array($order->step, ['order_planned', 'order_staging'], true) => $missing > 0 && $order->box !== null
                ? $this->dialogForm('building', $order, $name['order_building'] . ' →', __('Trotz Fehlteilen in Bau geben', 'taxmod-manufacturing'),
                    esc_html(sprintf(_n('Es fehlt noch %d Position. Der Auftrag bleibt mit «Fehlteile» markiert, bis alles da ist.', 'Es fehlen noch %d Positionen. Der Auftrag bleibt mit «Fehlteile» markiert, bis alles da ist.', $missing, 'taxmod-manufacturing'), $missing))
                    . '</p><p><label>' . esc_html__('Grund', 'taxmod-manufacturing') . '<br>' . ListPage::field(InputKind::Line, 'reason', '', ['required' => true, 'size' => 40]) . '</label>', tooltip: __('In Bau geben, obwohl noch Teile fehlen; mit Grund.', 'taxmod-manufacturing'))
                : ListPage::button($name['order_building'] . ' →', '', false, 'do', 'building', $form),
            // D-1419: «Fertigung abschließen» for the fully fitted boards; once all are completed the order is in «Test».
            $order->step === 'order_building' && ! $order->isFinished() && $this->service->structure()->hasField('assembly_done') => $this->finishDialog($order, $labels),
            $order->step === 'order_building' && $order->isFinished() && ! $this->service->structure()->hasValue('order_test') => ListPage::button($name['order_done'] . ' →', '', false, 'do', 'done', $form),
            // D-1433 D: «Fertigstellen» passes every open board and moves it to «Wareneingang Produktion».
            $order->step === 'order_test' => $this->dialogForm('finish_all', $order, __('Fertigstellen', 'taxmod-manufacturing') . ' →', __('Alle offenen Stücke fertigstellen', 'taxmod-manufacturing'),
                esc_html(sprintf(_n('%d offenes Stück gilt als bestanden und geht auf «Wareneingang Produktion». Zurück über «← Zurück in Test».', '%d offene Stück gelten als bestanden und gehen auf «Wareneingang Produktion». Zurück über «← Zurück in Test».', $counts[Positions::TEST] + $counts[Positions::REWORK], 'taxmod-manufacturing'), $counts[Positions::TEST] + $counts[Positions::REWORK])),
                tooltip: __('Alle offenen Stücke gelten als bestanden und gehen in den Wareneingang Produktion.', 'taxmod-manufacturing'),
                fields: $this->testSection()->testTime('', $unfinished, (int) ($lots[$unfinished[0] ?? 0]['thing'] ?? 0), true, $order->id)
                    // D-1653: each position still «später» is answered here — refilled or not supplied.
                    . (new LaterSection($this->service, self::NONCE, $this->tab()))->choices($order, '')),
            default => '',
        };

        // Stefan 20.11. 20:39: «der Speichern-Knopf auch in die Leiste» — the master data's 💾 joins its form from the one toolbar.
        // D-1625: in «Test» the 💾 stays for the typed test time.
        $actions = $order->isClosed() || ($order->step === 'order_test' && $this->service->testStopwatch() === null) ? [] : [$this->saveButton(self::headFormId($order))];

        // His word 17.11. 22:04 «warum ist der button gebinde leer räumen überall in fertigung zu sehen»: what is left goes back
        // once the order has ended, and only when something is left.
        if ($order->box !== null && $order->isClosed() && has_filter(ManufacturingService::RETURN_FILTER) && $this->service->presentIn($order->box) !== []) {
            $actions[] = $this->clearLink($order->box, __('Gebinde leer räumen', 'taxmod-manufacturing'));
        }

        // D-1475: the stopwatch while the parts are staged and the boards built, one icon square in the toolbar.
        // D-1612: once the head holds the time with its stopwatch, the toolbar's stays away.
        if (in_array($order->step, Stopwatch::STEPS, true) && $this->service->timeEntries() === null && $this->service->canTime() && $this->service->headStopwatch() === null) {
            $actions[] = $this->timerControl($order, $form);
        }

        // D-1464: the plan does not work — only from «Fertig», only for a built order.
        if ($order->step === 'order_done' && ! $order->kit && $this->service->canFail()) {
            $actions[] = $this->failDialog($order);
        }

        // Stefan 30.11. 20:29 «wieder aufnehmen, der Text ist perfekt für abgebrochen»: a finished order goes back step by step
        // («← Zurück in Test», then «← Zurück in Bau»), not by «Wieder aufnehmen», which its boards would undo at once.
        if ($order->step !== 'order_done' && $order->isClosed()) {
            $actions[] = $this->dialogForm('reopen', $order, __('Wieder aufnehmen', 'taxmod-manufacturing'), __('Wieder aufnehmen', 'taxmod-manufacturing'),
                esc_html__('Der Auftrag kommt zurück, mit dem Stand seiner Stücke.', 'taxmod-manufacturing'), tooltip: __('Abgebrochenen oder fehlgeschlagenen Auftrag zurückholen, mit dem Stand seiner Stücke.', 'taxmod-manufacturing'));
        }

        // Stefan 05.12.2026: «Löschen» instead of «Abbrechen» — only out of «Planung» or «Bereitstellung» (or an old «Abgebrochen»);
        // in «Bau», «Test» and «Nacharbeit» it stays greyed out with the way back as its reason (D-1611).
        if (in_array($order->step, ManufacturingService::DELETABLE, true)) {
            $actions[] = $this->deleteDialog($order, '');
        } elseif (! $order->isClosed()) {
            $actions[] = self::refused(__('Löschen', 'taxmod-manufacturing'), $this->deleteRefusal());
        }

        $sections = [];
        // His word 2026-11-15: taking parts out belongs to «Bereitstellung», not to «Angelegt» (without that stage in the model it stays at «Angelegt»).
        // Stefan 13.12. «Wenn ich was umändern müsste, … zum Schritt zurückführen»: in «Bau» no staging any more — changes go
        // back through «← In Bereitstellung» (D-1611); where the parts lie shows the fitting's column «Lagerort».
        $picking  = $order->step === 'order_staging' || ($order->step === 'order_planned' && ! $staging);
        $picks    = $picking ? (new StagingSection($this->service, self::NONCE, self::ACTION, $this->tab()))->render($order, $demand, $plain, $share, $held, $labels, $this->boxTakers($orders, $order), self::take()) : '';

        if ($picks !== '') {
            $sections[] = ['title' => __('Material bereitstellen', 'taxmod-manufacturing'), 'html' => $picks, 'open' => ! $started];
        }

        // His word 2026-11-15: at «Angelegt» only the build options are chosen; everything else happens from «Bereitstellung» on.
        [$options, $count] = $order->step === 'order_planned' ? $this->optionsForm($order, $labels, $demand, $plain) : ['', 0];

        // Stefan 20.11. 19:51, Prüftor: «Positionen (n)» as the section's title, one bar under it; no heading per plan.
        if ($order->step === 'order_planned') {
            // D-1551: the positions follow the plans chosen in the head, fetched anew on `taxmod:chosen`, saved by its 💾.
            $sections[] = ['title' => sprintf(__('Positionen (%d)', 'taxmod-manufacturing'), $count), 'html' => '<div id="taxmod-mf-positions-' . esc_attr((string) $order->id)
                . '" data-taxmod-follows="' . esc_attr(implode(' ', self::planNames(count($this->chosenPlans($order)) + 1))) . '" form="' . esc_attr(self::headFormId($order)) . '">' . $options . '</div>'];
        } elseif ($options !== '') {
            $sections[] = ['title' => sprintf(__('Positionen (%d)', 'taxmod-manufacturing'), $count), 'html' => $options];
        }

        $leftOut = $order->isClosed() || $order->step === 'order_planned' ? '' : $this->leftOut($order, $labels, $demand);

        if ($leftOut !== '') {
            $sections[] = ['title' => __('Nicht für den Aufbau ausgewählt', 'taxmod-manufacturing'), 'html' => $leftOut, 'open' => ! $started];
        }

        // D-1428: a kit is packed, not fitted; Stefan 08.12.: its completeness check is the test.
        if ($started && ! $order->kit) {
            $fitting = '';

            foreach ($order->assemblies as $assembly) {
                $fitting .= $this->assemblyForm($order, $assembly, $labels, $lists[$assembly->revision] ?? [], $demand[$assembly->id] ?? [], $where);
            }

            $sections[] = ['title' => __('Bestückung', 'taxmod-manufacturing'), 'html' => $fitting, 'open' => $order->step === 'order_building'];
        }

        // D-1419, D-1433: the boards with their statuses from the first completion on; a kit's too, for its labels.
        if (in_array($order->step, ['order_building', 'order_test', 'order_done', 'order_failed'], true) && $order->doneBoards() > 0) {
            $sections[] = ['title' => __('Positionen', 'taxmod-manufacturing'), 'html' => $this->testSection()->render($order, $labels, $lots, $counts), 'open' => $order->step !== 'order_building'];
        }

        // Stefan 20.11. 20:39 «oben wieder Fertigung, Aufträge und da kommt dann der Name hin»: D-1665/D-1675 the modeller's
        // record page — head «Auftrag – Name», «← Aufträge» first in the bar, then the step back, the actions and the step forward.
        $this->opened = [
            'kind'      => __('Auftrag', 'taxmod-manufacturing'),
            'name'      => $order->label,
            'back'      => $list,
            'backLabel' => __('Aufträge', 'taxmod-manufacturing'),
            'summary'   => '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
                . $this->hidden(['action' => self::ACTION, 'order' => (string) $order->id, 'tab' => $this->tab(), 'view' => 'detail']) . '</form>',
            // «Nacharbeit» lights when every open board waits for it; with boards still in test «In Test» does.
            'status'    => StatusBar::status($steps, $order->step === 'order_test' && $counts[Positions::TEST] === 0 && $counts[Positions::REWORK] > 0 ? 'order_rework' : $order->step),
            'bar'       => Bar::buttons([$back, $actions, $forward === '' ? '' : '<span class="taxmod-record-forward">' . $forward . '</span>']),
            'details'   => $this->headForm($order, $labels, $missing, $demand),
            'sections'  => $sections,
        ];

        return '';
    }

    /**
     * Every position of each board, ticked = built (his words 2026-11-15: «auswählen, welche wir aufbauen wollen», «den Sockel
     * weglassen»). What is not ticked is left out, as «nicht verwenden» at the fitting.
     *
     * @param array<int, string> $labels
     * @param array<int, list<array{position: int, thing: int, optional: bool, unused: bool}>> $demand
     */
    private function optionsForm(BuildOrder $order, array $labels, array $demand, array $plain = []): array
    {
        // Architecture 17.11.: one 💾 on every step — the ticks join the master data's form.
        $formId = self::headFormId($order);
        $boards = $this->boardNames(array_map(static fn (Assembly $a): int => $a->revision, $order->assemblies), $labels);
        $list   = '';
        $count  = 0;
        $named  = $this->service->revisionVariants();
        $names  = $this->service->variantNames(array_merge(...array_map(static fn (array $r): array => $r['variants'], array_values($named)) ?: [[]]));

        foreach ($order->assemblies as $assembly) {
            $all   = $demand[$assembly->id] ?? [];
            $own   = $named[$assembly->revision]['variants'] ?? [];

            // D-1598: a plan with variants builds one of them, chosen here (preset: its first); the others' positions are not listed.
            if ($own !== []) {
                $choices = [];

                foreach ($own as $variant) {
                    $choices[(string) $variant] = $names[$variant] ?? '#' . $variant;
                }

                $list .= '<tr><th scope="row" class="check-column"></th><td>' . esc_html__('Variante', 'taxmod-manufacturing') . ' '
                    . ListPage::field(InputKind::Choice, 'variant[' . $assembly->id . ']', (string) $assembly->variant, ['choices' => $choices, 'form' => $formId])
                    . '</td><td></td><td></td></tr>';
            }

            $rows  = array_filter($all, static fn (array $row): bool => $row['position'] > 0);
            $lines = array_column($plain[$assembly->revision] ?? [], null, 'id');
            // D-1178/D-1398, Stefan 20.11. 19:44 («80 Stück»): a piece cut from a strip says its poles and its designator, and
            // what is missing says «Pins» — the strip's own name alone read as whole strips.
            $miss  = static fn (array $row, int $piece): string => $row['missing'] <= 0.0 ? '' : ($piece > 0
                ? sprintf(__('fehlt %s Pins', 'taxmod-manufacturing'), ListPage::number($row['missing'], 2))
                : sprintf(__('fehlt %s', 'taxmod-manufacturing'), ListPage::number($row['missing'], 2)));
            $a     = (string) $assembly->id;

            // His word 2026-11-15 «die platine wird auch nicht aufgelistet»: the bare board heads the list; it is always built.
            if (isset($all[0]) && $all[0]['position'] === 0) {
                $list .= '<tr><th scope="row" class="check-column"><span class="dashicons dashicons-yes" role="img" aria-label="' . esc_attr__('wird immer gebaut', 'taxmod-manufacturing') . '"></span></th><td>' . esc_html(sprintf(__('Bauplan: %s', 'taxmod-manufacturing'), $boards[$assembly->revision] ?? '#' . $assembly->revision))
                    . '</td><td>' . esc_html($miss($all[0], 0)) . '</td><td></td></tr>';
                $count++;
            }

            foreach ($rows as $row) {
                $line  = $lines[$row['position']] ?? [];
                $piece = (int) ($line['piece'] ?? 0);
                $ref   = trim((string) ($line['ref'] ?? ''));
                $name  = ($labels[$row['thing']] ?? '#' . $row['thing'])
                    . (max($piece, (int) ($line['cut'] ?? 0)) > 0 ? ' · ' . sprintf(__('%d-polig', 'taxmod-manufacturing'), max($piece, (int) ($line['cut'] ?? 0))) : '')
                    . ($ref !== '' ? ' (' . $ref . ')' : '');
                $list .= '<tr><th scope="row" class="check-column">' . ListPage::field(InputKind::Tick, 'build[' . $a . '][]', (string) $row['position'], ['checked' => (string) (! $row['unused']) === '1', 'form' => $formId])
                    . '<input type="hidden" name="optional[' . esc_attr($a) . '][]" form="' . esc_attr($formId) . '" value="' . esc_attr((string) $row['position']) . '"></th>'
                    . '<td>' . esc_html($name) . '</td><td>' . esc_html($row['unused'] ? '' : $miss($row, $piece)) . '</td><td></td></tr>';
                $count++;
            }
        }

        // Architecture 16.11.: «Alle auswählen / abwählen» is the tick in the table head, not two buttons. One bar above the
        // table (D-1500), into which the list head puts grouping, filter and search.
        return [Bar::list(sprintf(_n('%d Position', '%d Positionen', $count, 'taxmod-manufacturing'), $count)) . Table::list([[__('Position', 'taxmod-manufacturing')], [__('Fehlt', 'taxmod-manufacturing')]], $list), $count];
    }

    /**
     * The positions left out at «Angelegt», each with «wieder hinzufügen» while nothing of its board is used yet.
     *
     * @param array<int, string> $labels
     * @param array<int, list<array{position: int, thing: int, unused: bool}>> $demand
     */
    private function leftOut(BuildOrder $order, array $labels, array $demand): string
    {
        $items = '';

        foreach ($order->assemblies as $assembly) {
            $used = array_filter(array_column($assembly->fitted, 'pieces')) !== [];

            foreach ($demand[$assembly->id] ?? [] as $row) {
                if (! $row['unused'] || $row['position'] <= 0) {
                    continue;
                }

                // Nacht-Review 12.12. (fertigung-a 11, D-1611): once the board is used the button stays, greyed out with its reason.
                $items .= '<li>' . esc_html($labels[$row['thing']] ?? '#' . $row['thing']) . ' ' . ($used
                    ? ListPage::iconButton('undo', __('wieder hinzufügen', 'taxmod-manufacturing'), disabled: $this->message(ManufacturingError::readdAfterUse($assembly->id)))
                    : ListPage::iconButton('undo', __('wieder hinzufügen', 'taxmod-manufacturing'), '', 'readd', $assembly->id . ':' . $row['position'], 'taxmod-mf-step-' . $order->id)) . '</li>';
            }
        }

        return $items === '' ? '' : '<ul>' . $items . '</ul>';
    }

    /**
     * D-1615, D-1611: the order's scraps in the head — date, part, pieces, reason, replacement — each with «Stornieren», and ticked
     * ones together. The ticks and buttons belong to a form of their own beside the head's (forms do not nest).
     *
     * @param list<array{deal: int, date: string, lines: array<int, float>, reason: string, cancelled: bool, replacements: list<array{deal: int, lines: array<int, float>, cancelled: bool}>}> $scraps
     * @return array{0: string, 1: string} the lines, and the form they send
     */
    private function scrapLines(BuildOrder $order, array $scraps): array
    {
        $form   = 'taxmod-mf-scrapcancel-' . $order->id;
        $things = $this->service->labelsOf(array_values(array_unique(array_merge([], ...array_map(static fn (array $b): array => array_keys($b['lines']), $scraps)))));
        // D-1693: the row's Storno asks the right to cancel, the ticks and «Ausgewählte stornieren» also the right to change many.
        $can    = $this->service->canCancelScrap() && current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL);
        $many   = \TaxmodManufacturing\WordPress\ManufacturingRights::mayCancelMany();
        $open   = 0;
        // Nacht-Review 12.12. (fertigung-b 14): each material opens its stock.
        $parts  = fn (array $lines): string => implode(', ', array_map(fn (int $thing, float $qty): string => $this->part($thing, $things, $order) . ' ' . esc_html(ListPage::number(abs($qty))), array_keys($lines), $lines));
        $items  = '';

        foreach ($scraps as $scrap) {
            $replaced = array_sum(array_map(static fn (array $r): float => $r['cancelled'] ? 0.0 : array_sum($r['lines']), $scrap['replacements']));
            $live     = $can && ! $scrap['cancelled'];
            $open    += $live ? 1 : 0;
            $items   .= '<li>'
                . ($live && $many ? ListPage::field(InputKind::Tick, 'scrap_deal[]', (string) $scrap['deal'], ['form' => $form, 'label' => __('Auswählen', 'taxmod-manufacturing')]) . ' ' : '')
                . '<strong>' . esc_html(ListPage::dateCell($scrap['date']) !== '' ? wp_strip_all_tags(ListPage::dateCell($scrap['date'])) : $scrap['date']) . ':</strong> '
                . $parts($scrap['lines']) . esc_html($scrap['reason'] === '' ? '' : ' · ' . $scrap['reason'])
                . ($replaced > 0.0 ? ' · ' . esc_html(sprintf(__('Ersatz %s umgebucht', 'taxmod-manufacturing'), ListPage::number($replaced))) : '')
                . ($scrap['cancelled'] ? ' <span class="taxmod-mf-status taxmod-mf-status-info">' . esc_html__('storniert', 'taxmod-manufacturing') . '</span>' : '')
                . ($live ? ' ' . ListPage::iconButton(ListPage::ICON_UNDO, __('Stornieren: Ausschuss zurück ins Gebinde, Ersatz zurück an seinen Platz', 'taxmod-manufacturing'), '', 'action', self::CANCEL_SCRAP, $form, '', add_query_arg('row', (string) $scrap['deal'], admin_url('admin-post.php')),
                    attributes: self::asks(__('Ausschuss stornieren? Der Ausschuss kommt zurück ins Gebinde, der Ersatz zurück an seinen Platz.', 'taxmod-manufacturing'))) : '')
                . '</li>';
        }

        $bulk = $open > 1 && $many ? '<p>' . ListPage::button(__('Ausgewählte stornieren', 'taxmod-manufacturing'), '', false, 'action', self::CANCEL_SCRAP, $form, ['title' => __('Die angehakten Ausschüsse samt Ersatz in einem Schritt stornieren.', 'taxmod-manufacturing')]) . '</p>' : '';

        return ['<ul class="taxmod-mf-booked">' . $items . '</ul>' . $bulk,
            $open === 0 ? '' : '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
                . $this->hidden(['order' => (string) $order->id, 'tab' => $this->tab()]) . '</form>'];
    }

    /**
     * D-1611, D-1701: the order's picks into the box in the head — date, parts — each with «Stornieren», and ticked ones together;
     * a form of its own beside the head's (forms do not nest), like the scraps'.
     *
     * @param list<array{deal: int, date: string, lines: array<int, float>, cancelled: bool}> $picks
     * @return array{0: string, 1: string} the lines, and the form they send
     */
    private function pickLines(BuildOrder $order, array $picks): array
    {
        $form   = 'taxmod-mf-pickcancel-' . $order->id;
        $things = $this->service->labelsOf(array_values(array_unique(array_merge([], ...array_map(static fn (array $b): array => array_keys($b['lines']), $picks)))));
        // D-1693: the row's Storno asks the right to cancel, the ticks and «Ausgewählte stornieren» also the right to change many.
        $can    = current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL);
        $many   = \TaxmodManufacturing\WordPress\ManufacturingRights::mayCancelMany();
        $open   = 0;
        // Nacht-Review 12.12. (fertigung-b 14): each material opens its stock.
        $parts  = fn (array $lines): string => implode(', ', array_map(fn (int $thing, float $qty): string => $this->part($thing, $things, $order) . ' ' . esc_html(ListPage::number(abs($qty))), array_keys($lines), $lines));
        $items  = '';

        foreach ($picks as $pick) {
            $live   = $can && ! $pick['cancelled'];
            $open  += $live ? 1 : 0;
            $items .= '<li>'
                . ($live && $many ? ListPage::field(InputKind::Tick, 'pick_deal[]', (string) $pick['deal'], ['form' => $form, 'label' => __('Auswählen', 'taxmod-manufacturing')]) . ' ' : '')
                . '<strong>' . esc_html(ListPage::dateCell($pick['date']) !== '' ? wp_strip_all_tags(ListPage::dateCell($pick['date'])) : $pick['date']) . ':</strong> '
                . $parts($pick['lines'])
                . ($pick['cancelled'] ? ' <span class="taxmod-mf-status taxmod-mf-status-info">' . esc_html__('storniert', 'taxmod-manufacturing') . '</span>' : '')
                . ($live ? ' ' . ListPage::iconButton(ListPage::ICON_UNDO, __('Stornieren: Teile zurück an ihren Platz', 'taxmod-manufacturing'), '', 'action', StagingSection::CANCEL_PICK, $form, '', add_query_arg('row', (string) $pick['deal'], admin_url('admin-post.php')),
                    attributes: self::asks(__('Umbuchung stornieren? Die Teile gehen zurück an ihren Platz.', 'taxmod-manufacturing'))) : '')
                . '</li>';
        }

        $bulk = $open > 1 && $many ? '<p>' . ListPage::button(__('Ausgewählte stornieren', 'taxmod-manufacturing'), '', false, 'action', StagingSection::CANCEL_PICK, $form, ['title' => __('Die angehakten Umbuchungen in einem Schritt stornieren.', 'taxmod-manufacturing')]) . '</p>' : '';

        return ['<ul class="taxmod-mf-booked">' . $items . '</ul>' . $bulk,
            $open === 0 ? '' : '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
                . $this->hidden(['order' => (string) $order->id, 'tab' => $this->tab()]) . '</form>'];
    }

    /**
     * E41: the materials the order's lists and reservations name beyond the parts lists (a stand-in assigned, mixed in, a fit
     * from the box) — their names, read once; the rows showed «#94033» for them.
     *
     * @param array<int, string>                         $labels the names known already
     * @param array<int, list<array<string, mixed>>>     $lists  revision → positions as the order takes them
     * @param array<int, mixed>                          $held   the order's reservation rows
     * @param list<int>                                  $inBox  the materials in the order's box
     * @return array<int, string>
     */
    private function namesBeyond(array $labels, array $lists, array $held, array $inBox = []): array
    {
        $things = array_map('intval', $inBox);

        foreach ($lists as $positions) {
            foreach ($positions as $position) {
                $things[] = (int) ($position['thing'] ?? 0);
                foreach (array_keys((array) ($position['mix'] ?? [])) as $mixed) {
                    $things[] = (int) $mixed;
                }
            }
        }

        foreach ($held as $row) {
            $things[] = is_array($row) ? (int) ($row['thing'] ?? 0) : 0;
        }

        $unknown = array_values(array_diff(array_unique(array_filter($things)), array_keys($labels)));

        return $unknown === [] ? [] : $this->service->labelsOf($unknown);
    }

    /**
     * D-1376: the order's fields through the form renderer. Count and the board's revision change while it is «Angelegt»
     * (one revision per order for now), the box while it is open; the rest is shown.
     *
     * @param array<int, string> $labels
     * @param array<int, list<array{boards: int, position: int, unused: bool}>> $demand assembly → rows, from Demand::of
     */
    private function headForm(BuildOrder $order, array $labels, int $missing, array $demand = []): string
    {
        $planned  = $order->step === 'order_planned';
        $id       = 'taxmod-mf-head-' . $order->id;
        $named    = $this->service->labelsOf(array_column($order->assemblies, 'revision'));
        $boards   = $this->service->boardsOfRevisions(array_column($order->assemblies, 'revision'));
        $boardOf  = $this->service->labelsOf(array_values($boards));
        $board    = static fn (int $rev): string => trim(($boardOf[$boards[$rev] ?? 0] ?? '') . ' · ' . ($named[$rev] ?? '#' . $rev), ' ·');
        $text     = static fn (string $value): string => '<strong>' . esc_html($value) . '</strong>';
        // Nacht-Review 12.12. (fertigung-a 20): a stored day as the site writes it, as the list does; «—» when none.
        $day      = static fn (?string $value): string => $value === null || $value === '' ? '—' : (ListPage::date($value) ?: $value);
        // His question 18.11. «warum kann ich Stück und Gebinde im Test noch ändern»: from «Test» on the boards are built.
        $locked   = $order->isClosed() || $order->step === 'order_test';
        // Stefan 30.11. 20:04 «Stück auch nicht eingebbar und Gebinde auch gesperrt … zurück in die Planung nehmen»: both are
        // set while planning only; afterwards the reservations rest on them.
        $fixed    = $locked || ! $planned;

        // Stefan 21.11. 10:34 «Baupläne hinzufügen, entfernen»: while planned each plan is a standard chooser (D-1488) of the
        // project's revisions, its ✕ drops it, the empty one below adds one; the 💾 of the head saves them (Prüftor 21.11.).
        if ($planned) {
            $tree         = $this->service->planTree($order->project);
            $chosen       = $this->chosenPlans($order);
            // Each chooser has a name of its own: under one shared `revisions[]` their radios were one group, so the empty chooser
            // below unchecked the plan above and the 💾 sent no plan at all (Stefan 01.12. «Kein Bauplan gewählt»).
            $names        = self::planNames(count($chosen) + 1);
            $boardControl = implode('', array_map(static fn (string $name, ?int $rev): string => '<div class="taxmod-mf-plan">' . RecordPick::field($name, $tree, $rev) . '</div>', $names, [...$chosen, null]));
        } else {
            // Nacht-Review 12.12. (fertigung-b 14): each plan opens its revision.
            $boardControl = '<strong>' . implode(', ', array_map(static fn (Assembly $a): string => self::linkTo(ProjectPages::revisionUrl($a->revision), $board($a->revision)), $order->assemblies)) . '</strong>';
        }

        $boxes = [0 => __('— kein Gebinde —', 'taxmod-manufacturing')];

        foreach ($this->service->boxesOf($order->project) as $box => $label) {
            $boxes[$box] = $label;
        }

        $statuses = $this->service->revisionStatuses(array_column($order->assemblies, 'revision'));
        $rows     = [
            // Stefan 06.12. «mir fehlt der Absprungpunkt zum Beitrag … und auch zu GitHub»: the project opens its page (same area,
            // same tab), its posts and links follow (another site or area: a new tab, D-1682).
            ['label' => __('Projekt', 'taxmod-manufacturing'), 'control' => '<strong>' . self::linkTo(ProjectPages::projectUrl($order->project), $labels[$order->project] ?? '#' . $order->project) . '</strong>'],
            ...self::jumpRows($this->service->projectLinks([$order->project])[$order->project] ?? []),
            ...($this->service->canKit() ? [['label' => __('Art', 'taxmod-manufacturing'), 'control' => $text($order->kit ? __('Kit', 'taxmod-manufacturing') : __('Bestücken', 'taxmod-manufacturing'))]] : []),
            ['label' => _n('Bauplan', 'Baupläne', count($order->assemblies), 'taxmod-manufacturing'), 'control' => $boardControl,
                // D-1463: the revision's status as its first order says it, read here, kept nowhere.
                'hint' => implode(' · ', array_map(static fn (int $rev, array $status): string => sprintf(__('Status der Revision %1$s: %2$s', 'taxmod-manufacturing'), $named[$rev] ?? '#' . $rev, $status['label']),
                    array_keys($statuses), $statuses))],
            ['label' => __('Stück', 'taxmod-manufacturing'), 'for' => $fixed ? '' : $id . '-count', 'control' => $fixed
                ? $text((string) $order->count)
                : ListPage::field(InputKind::Number, 'count', (string) $order->count, ['id' => $id . '-count', 'min' => max([1, ...array_map(static fn ($a): int => $a->done, $order->assemblies)]), 'step' => 1]),
                'hint' => $planned || $locked ? '' : __('Ändern nur in Planung: «← In Planung» hebt alle Reservierungen auf.', 'taxmod-manufacturing')],
            ['label' => __('Gebinde', 'taxmod-manufacturing'), 'for' => $fixed ? '' : $id . '-box', 'control' => $fixed
                ? ($order->box === null ? $text('—') : '<strong>' . $this->placeLink($order->box, $this->service->labelsOf([$order->box])[$order->box] ?? '#' . $order->box) . '</strong>')
                : SelectMarkup::of('box', $boxes, (string) (int) $order->box, false, '', ['id' => $id . '-box']),
                'hint' => $planned
                    ? __('Was im Gebinde und darunter liegt, zählt als vorhanden. Projekt-Gebinde legst du im Lager an.', 'taxmod-manufacturing')
                    : ($locked ? '' : __('Ändern nur in Planung: «← In Planung» hebt alle Reservierungen auf.', 'taxmod-manufacturing'))],
            // Stefan 21.11. 10:34: what is missing matters from «Bereitstellung» on, not while planning.
            ...($planned || $order->isClosed() ? [] : [['label' => __('Fehlende Pos.', 'taxmod-manufacturing'), 'control' => $text($order->box === null ? '—' : (string) $missing)]]),
        ];

        // Stefan 30.11. 20:31 «ich sehe nirgendwo, dass der Bestand Verbrauch gebucht wurde … es sollte hier ersichtlich sein»,
        // 20:35 «IDs … ein bisschen blöd»: what the stock booked for the order, by kind and day, per material what it moved.
        $bookings = in_array($order->step, ['order_building', 'order_test', 'order_done', 'order_failed', 'order_cancelled'], true) ? $this->service->bookingsOf($order->id) : [];
        $booked   = \TaxmodManufacturing\Core\Booked::summary($bookings);

        if ($booked !== []) {
            $things = $this->service->labelsOf(array_values(array_unique(array_merge([], ...array_map(static fn (array $b): array => array_keys($b['lines']), $booked)))));
            // Live-Check 72: per day netted (Core\Booked) — a consumption given back is «zurück ins Gebinde», not a second consumption.
            $words  = [
                \TaxmodManufacturing\Core\Booked::CONSUMED => __('Verbrauch', 'taxmod-manufacturing'),
                \TaxmodManufacturing\Core\Booked::RETURNED => __('Zurück ins Gebinde', 'taxmod-manufacturing'),
                \TaxmodManufacturing\Core\Booked::RECEIVED => __('Wareneingang', 'taxmod-manufacturing'),
                \TaxmodManufacturing\Core\Booked::REMOVED  => __('Stücke zurückgenommen', 'taxmod-manufacturing'),
                \TaxmodManufacturing\Core\Booked::CUT      => __('Abgelängt', 'taxmod-manufacturing'),
            ];
            // e2e 08.12. (D-1701): a Vorgang a Storno took back stays listed, struck through and named «storniert».
            $rows[] = ['label' => __('Gebucht', 'taxmod-manufacturing'), 'control' => '<ul class="taxmod-mf-booked">' . implode('', array_map(fn (array $b): string => '<li' . ($b['cancelled'] ? ' class="taxmod-mf-cancelled"' : '') . '>'
                . ($b['cancelled'] ? '<del>' : '') . '<strong>' . esc_html(sprintf(
                    /* translators: 1: what was booked («Verbrauch», «Wareneingang» …), 2: date */
                    __('%1$s vom %2$s', 'taxmod-manufacturing'),
                    $words[$b['kind']],
                    ListPage::dateCell($b['date']) !== '' ? wp_strip_all_tags(ListPage::dateCell($b['date'])) : $b['date']
                )) . ':</strong> '
                // Nacht-Review 12.12. (fertigung-b 14): each booked material opens its stock; E47: a cut shows what left (−) and came in (+).
                . implode(', ', array_map(fn (int $thing, float $qty): string => $this->part($thing, $things, $order) . ' ' . esc_html(($b['kind'] === \TaxmodManufacturing\Core\Booked::CUT ? ($qty < 0 ? '−' : '+') : '') . ListPage::number(abs($qty))), array_keys($b['lines']), $b['lines']))
                . ($b['cancelled'] ? '</del> <span class="taxmod-mf-status taxmod-mf-status-info">' . esc_html__('storniert', 'taxmod-manufacturing') . '</span>' : '')
                . '</li>', $booked)) . '</ul>'];
        }

        $scrapForm = '';
        $scraps    = array_values(array_filter($bookings, static fn (array $b): bool => $b['kind'] === 'scrap'));

        if ($scraps !== []) {
            [$control, $scrapForm] = $this->scrapLines($order, $scraps);
            $rows[] = ['label' => __('Ausschuss', 'taxmod-manufacturing'), 'control' => $control,
                'hint' => __('«Stornieren» bucht den Ausschuss zurück ins Gebinde und den Ersatz zurück an seinen Platz, in einem Schritt.', 'taxmod-manufacturing')];
        }

        // D-1611: what «Ins Gebinde umbuchen» brought into the box, each with its Storno.
        $pickForm = '';
        $picks    = in_array($order->step, ['order_staging', 'order_building', 'order_test', 'order_done', 'order_failed', 'order_cancelled'], true) && has_filter(ManufacturingService::CANCEL_TRANSFER_FILTER)
            ? $this->service->picksOf($order->id) : [];

        if ($picks !== []) {
            [$control, $pickForm] = $this->pickLines($order, $picks);
            $rows[] = ['label' => __('Umgebucht', 'taxmod-manufacturing'), 'control' => $control,
                'hint' => __('«Stornieren» bucht die Teile zurück an ihren Platz. Schon verbaute Teile lehnt das Lager ab.', 'taxmod-manufacturing')];
        }

        // D-1652, D-1653: the positions fitted later or delivered without, with «Nachbestücken» and its Storno.
        [$laterRow, $laterForm] = (new LaterSection($this->service, self::NONCE, $this->tab()))->headRow($order, $this->service->partsLists(array_column($order->assemblies, 'revision')), $labels);

        if ($laterRow !== null) {
            $rows[] = $laterRow;
        }

        if ($this->service->structure()->hasField('order_due')) {
            $rows[] = ['label' => __('Wunschtermin', 'taxmod-manufacturing'), 'for' => $locked ? '' : $id . '-due', 'control' => $locked
                ? $text($day($order->due))
                : ListPage::field(InputKind::Moment, 'due', (string) $order->due, ['id' => $id . '-due', 'note' => 'date']),
                'hint' => __('Optional. Plant nichts, steht nur am Auftrag.', 'taxmod-manufacturing')];
        }

        $rows = [...$rows,
            ['label' => __('Begonnen', 'taxmod-manufacturing'), 'control' => $text($day($order->started))],
            ['label' => __('Fertig am', 'taxmod-manufacturing'), 'control' => $text($day($order->finished))],
        ];

        // D-1629 (Stefan 01.12. 14:57 «Bauzeit, Testzeit … Gesamtzeit»): the block «Zeiten» of the modeller, one row per kind.
        $entries = $this->service->timeEntries() !== null && ManufacturingService::timeKindOf($order->step) !== '';

        if ($entries) {
            $rows[] = ['label' => __('Zeiten', 'taxmod-manufacturing'), 'control' => \Taxmod\WordPress\TimeLogRest::block($order->id),
                'hint' => __('▶ startet und ⏸ hält die Zeit des aktuellen Schritts an; eine Zeit lässt sich auch von Hand hinzufügen (1:30:00, 90 min). Abschließen bzw. «Bestanden» übernimmt sie auf die Stücke.', 'taxmod-manufacturing')];
        }

        // D-1612 (Stefan 01.12. «als Feld des Kopfes»): the recorded time, typed or counted by its stopwatch, while it may run.
        $watch = ! $entries && in_array($order->step, Stopwatch::STEPS, true) ? $this->service->headStopwatch() : null;

        if ($watch !== null) {
            $state  = $this->service->stopwatchOf($order->id);
            $rows[] = ['label' => __('Erfasste Zeit', 'taxmod-manufacturing'), 'for' => $id . '-worked', 'control' => ListPage::duration('worked', $state['seconds'], $watch['units'], [
                'since' => $state['since'], 'name' => OrderActions::STOPWATCH, 'start' => 'start', 'stop' => 'stop', 'now' => ManufacturingService::now(), 'record' => $order->id, 'field' => $watch['field'],
            ], ['id' => $id . '-worked']),
                'hint' => __('Von Hand eintragen (1:30:00, 90 min, 1,5 h) oder mit ▶ starten und ⏸ anhalten; ▶ und ⏸ speichern den Kopf mit. Wird beim Abschließen auf die Stücke verteilt.', 'taxmod-manufacturing')];
        }

        // D-1625, Stefan 01.12. 12:47 «ein weiteres Feld und das ist dann offen bei Test»: the test time with its stopwatch.
        $testWatch = ! $entries && $order->step === 'order_test' ? $this->service->testStopwatch() : null;

        if ($testWatch !== null) {
            $state  = $this->service->testStopwatchOf($order->id);
            $rows[] = ['label' => __('Testzeit', 'taxmod-manufacturing'), 'for' => $id . '-test-worked', 'control' => ListPage::duration('test_worked', $state['seconds'], $testWatch['units'], [
                'since' => $state['since'], 'name' => OrderActions::STOPWATCH, 'start' => 'test_start', 'stop' => 'test_stop', 'now' => ManufacturingService::now(), 'record' => $order->id, 'field' => $testWatch['field'],
            ], ['id' => $id . '-test-worked']),
                'hint' => __('Zeit für Test und Nacharbeit: von Hand eintragen (1:30:00) oder mit ▶ starten und ⏸ anhalten; ▶ und ⏸ speichern den Kopf mit. «Bestanden» übernimmt sie; nach dem letzten offenen Stück wird sie auf 0 gesetzt.', 'taxmod-manufacturing')];
        }

        if ($order->shortageReason !== '') {
            $rows[] = ['label' => __('Grund Fehlteile', 'taxmod-manufacturing'), 'control' => $text($order->shortageReason)];
        }

        // D-1419 and his report 17.11. «button chaos»: the fitting is saved with the master data, by this one 💾; per board its
        // count «Fertig» (shown, not entered), its note and the reason for scrap stand here.
        foreach (in_array($order->step, ['order_building', 'order_test', 'order_done'], true) ? $order->assemblies : [] as $assembly) {
            $a     = (string) $assembly->id;
            $name  = count($order->assemblies) > 1 ? ' · ' . ($named[$assembly->revision] ?? '#' . $assembly->revision) : '';
            $rows[] = $order->kit
                ? ['label' => __('Fertig', 'taxmod-manufacturing') . $name, 'control' => $text(sprintf(__('%1$d von %2$d Kits abgeschlossen', 'taxmod-manufacturing'), $assembly->done, $order->count)),
                    'hint' => __('Gepackte Kits schließt oben «Kits abschließen» ab: Verbrauch von Platine und Teilen buchen, Kits ins Lager.', 'taxmod-manufacturing')]
                : ['label' => __('Fertig', 'taxmod-manufacturing') . $name, 'control' => $text(sprintf(__('%1$d voll bestückt · %2$d von %3$d abgeschlossen', 'taxmod-manufacturing'), Demand::boardsFitted($demand[$assembly->id] ?? []), $assembly->done, $order->count)),
                    'hint' => __('Voll bestückte Stücke schließt oben «Fertigung abschließen» ab: Verbrauch buchen, Stücke ungeprüft auf «Test».', 'taxmod-manufacturing')];

            // His question 18.11. «was ist Hinweis, Grund Ausschuss»: the note belongs to the fitting, so only to «In Fertigung»;
            // scrap is a function of each position since D-1615.
            if ($order->step !== 'order_building') {
                continue;
            }

            $category = $order->step === 'order_building' ? $this->categoryChooser($order, $assembly) : '';

            if ($category !== '') {
                $rows[] = ['label' => __('Material-Kategorie', 'taxmod-manufacturing') . $name, 'control' => $category,
                    'hint' => __('Wo das fertige Stück im Katalog angelegt wird. 💾 legt das Material dort an, ohne Bestand.', 'taxmod-manufacturing')];
            } elseif (($made = $this->madeIn($order, $assembly)) !== '') {
                $rows[] = ['label' => __('Material-Kategorie', 'taxmod-manufacturing') . $name, 'control' => $made];
            }

            if ($this->service->structure()->hasField('assembly_note')) {
                $rows[] = ['label' => __('Hinweis', 'taxmod-manufacturing') . $name, 'for' => $id . '-note-' . $a, 'control' => ListPage::field(InputKind::Line, 'note[' . $a . ']', $assembly->note, ['id' => $id . '-note-' . $a, 'size' => 40])];
            }

        }

        return '<form method="post" id="' . esc_attr(self::headFormId($order)) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . $this->hidden(['action' => self::ACTION, 'do' => 'head', 'order' => (string) $order->id, 'tab' => $this->tab()])
            . ListPage::form($rows)
            . '</form>' . $scrapForm . $pickForm . $laterForm;
    }

    /**
     * The plans shown while planned: what the chooser sent with `taxmod_chosen` (D-1551, a preview before the 💾), else the
     * order's own.
     *
     * @return list<int>
     */
    private function chosenPlans(BuildOrder $order): array
    {
        $sent = json_decode(wp_unslash((string) ($_GET['taxmod_chosen'] ?? '')), true);

        $sent = is_array($sent) ? array_filter($sent, static fn (int|string $key): bool => preg_match('/^revisions\[\d+\]$/', (string) $key) === 1, ARRAY_FILTER_USE_KEY) : [];

        if ($order->step !== 'order_planned' || $sent === []) {
            return array_map(static fn (Assembly $a): int => $a->revision, $order->assemblies);
        }

        $allowed = array_merge([], ...array_map(static fn (array $row): array => array_keys($row['records']), $this->service->planTree($order->project)));

        return array_values(array_unique(array_intersect(array_map('absint', array_merge([], ...array_map(static fn (string|array $value): array => (array) $value, array_values($sent)))), $allowed)));
    }

    /**
     * The field names of the plan choosers in the head: one per chooser, so each keeps its own choice.
     *
     * @return list<string>
     */
    private static function planNames(int $count): array
    {
        return array_map(static fn (int $i): string => 'revisions[' . $i . ']', range(0, $count - 1));
    }

    /**
     * Stefan 06.12.: the rows «Beitrag» and «Links» of an order's head — each post with its editor beside it, each link (GitHub …)
     * by its caption. Empty when the project names none.
     *
     * @param list<array{kind: string, label: string, url: string, post: int}> $links
     * @return list<array{label: string, control: string}>
     */
    public static function jumpRows(array $links): array
    {
        $posts = array_values(array_filter($links, static fn (array $l): bool => $l['kind'] === ProjectLinks::POST));
        $other = array_values(array_filter($links, static fn (array $l): bool => $l['kind'] !== ProjectLinks::POST));
        $rows  = [];

        if ($posts !== []) {
            $rows[] = ['label' => _n('Beitrag', 'Beiträge', count($posts), 'taxmod-manufacturing'), 'control' => implode('<br>', array_map(static fn (array $l): string => self::linkTo($l['url'], $l['label'])
                . ($l['post'] > 0 && current_user_can('edit_post', $l['post'])
                    ? ' ' . self::iconTo(admin_url('post.php?post=' . $l['post'] . '&action=edit'), 'edit', sprintf(__('Beitrag bearbeiten: %s', 'taxmod-manufacturing'), $l['label']))
                    : ''), $posts))];
        }

        if ($other !== []) {
            $rows[] = ['label' => __('Links', 'taxmod-manufacturing'), 'control' => implode('<br>', array_map(static fn (array $l): string => self::linkTo($l['url'], $l['label']), $other))];
        }

        return $rows;
    }

    /** D-1680/D-1682: one link of the renderer, which decides its tab (a foreign site or another area: a new tab). */
    public static function linkTo(string $url, string $label): string
    {
        return class_exists(\Taxmod\WordPress\Admin\Link::class)
            ? \Taxmod\WordPress\Admin\Link::to($url, $label)
            : '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
    }

    /** {@see self::linkTo()} as an icon square; the word is its tooltip. */
    private static function iconTo(string $url, string $icon, string $label): string
    {
        return class_exists(\Taxmod\WordPress\Admin\Link::class)
            ? \Taxmod\WordPress\Admin\Link::icon($url, $icon, $label)
            : ListPage::iconLink($icon, $label, $url);
    }

    private static function headFormId(BuildOrder $order): string
    {
        return 'taxmod-mf-head-form-' . $order->id;
    }

    /**
     * A part's name, linked to its stock in the stock module (his word 2026-11-05: «zum Bestand springen»). The link names
     * this order as its origin, so the stock page leads back here (D-1179: arguments `taxmod_from`, `taxmod_from_label`).
     *
     * @param array<int, string> $labels
     */
    private function part(int $thing, array $labels, BuildOrder $order): string
    {
        // Review 10.12.: a material without a name still shows a link with text (live: 58979).
        $name = trim((string) ($labels[$thing] ?? '')) ?: '#' . $thing;
        $url  = $this->service->stockUrl($thing);

        if ($url === null) {
            return esc_html($name);
        }

        $here = remove_query_arg(['taxmod_from', 'taxmod_from_label', 'taxmod_nav'], wp_unslash((string) ($_SERVER['REQUEST_URI'] ?? '')));

        // Nacht-Review 12.12. (fertigung-b 16): the renderer decides the tab — the stock is another area (D-1680).
        return self::linkTo(add_query_arg(['taxmod_from' => rawurlencode($here), 'taxmod_from_label' => rawurlencode($order->label)], $url), $name);
    }

    /** A storage place by its name, linked to its stock where the stock module is there (Nacht-Review 12.12., fertigung-b 13). */
    /**
     * Stefan 13.12.: per material the places its parts for this order lie at — the order's box where it holds them, then each
     * place a reservation names (D-1302: a part reserved at a place is used there). From data read once already (CD-7).
     *
     * @param array<int, float> $share thing → pieces of the box for this order
     * @param list<array{thing: int, places: array<int, float>}> $held the order's reservation rows
     * @return array<int, list<int>> thing → places
     */
    private static function placesOfParts(?int $box, array $share, array $held): array
    {
        $where = [];

        foreach ($share as $thing => $pieces) {
            if ($box !== null && (float) $pieces > 0.0) {
                $where[(int) $thing][] = $box;
            }
        }

        foreach ($held as $row) {
            foreach ($row['places'] as $place => $pieces) {
                if ($pieces > 0.0 && ! in_array((int) $place, $where[$row['thing']] ?? [], true)) {
                    $where[$row['thing']][] = (int) $place;
                }
            }
        }

        return $where;
    }

    private function placeLink(int $place, string $label): string
    {
        $url = $this->service->placeUrl($place);

        return $url === null ? esc_html($label) : self::linkTo($url, $label);
    }

    /** The order's page under the menu point of its step (Nacht-Review 12.12., fertigung-a 6). */
    private function orderUrl(BuildOrder $order): string
    {
        return $this->url(['auftrag' => $order->id, 'tab' => self::stepTab($order->step)]);
    }

    /** The list an order of this step stands in. */
    private static function stepTab(string $step): string
    {
        return $step === 'order_cancelled' ? 'cancelled' : $step;
    }

    /**
     * What of its box is left for this order once the older open orders sharing the box took theirs (his word 16.11., Atari).
     *
     * @param list<BuildOrder> $orders
     * @return array<int, float>|null thing → pieces; null when no other open order shares the box
     */
    public function boxShare(array $orders, BuildOrder $order): ?array
    {
        return $this->boxSplit($orders, $order, false);
    }

    /**
     * Stefan 22.11.: which other open orders of the same box were given (D-1582) what of it — the reason shown at a line that lacks it.
     *
     * @param list<BuildOrder> $orders
     * @return array<int, array<int, float>> thing → other order → pieces
     */
    public function boxTakers(array $orders, BuildOrder $order): array
    {
        return $this->boxSplit($orders, $order, true) ?? [];
    }

    /** @param list<BuildOrder> $orders */
    private function boxSplit(array $orders, BuildOrder $order, bool $takers): ?array
    {
        // D-1582: every open order of the box counts — a newer one may have been given parts in it.
        $sharing = array_values(array_filter($orders, static fn (BuildOrder $o): bool => $order->box !== null && $o->box === $order->box && ! $o->isClosed() && $o->id !== $order->id));

        if ($sharing === []) {
            return null;
        }

        $sharing[] = $order;
        $ids       = array_map(static fn (BuildOrder $o): int => $o->id, $sharing);
        $present   = $takers ? [] : [(int) $order->box => $this->service->presentIn($order->box)];
        $given     = $this->service->givenInBox($ids, array_combine($ids, array_map(static fn (BuildOrder $o): ?int => $o->box, $sharing)));

        return $takers
            ? Demand::boxTakers($sharing, $given)[$order->id] ?? []
            : Demand::boxShares($sharing, $present, $given)[$order->id] ?? [];
    }

    /**
     * Parts lists and labels for the given orders, read once (CD-7).
     *
     * @param list<BuildOrder> $orders
     * @return array{0: array<int, list<array{id: int, thing: int, count: float, fitting: string, ref: string}>>, 1: array<int, string>}
     */
    public function context(array $orders): array
    {
        $revisions = [];

        foreach ($orders as $order) {
            foreach ($order->assemblies as $assembly) {
                $revisions[$assembly->revision] = true;
            }
        }

        $lists   = $this->service->partsLists(array_keys($revisions));
        $things  = [];

        foreach ($lists as $positions) {
            foreach ($positions as $position) {
                $things[] = $position['thing'];
            }
        }

        $labels = $this->service->labelsOf(array_values(array_filter(array_unique([...array_keys($revisions), ...$things, ...array_map(static fn (BuildOrder $o): int => $o->project, $orders), ...array_filter(array_map(static fn (BuildOrder $o): ?int => $o->box, $orders))]))));

        return [$lists, $labels];
    }

    /**
     * The missing positions of these orders, as the list counts them: the orders sharing a box take their shares in turn —
     * one read of the lists, the reservations and the boxes for all (CD-7).
     *
     * @param list<BuildOrder> $orders the orders asked about
     * @param list<BuildOrder> $all    every order, for the box shares
     * @return array<int, int> order → missing positions; 0 for an order without a box
     */
    public function missingOf(array $orders, array $all): array
    {
        $boxes            = array_flip(array_filter(array_map(static fn (BuildOrder $o): int => (int) $o->box, $orders)));
        $related          = array_values(array_filter($all, static fn (BuildOrder $o): bool => in_array($o, $orders, true) || (! $o->isClosed() && isset($boxes[(int) $o->box]))));
        [$lists]          = $this->context($related);
        $ids              = array_map(static fn (BuildOrder $o): int => $o->id, $related);
        $reserved         = $this->service->reservedFor($ids, array_combine($ids, array_map(static fn (BuildOrder $o): ?int => $o->box, $related)));
        $present          = $this->service->presentInEach(array_values(array_keys($boxes)));
        $assigned         = $this->service->assignments($ids);
        $own              = [];

        foreach ($related as $order) {
            $own[$order->id] = $this->service->assignedLists($order, $lists, $assigned[$order->id] ?? [], false);
        }

        // D-1642: what fits the positions' demands, from each box — one comparison for all orders (CD-7).
        $own = $this->service->fittingLists($own, array_map(static fn (BuildOrder $o): array => $present[(int) $o->box] ?? [], array_column(array_map(static fn (BuildOrder $o): array => [$o->id, $o], $related), 1, 0)));

        $given  = $this->service->givenInBox($ids, array_combine($ids, array_map(static fn (BuildOrder $o): ?int => $o->box, $related)));
        $shares = Demand::boxShares($related, $present, $given);
        $out    = [];

        foreach ($orders as $order) {
            $out[$order->id] = $order->box === null ? 0 : Demand::missingRows(Demand::of($order->assemblies, $own[$order->id], $order->count, $this->service->available($order, $reserved[$order->id] ?? [], $shares[$order->id] ?? [])));
        }

        return $out;
    }

    /** admin-post: the page's acts live in {@see OrderActions} (architecture 16.11.: the page draws, the handler acts). */
    public function handle(string $action): void
    {
        (new OrderActions($this, $this->service))->handle($action);
    }

    /** Stefan 30.11. 20:31 «die Spalte fehlende Position, die ja eigentlich keine Bedeutung bei fertig hat»: not in the ended tabs. */
    private function endTab(): bool
    {
        return in_array($this->tab(), ['done', 'order_done', 'order_failed', 'cancelled'], true);
    }

    /**
     * @param array<int, string> $labels
     * @param array<int, string> $made revision → «board · revision»
     * @param array<int, list<array{id: int, thing: int, count: float, fitting: string, ref: string}>> $lists
     * @param array<int, list<array{position: int, thing: int, needed: float, present: float, missing: float, optional: bool, unused: bool}>> $demand
     */
    private function row(BuildOrder $order, array $labels, array $made, array $lists, array $demand): string
    {
        $cells = [
            // Stefan 30.11. «der Name für den Bauplan … mach den doch einfach unter Fertigungsauftrag»: one cell, the column's room to the name.
            self::named('<strong>' . self::linkTo($this->url(['auftrag' => $order->id, 'tab' => $this->tab()]), $order->label) . '</strong>',
                // D-1652: «Nachbestückung offen: JP1» under the plans, so the list shows it without opening the order.
                trim(implode(', ', array_map(static fn (Assembly $a): string => $made[$a->revision] ?? '#' . $a->revision, $order->assemblies)) . ' · ' . LaterSection::note($order, $lists), ' ·')),
            // Nacht-Review 12.12. (fertigung-b 13): project and box are references, so they are links (D-1680).
            self::linkTo($this->url(['tab' => 'boxes', 'projekt' => $order->project]), $labels[$order->project] ?? '#' . $order->project),
            esc_html((string) $order->count),
            $this->stepCell($order, $order->box === null ? 0 : Demand::missingRows($demand)),
            esc_html(implode(' · ', array_map(static fn (Assembly $a): string => Demand::boardsFitted($demand[$a->id] ?? []) . '/' . $a->done, $order->assemblies))),
            $order->box === null ? '—' : $this->placeLink($order->box, $labels[$order->box] ?? '#' . $order->box),
            ...($this->endTab() ? [] : [esc_html($order->box === null || $order->isClosed() ? '—' : (string) Demand::missingRows($demand))]),
            // Live-Check 30.11.: «2026-11-16 00:00:00» took 140 px; the day as the site writes it, sortable (ListPage::dateCell).
            $order->started === null ? '—' : (ListPage::dateCell($order->started) ?: esc_html($order->started)),
        ];

        // Stefan 21.11. 10:32 «aufklappen weg»: the missing positions stand in their column, the name opens the order.
        return ListPage::row(self::FORM, (string) $order->id, $cells, $this->rowButtons($order, $order->box === null ? 0 : Demand::missingRows($demand)), '');
    }

    /** The order's name with its build plans beneath (ListPage::named where the modeller has it). */
    private static function named(string $name, string $under): string
    {
        return method_exists(ListPage::class, 'named') ? ListPage::named($name, $under) : $name . ($under === '' ? '' : '<br>' . esc_html($under));
    }

    /**
     * «Board · revision» for each revision, as the order's page names it.
     *
     * @param list<int> $revisions
     * @param array<int, string> $labels
     * @return array<int, string>
     */
    private function boardNames(array $revisions, array $labels): array
    {
        $boards  = $this->service->boardsOfRevisions($revisions);
        $boardOf = $this->service->labelsOf(array_values(array_unique($boards)));
        $names   = [];

        foreach ($revisions as $rev) {
            // Stefan 20.11. 19:51: a bare «#33074» says nothing — the board's name alone when the revision has none.
            $names[$rev] = trim(($boardOf[$boards[$rev] ?? 0] ?? '') . ' · ' . ($labels[$rev] ?? ''), ' ·') ?: '#' . $rev;
        }

        return $names;
    }

    /**
     * The bulk choices of a tab: the steps that tab's orders can take (Stefan 21.11. 10:30), «Wieder aufnehmen» only where the
     * orders have ended.
     *
     * @return array<string, string|array{0: string, 1: string, 2: string}> action → label, or label, right and what happens
     */
    private function bulkChoices(string $tab): array
    {
        $name   = self::viewLabels();
        $right  = \TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE;
        // Nacht-Review 12.12. (fertigung-b 10, D-1693 (3)): each action with consequences says in the preview what goes with it,
        // as the row's dialog does.
        $cancel = [self::BULK_DELETE => [__('Löschen', 'taxmod-manufacturing'), \TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL,
            // Stefan 05.12.2026: «Löschen» instead of «Abbrechen», where the orders may be deleted.
            __('Die Aufträge werden gelöscht, ihre Reservierungen storniert. Was schon im Gebinde liegt, bleibt dort. Aufträge ab «In Bau» bleiben stehen und werden genannt.', 'taxmod-manufacturing')]];
        $reopen = [self::BULK_REOPEN => [__('Wieder aufnehmen', 'taxmod-manufacturing'), $right,
            __('Abgebrochene und fehlgeschlagene Aufträge kommen zurück, mit dem Stand ihrer Stücke. Andere bleiben stehen und werden genannt.', 'taxmod-manufacturing')]];
        $toPlan = [self::BULK_BACK => ['← ' . $name['order_planned'], $right, self::backNote(null, null)]];
        // Nacht-Review 12.12. (fertigung-b 24): one word for the way back at the row, the bar and the page.
        $toBuild = [self::BULK_BACK_BUILD => ['← ' . __('Zurück in Bau', 'taxmod-manufacturing'), $right,
            __('Die Fertigmeldung wird zurückgenommen: die Stücke gehen aus dem Bestand, die verbrauchten Teile kommen zurück ins Gebinde. Nur solange kein Stück getestet ist; die anderen Aufträge bleiben stehen und werden genannt.', 'taxmod-manufacturing')]];

        return match ($tab) {
            'order_planned' => [...($this->service->structure()->hasValue('order_staging') ? [self::BULK_STAGING => $name['order_staging'] . ' →'] : []), self::BULK_BUILDING => $name['order_building'] . ' →', ...$cancel],
            'order_staging' => [...$toPlan, self::BULK_BUILDING => $name['order_building'] . ' →', ...$cancel],
            'order_building' => [self::BULK_BACK => ['← ' . $name[$this->service->structure()->hasValue('order_staging') ? 'order_staging' : 'order_planned'], $right,
                __('Die Aufträge gehen einen Schritt zurück; Reservierungen und Gebinde bleiben. Schon bestückte Aufträge bleiben stehen und werden genannt.', 'taxmod-manufacturing')]],
            'order_test' => $toBuild,
            // Nacht-Review 12.12. (fertigung-b 3): «Nacharbeit» shows orders in «Test» — «Fertigstellen →» comes as the bar's
            // dialog; «Wieder aufnehmen» and «Löschen» never apply there, and «← Zurück in Bau» never goes with a piece in rework.
            'order_rework' => [],
            'done', 'order_done' => $this->service->structure()->hasValue('order_test') ? [self::BULK_BACK_TEST => ['← ' . __('Zurück in Test', 'taxmod-manufacturing'), $right,
                __('Die fertigen Stücke der Aufträge gehen zurück auf «Test», ungetestet.', 'taxmod-manufacturing')]] : [],
            'cancelled' => [...$cancel, ...$reopen],
            'order_failed' => $reopen,
            default => [...$cancel, ...$reopen],
        };
    }

    /**
     * The note of «← In Planung» (Stefan 30.11. 20:04): every reservation goes and is set anew later; what was booked into the
     * box stays there and counts again at the next staging (D-1384). Null where the list does not know the counts.
     */
    private static function backNote(?int $reservations, ?int $inBox): string
    {
        $note = __('Alle Reservierungen werden gelöscht und müssen später neu zugeordnet werden.', 'taxmod-manufacturing');

        if ($reservations !== null) {
            $note .= ' ' . sprintf(_n('Betrifft %d Reservierung.', 'Betrifft %d Reservierungen.', $reservations, 'taxmod-manufacturing'), $reservations);
        }

        $note .= ' ' . ($inBox === null
            ? __('Was schon ins Gebinde umgebucht ist, bleibt dort und zählt bei der nächsten Bereitstellung wieder.', 'taxmod-manufacturing')
            : ($inBox > 0
                ? sprintf(_n('Im Gebinde liegt schon %d Material für diesen Auftrag; es bleibt dort und zählt bei der nächsten Bereitstellung wieder.', 'Im Gebinde liegen schon %d Materialien für diesen Auftrag; sie bleiben dort und zählen bei der nächsten Bereitstellung wieder.', $inBox, 'taxmod-manufacturing'), $inBox)
                : __('Im Gebinde liegt noch nichts für diesen Auftrag.', 'taxmod-manufacturing')));

        return $note . ' ' . __('Stück und Gebinde sind danach in Planung änderbar.', 'taxmod-manufacturing');
    }

    /**
     * The row's steps. Nacht-Review 12.12. (fertigung-a 9, fertigung-b 8/9): every step is an icon square with its word as
     * tooltip (Stefan 01.12. 06:59), in every list alike; the step forward is the row's one main function (D-1683), greyed out
     * with its reason where it cannot go.
     */
    private function rowButtons(BuildOrder $order, int $missing = 0): string
    {
        $buttons = '';

        $name    = self::viewLabels();
        $staging = $this->service->structure()->hasValue('order_staging');
        $test    = $this->service->structure()->hasValue('order_test');

        // Stefan 21.11. 10:28: the step back first, «In Bau geben» before «Abbrechen», as arrows; from «Planung» there is no
        // way back (10:31: «man kann nicht zurück ins Projektgebinde»).
        if ($order->step === 'order_staging') {
            $buttons .= $this->dialogForm('back', $order, '← ' . $name['order_planned'], sprintf(__('Zurück nach «%s»', 'taxmod-manufacturing'), $name['order_planned']),
                esc_html(self::backNote(null, null)), self::ICON_BACK, tooltip: sprintf(__('Zurück nach «%s»; die Reservierungen werden freigegeben.', 'taxmod-manufacturing'), $name['order_planned']));
        }

        // D-1611: back out of «Bau» while nothing is fitted; once fitted, refused with its reason.
        if ($order->step === 'order_building') {
            $to       = $name[$staging ? 'order_staging' : 'order_planned'];
            // Stefan 01.12. 06:59 «Buttons verwenden, Pfeil nach links, Pfeil nach rechts … Kreuz für Abbrechen»: icons, each with its tooltip.
            $buttons .= self::isFitted($order)
                ? ListPage::iconButton(self::ICON_BACK, '← ' . $to, disabled: __('Zurück geht nur, solange nichts bestückt ist: zuerst die Bestückung je Position zurücknehmen (Positionen markieren → «Bestückt auf 0»).', 'taxmod-manufacturing'))
                : $this->dialogForm('back', $order, '← ' . $to, sprintf(__('Zurück nach «%s»', 'taxmod-manufacturing'), $to),
                    esc_html__('Der Auftrag geht einen Schritt zurück; Reservierungen und Gebinde bleiben.', 'taxmod-manufacturing'), self::ICON_BACK, tooltip: sprintf(__('Zurück nach «%s».', 'taxmod-manufacturing'), $to));
            // Nacht-Review 12.12. (fertigung-a 11, fertigung-b 26): a kit is finished on its page — the step stays visible, greyed out with the way.
            $buttons .= $order->kit
                ? ListPage::iconButton(self::ICON_FORWARD, __('In Test', 'taxmod-manufacturing') . ' →', disabled: __('In Test geht ein Kit auf der Auftragsseite: dort «Kits abschließen →».', 'taxmod-manufacturing'), primary: true)
                : $this->fitFinishDialog($order);
        }

        // D-1608, D-1611: «Test» → «Bau» from the list too; the action itself refuses once a board is tested (CD-7: the list reads no boards).
        if ($order->step === 'order_test') {
            $buttons .= $this->dialogForm('back_build', $order, '← ' . __('Zurück in Bau', 'taxmod-manufacturing'), __('Zurück in Bau', 'taxmod-manufacturing'),
                // Nacht-Review 12.12., A7 (D-1701): no «zurücknehmen über die Änderungsnummer» — a booking goes back by its own step.
                esc_html__('Die Fertigmeldung wird zurückgenommen: die Stücke gehen aus dem Bestand, die verbrauchten Teile kommen zurück ins Gebinde. Nur solange kein Stück getestet ist. Danach neu abschließen, mit Zeit und Preis.', 'taxmod-manufacturing'),
                self::ICON_BACK, tooltip: __('Zurück in Bau: Fertigmeldung zurücknehmen, Stücke aus dem Bestand, Teile zurück ins Gebinde.', 'taxmod-manufacturing'));
        }

        if ($order->step === 'order_planned' && $staging) {
            $buttons .= $this->dialogForm('staging', $order, $name['order_staging'] . ' →', __('In Bereitstellung geben', 'taxmod-manufacturing'),
                // Nacht-Review 12.12. (fertigung-a 16): the step itself books nothing; the parts are moved or reserved there.
                esc_html__('Der Auftrag geht in die Bereitstellung. Dort werden die Teile ins Gebinde umgebucht oder reserviert.', 'taxmod-manufacturing'),
                self::ICON_FORWARD, tooltip: sprintf(__('Weiter nach «%s»: dort Teile ins Gebinde umbuchen oder reservieren.', 'taxmod-manufacturing'), $name['order_staging']), primary: true);
        }

        // Stefan 21.11. 10:28: one «In Bau geben»; when something is missing it warns, and the user decides (D-1301: with a reason).
        // D-1300: only out of «Bereitstellung», out of «Planung» only where the model has no «Bereitstellung» (Stefan 02.12.).
        if ($order->step === ($staging ? 'order_staging' : 'order_planned')) {
            // E22 (e2e 11.12.): without a box «In Bau» is refused — the button is greyed out with the reason, not «Alle Teile sind bereit».
            $buttons .= $order->box === null
                ? ListPage::iconButton(self::ICON_FORWARD, $name['order_building'] . ' →', disabled: __('Dem Auftrag ist kein Gebinde zugeordnet: erst im Kopf ein Gebinde wählen, dann «In Bau».', 'taxmod-manufacturing'), primary: true)
                : ($missing === 0
                ? $this->dialogForm('building', $order, $name['order_building'] . ' →', __('In Bau geben', 'taxmod-manufacturing'),
                    esc_html__('Alle Teile sind bereit.', 'taxmod-manufacturing'), self::ICON_FORWARD, tooltip: sprintf(__('Weiter nach «%s»: der Auftrag geht in den Bau.', 'taxmod-manufacturing'), $name['order_building']), primary: true)
                : $this->dialogForm('building', $order, $name['order_building'] . ' →', __('Trotz Fehlteilen in Bau geben', 'taxmod-manufacturing'),
                    esc_html(sprintf(_n('Achtung: Es fehlt noch %d Position. Der Auftrag bleibt mit «Fehlteile» markiert, bis alles da ist.', 'Achtung: Es fehlen noch %d Positionen. Der Auftrag bleibt mit «Fehlteile» markiert, bis alles da ist.', $missing, 'taxmod-manufacturing'), $missing))
                    . '</p><p><label>' . esc_html__('Grund', 'taxmod-manufacturing') . '<br>' . ListPage::field(InputKind::Line, 'reason', '', ['required' => true, 'size' => 40]) . '</label>',
                    self::ICON_FORWARD, tooltip: sprintf(__('Weiter nach «%s», obwohl noch Teile fehlen; mit Grund.', 'taxmod-manufacturing'), $name['order_building']), primary: true));
        }

        if ($order->step === 'order_test') {
            // Nacht-Review 12.12. (fertigung-a 7, fertigung-b 6): the row offers «Fertigstellen →» as the page and the bar do —
            // it stood there as «Abschließen», greyed out for good while a piece is open (and in «Test» one always is).
            $open     = $this->service->openTestsOf($order);
            $minutes  = $this->service->canRecalculate()
                ? '<div class="taxmod-mf-field"><label>' . esc_html__('Testzeit je Stück', 'taxmod-manufacturing') . ' '
                    . ListPage::field(InputKind::Line, 'test_minutes', '', ['size' => 8, 'placeholder' => '0:05:00']) . '</label></div>' . $this->hidden(['time_for' => 'one'])
                : '';
            $buttons .= $this->dialogForm('finish_all', $order, __('Fertigstellen', 'taxmod-manufacturing') . ' →', __('Alle offenen Stücke fertigstellen', 'taxmod-manufacturing'),
                esc_html(($open > 0
                    ? sprintf(_n('%d offenes Stück gilt als bestanden und geht auf «Wareneingang Produktion». Zurück über «← Zurück in Test».', '%d offene Stück gelten als bestanden und gehen auf «Wareneingang Produktion». Zurück über «← Zurück in Test».', $open, 'taxmod-manufacturing'), $open)
                    : __('Alle offenen Stücke gelten als bestanden und gehen auf «Wareneingang Produktion». Zurück über «← Zurück in Test».', 'taxmod-manufacturing'))
                    . ' ' . __('Hat der Auftrag noch Positionen «später», geschieht nichts: die werden auf der Auftragsseite entschieden.', 'taxmod-manufacturing')),
                self::ICON_FORWARD, __('Alle bestanden', 'taxmod-manufacturing'),
                tooltip: __('Fertigstellen: alle offenen Stücke gelten als bestanden und gehen in den Wareneingang Produktion.', 'taxmod-manufacturing'), fields: $minutes, primary: true);
        } elseif (! $order->isClosed() && $order->isFinished()) {
            $buttons .= $this->dialogForm('done', $order, $name['order_done'] . ' →', __('Abschließen', 'taxmod-manufacturing'),
                // Nacht-Review 12.12. (fertigung-b 5): with a test stage a finished order goes back by «← Zurück in Test».
                esc_html__('Alle Stücke aller Baugruppen sind fertig. Der Auftrag wird als fertig markiert.', 'taxmod-manufacturing') . ' ' . esc_html($this->doneWayBack()),
                self::ICON_FORWARD, __('Abschließen', 'taxmod-manufacturing'), tooltip: sprintf(__('Weiter nach «%s»: Auftrag als fertig markieren.', 'taxmod-manufacturing'), $name['order_done']), primary: true);
        }

        // His word 17.11. 22:04 «warum ist der button gebinde leer räumen überall in fertigung zu sehen»: what is left goes back
        // once the order has ended, and only when something is left.
        if ($order->box !== null && $order->isClosed() && has_filter(ManufacturingService::RETURN_FILTER) && $this->service->presentIn($order->box) !== []) {
            $buttons .= $this->clearLink($order->box, __('Gebinde leer räumen', 'taxmod-manufacturing'));
        }

        if ($order->step === 'order_done' && $test) {
            // The list does not read the boards (CD-7): the action itself refuses an order without finished boards.
            return $buttons . $this->dialogForm('back_test', $order, '← ' . __('Zurück in Test', 'taxmod-manufacturing'), __('Zurück in Test', 'taxmod-manufacturing'),
                esc_html__('Die fertigen Stücke gehen zurück auf «Test», ungetestet. Wieder vor geht es mit «Bestanden» oder «Fertigstellen →».', 'taxmod-manufacturing'),
                self::ICON_BACK, tooltip: __('Zurück in Test: fertige Stücke zurück auf «Test», ungetestet.', 'taxmod-manufacturing'));
        }

        if ($order->isClosed()) {
            // Stefan 05.12.2026: an old «Abgebrochen» can still be deleted.
            $buttons .= $order->step === 'order_cancelled' ? $this->deleteDialog($order) : '';

            // Nacht-Review 12.12. (fertigung-b 27): no step «Offen» any more — the order comes back with the state of its pieces.
            return $buttons . $this->dialogForm('reopen', $order, __('Wieder aufnehmen', 'taxmod-manufacturing'), __('Wieder aufnehmen', 'taxmod-manufacturing'),
                esc_html__('Der Auftrag kommt zurück, mit dem Stand seiner Stücke.', 'taxmod-manufacturing'), ListPage::ICON_UNDO,
                tooltip: __('Wieder aufnehmen: abgebrochenen oder fehlgeschlagenen Auftrag zurückholen, mit dem Stand seiner Stücke.', 'taxmod-manufacturing'));
        }

        // Stefan 05.12.2026: «Löschen» instead of «Abbrechen», only out of «Planung» or «Bereitstellung»; later steps go back to
        // «Bereitstellung» first — the bin stays visible, greyed out, with the way as its tooltip (D-1611).
        return $buttons . (in_array($order->step, ManufacturingService::DELETABLE, true)
            ? $this->deleteDialog($order)
            : ListPage::iconButton(self::ICON_DELETE, __('Löschen', 'taxmod-manufacturing'), disabled: $this->deleteRefusal()));
    }

    /** How a finished order comes back (Nacht-Review 12.12., fertigung-b 5): by its pieces where the model tests, else «Wieder aufnehmen». */
    private function doneWayBack(): string
    {
        return $this->service->structure()->hasValue('order_test')
            ? __('Zurück geht es über «← Zurück in Test».', 'taxmod-manufacturing')
            : __('«Wieder aufnehmen» macht das rückgängig.', 'taxmod-manufacturing');
    }

    /**
     * @param array<int, string> $labels
     * @param list<array{id: int, thing: int, count: float, fitting: string, ref: string}> $positions
     * @param list<array{position: int, thing: int, count: float, needed: float, boards: int, open: float, present: float, missing: float, optional: bool, unused: bool}> $rows
     */
    private function assemblyForm(BuildOrder $order, Assembly $assembly, array $labels, array $positions, array $rows, array $where = []): string
    {
        $refs   = array_column($positions, 'ref', 'id');
        $count  = static fn (float $n): string => ListPage::number($n, 2);
        // Nacht-Review 12.12., A10: a number field takes value, max and step with a point — written with the shown comma («2,5»)
        // the browser dropped the value, the field stood empty and 💾 saved 0 for the position.
        $point  = static fn (float $n): string => DecimalText::stored($n);
        $boxed  = $order->box !== null;
        $form   = self::headFormId($order);
        // D-1615: per position its functions — «Ausschuss …» and «Bestand hinzufügen …» (Stefan 13.12.: stays, the replacement) —
        // instead of a scrap column and a head field.
        $functions = $boxed && $order->step === 'order_building' && ! $order->isClosed();
        $scrap     = $functions && $this->service->canScrap();
        $staging   = $functions ? new StagingSection($this->service, self::NONCE, self::ACTION, $this->tab()) : null;
        $outside   = $scrap ? $this->service->placesOf(array_values(array_unique(array_column($rows, 'thing'))), (int) $order->box) : [];
        $bulk   = 'taxmod-mf-fitbulk-' . $assembly->id;
        // The gate 18.11.: from «Test» on the fitting is done; it is shown, not entered.
        $closed = $order->isClosed() || $order->step !== 'order_building';
        $a      = (string) $assembly->id;
        $grid   = [];
        // D-1762: the same fitting order as staging and the pick list (Bestückregeln, then height).
        // e2e 13.12.: the bare board (position 0) stays the first row.
        $rows   = AssemblyOrder::sort($rows, static fn (array $row): int => (int) $row['thing'],
            ...[...$this->service->assemblyOrder(array_map(static fn (array $row): int => (int) $row['thing'], $rows)), array_values(array_map(static fn (array $row): int => (int) $row['thing'], array_filter($rows, static fn (array $row): bool => $row['position'] === 0)))]);

        foreach ($rows as $row) {
            $position = (string) $row['position'];
            // His report 17.11. «button chaos»: the fields join the master data's form, whose one 💾 saves both.
            $later    = (bool) ($row['later'] ?? false);
            $fit      = $row['position'] === 0 || $row['unused'] || $later || $closed
                ? esc_html($count($row['fitted']))
                // D-1763 (Stefan 13.12. «Einzelschritt»): the parts one by one, not in steps of a whole board.
                : ListPage::field(InputKind::Number, 'fitted[' . $a . '][' . $position . ']', $point($row['fitted']), ['form' => $form, 'label' => __('Bestückt (Teile)', 'taxmod-manufacturing'), 'min' => '0', 'max' => $point($row['needed']), 'step' => fmod($row['count'], 1.0) === 0.0 ? '1' : 'any']);
            // D-1403: what acts on rows is a bulk choice («Nicht verwenden», «Wieder verwenden»); the save keeps what is left out.
            $kept     = $row['unused'] ? '<input type="hidden" name="unused[' . esc_attr($a) . '][]" form="' . esc_attr($form) . '" value="' . esc_attr($position) . '">' : '';
            $tick     = $row['position'] === 0 || $closed ? '' : ListPage::field(InputKind::Tick, 'selected[]', $position, ['form' => $bulk, 'label' => __('Auswählen', 'taxmod-manufacturing')]);
            $cells    = [
                $tick,
                esc_html($row['position'] === 0 ? __('Platine', 'taxmod-manufacturing') : (string) ($refs[$row['position']] ?? '')),
                $this->part($row['thing'], $labels, $order),
                implode(', ', array_map(fn (int $place): string => $this->placeLink($place, $labels[$place] ?? '#' . $place), $where[$row['thing']] ?? [])) ?: '—',
                esc_html($count($row['needed'])),
                // Stefan 13.12. «nach jeder Position nach oben scrollen und speichern»: each count saves itself — the renderer's
                // autosave (D-854/D-1089) on the count alone, so the ticks of the bulk form never send that form.
                '<span class="taxmod-mf-nowrap"' . ($closed ? '' : ' data-taxmod-autosave="on"') . '>' . $fit . '</span>',
                esc_html($boxed ? $count($row['present']) : '—'),
                $boxed && $row['missing'] > 0.0 ? '<span class="taxmod-mf-status taxmod-mf-status-warn">' . esc_html($count($row['missing'])) . '</span>' : '',
                match (true) {
                    $row['unused'] => '<span class="taxmod-mf-status taxmod-mf-status-info">' . esc_html__('nicht verwendet', 'taxmod-manufacturing') . '</span>' . $kept,
                    // D-1652: open, not missing — «Fertig» goes without it.
                    $later         => '<span class="taxmod-mf-status taxmod-mf-status-warn">' . esc_html(in_array($row['position'], $assembly->notSupplied, true) ? __('nicht im Lieferumfang', 'taxmod-manufacturing') : __('später bestücken', 'taxmod-manufacturing')) . '</span>',
                    default        => $row['optional'] ? esc_html__('optional', 'taxmod-manufacturing') : '',
                },
            ];

            if ($functions) {
                $name    = $row['position'] === 0 ? __('Platine', 'taxmod-manufacturing') : (string) ($refs[$row['position']] ?? '') . ' · ' . ($labels[$row['thing']] ?? '#' . $row['thing']);
                $cells[] = '<span class="taxmod-mf-functions">'
                    . ($scrap && ! $row['unused'] ? $this->scrapRow($order, $assembly, (int) $row['position'], $name, array_sum($outside[$row['thing']] ?? [])) : '')
                    . ($staging !== null && ! $row['unused'] ? $staging->addStock($order, (int) $row['thing'], (int) $row['position'], $labels, (float) $row['missing']) : '')
                    . '</span>';
            }

            // The gate 18.11.: a fitting that is only shown has no tick column.
            $grid[] = $closed ? array_slice($cells, 1) : $cells;
        }

        // The lines of a form, not a list: no filter, grouping or actions column (his report 17.11.).
        $table = Table::plain(array_merge($closed ? [] : [[__('Alle wählen', 'taxmod-manufacturing')]], [
            // Nacht-Review 12.12. (fertigung-b 30): the column is called «Material», as in «Material bereitstellen».
            [__('Referenz', 'taxmod-manufacturing')], [__('Material', 'taxmod-manufacturing')], [__('Lagerort', 'taxmod-manufacturing')], [__('Bedarf (Teile)', 'taxmod-manufacturing'), GridMarkup::NUMBER],
            [__('Bestückt (Teile)', 'taxmod-manufacturing')], [__('Im Gebinde', 'taxmod-manufacturing'), GridMarkup::NUMBER], [__('Fehlt', 'taxmod-manufacturing'), GridMarkup::NUMBER],
            [__('Option', 'taxmod-manufacturing')],
        ], $functions ? [[__('Funktionen', 'taxmod-manufacturing')]] : []), $grid, '', $closed ? '' : 'taxmod-mf-ticks');

        // D-1403: the choices on ticked rows; the save is the master data's one 💾.
        // Live-Check 21.11. (88226): a board with nothing to fit has no row to tick — and no bar that acts on none.
        $tickable = array_filter($rows, static fn (array $row): bool => $row['position'] > 0) !== [];
        $bar = $closed || ! $tickable ? '' : Bar::bulk($bulk, self::NONCE, [
            self::BULK_FIT_FULL => __('Voll bestückt (alle Stück)', 'taxmod-manufacturing'),
            self::BULK_FIT_NONE => __('Bestückt auf 0', 'taxmod-manufacturing'),
            self::BULK_UNUSE    => __('Nicht verwenden', 'taxmod-manufacturing'),
            self::BULK_USE      => __('Wieder verwenden', 'taxmod-manufacturing'),
            ...($this->service->canDefer() ? [
                self::BULK_LATER => __('Später bestücken', 'taxmod-manufacturing'),
                self::BULK_NOW   => __('Doch jetzt bestücken', 'taxmod-manufacturing'),
            ] : []),
        ], '', '', false, $scrap ? [$bulk . '-scrap' => [__('Ausschuss …', 'taxmod-manufacturing'), ListPage::dialogAction($bulk . '-scrap', __('Ausschuss …', 'taxmod-manufacturing'),
            __('Ausschuss: ausgewählte Positionen', 'taxmod-manufacturing'), $this->scrapBody($bulk, null, true) . '<p class="description">' . esc_html__('Gilt für jede ausgewählte Position mit derselben Anzahl.', 'taxmod-manufacturing') . '</p>',
            'action', self::BULK_SCRAP, __('Ausschuss buchen', 'taxmod-manufacturing'), $bulk, tooltip: __('Ausschuss der ausgewählten Positionen buchen, mit Grund', 'taxmod-manufacturing'))]] : [])
            . $this->hidden(['order' => (string) $order->id, 'assembly' => (string) $assembly->id, 'tab' => $this->tab()], $bulk);

        return '<h3>' . esc_html($labels[$assembly->revision] ?? '#' . $assembly->revision)
            . ' · ' . esc_html(sprintf(__('%1$d von %2$d bestückt', 'taxmod-manufacturing'), Demand::boardsFitted($rows), $order->count)) . '</h3>'
            . $bar . $table;
    }

    /**
     * D-1615, Stefan 01.12. 06:47 «ein Button und ein Dialog … wie viele und warum»: the dialog «Ausschuss» of one position, a
     * form of its own. Its lines are pieces and reason, several reasons possible; the replacement from stock is ticked when
     * stock lies outside the box.
     */
    private function scrapRow(BuildOrder $order, Assembly $assembly, int $position, string $name, float $outside): string
    {
        $id = 'taxmod-mf-scrap-' . $assembly->id . '-' . $position;

        return '<form method="post" id="' . esc_attr($id) . '" class="taxmod-mf-noprint" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . $this->hidden(['order' => (string) $order->id, 'assembly' => (string) $assembly->id, 'selected[]' => (string) $position, 'tab' => $this->tab()], $id)
            . ListPage::dialogAction($id . '-dialog', __('Ausschuss …', 'taxmod-manufacturing'), sprintf(__('Ausschuss: %s', 'taxmod-manufacturing'), $name),
                $this->scrapBody($id, $outside, $outside > 0.0), 'action', self::BULK_SCRAP, __('Ausschuss buchen', 'taxmod-manufacturing'), $id, self::ICON_SCRAP,
                tooltip: __('Ausschuss: wie viele und warum, mit Ersatz aus dem Lager', 'taxmod-manufacturing'))
            . '</form>';
    }

    /** D-1615: the dialog's lines — pieces and reason, three of them — and the tick for the replacement. */
    private function scrapBody(string $form, ?float $outside, bool $replace): string
    {
        $list  = 'taxmod-mf-scrap-reasons';
        $lines = [];

        for ($i = 0; $i < 3; ++$i) {
            $lines[] = [ListPage::field(InputKind::Number, 'scrap_qty[' . $i . ']', '', ['form' => $form, 'label' => __('Anzahl', 'taxmod-manufacturing'), 'min' => '0', 'step' => '1', 'size' => 4]),
                ListPage::field(InputKind::Line, 'scrap_reason[' . $i . ']', '', ['form' => $form, 'label' => __('Grund', 'taxmod-manufacturing'), 'size' => 30, 'list' => $list])];
        }

        return Table::plain([[__('Anzahl', 'taxmod-manufacturing')], [__('Grund', 'taxmod-manufacturing')]], $lines, '', 'taxmod-mf-scrap-lines')
            . '<p class="description">' . esc_html__('Je Grund eine Zeile; leere Zeilen zählen nicht. «Bestückt» bleibt, wie es ist.', 'taxmod-manufacturing') . '</p>'
            . '<p><label>' . ListPage::field(InputKind::Tick, 'replace', '1', ['form' => $form, 'checked' => $replace]) . ' '
            . esc_html($outside === null
                ? __('Ersatz aus dem Lager ins Gebinde umbuchen', 'taxmod-manufacturing')
                : sprintf(__('Ersatz aus dem Lager ins Gebinde umbuchen (außerhalb des Gebindes: %s)', 'taxmod-manufacturing'), ListPage::number($outside))) . '</label></p>'
            . self::scrapReasons();
    }

    /** The reasons offered — typing stays free. Once per page: an id stands once. */
    private static function scrapReasons(): string
    {
        static $drawn = false;

        if ($drawn) {
            return '';
        }

        $drawn = true;

        return '<datalist id="taxmod-mf-scrap-reasons"><option value="' . esc_attr__('heruntergefallen', 'taxmod-manufacturing') . '"><option value="' . esc_attr__('defekt', 'taxmod-manufacturing')
            . '"><option value="' . esc_attr__('falsch bestückt', 'taxmod-manufacturing') . '"><option value="' . esc_attr__('ausgelötet', 'taxmod-manufacturing') . '"></datalist>';
    }

    /**
     * Only before the first completed board of a revision: in which Material-Kategorie (a group under Hardware) its record is
     * made (D-1261; the word his, 17.11. «das ist die material kategorie»). The modeller's node chooser, the category of another
     * revision of the board preselected and shown, never set unseen (architecture 17.11.). It stands in the master data and
     * joins the finish form by its id: the chooser is a dialog of its own, and inside the finish dialog its shade covered
     * that dialog whole, Cancel included (his report 17.11. 21:37 «unktioniert nix noch nihct mal cancel»).
     */
    private function categoryChooser(BuildOrder $order, Assembly $assembly): string
    {
        return $this->choosers[$order->id . ':' . $assembly->id] ??= $this->drawCategoryChooser($order, $assembly);
    }

    private function drawCategoryChooser(BuildOrder $order, Assembly $assembly): string
    {
        if (! $this->service->canReceive() || $this->service->existingMaterial($assembly->revision, $order->kit) !== null) {
            return '';
        }

        $chooser = apply_filters(\Taxmod\WordPress\Plugin::NODE_CHOOSER_FILTER, '', [
            'name'        => 'category[' . $assembly->id . ']',
            'root'        => $this->service->structure()->node('hardware'),
            'preselected' => $this->service->suggestedSparte($assembly->revision) ?? 0,
            'form'        => self::headFormId($order),
        ]);

        return is_string($chooser) ? $chooser : '';
    }

    /** Once the material is made, the Material-Kategorie it lies in, shown with a link to the material — changed there. */
    private function madeIn(BuildOrder $order, Assembly $assembly): string
    {
        $material = $this->service->canReceive() ? $this->service->existingMaterial($assembly->revision, $order->kit) : null;
        $sparte   = $material === null ? null : $this->service->sparteOf($material);

        if ($sparte === null) {
            return '';
        }

        $open = $this->service->materialUrl($material);

        return esc_html($sparte) . ($open === null ? '' : ' · ' . self::linkTo($open, __('Material öffnen', 'taxmod-manufacturing')));
    }

    /**
     * Stefan 01.12. 06:59: «→ In Test» from the list — every open board fully fitted and completed in one act; the dialog asks
     * what is still missing: the time, and the Material-Kategorie of a board material not made yet.
     */
    private function fitFinishDialog(BuildOrder $order): string
    {
        $open       = $order->count - min(array_map(static fn (Assembly $a): int => $a->done, $order->assemblies) ?: [0]);
        // D-1616 (CD-7): what the list read once; no Sparte proposal here — that would ask per revision.
        $categories = implode('', array_map(fn (Assembly $a): string => array_key_exists($a->revision, $this->materials) && $this->materials[$a->revision] === null
            ? $this->listCategoryChooser($order, $a) : '', $order->assemblies));
        $minutes    = $this->service->canPrice()
            ? '<div class="taxmod-mf-field"><label>' . esc_html__('Produktionszeit aller Stücke', 'taxmod-manufacturing') . ' '
                . ListPage::field(InputKind::Line, 'minutes', $this->service->canTime() ? TimeText::clock($this->service->recordedMinutes($order)) : '', ['required' => true, 'size' => 8, 'placeholder' => '1:30:00']) . '</label></div>'
                . '<input type="hidden" name="time_for" value="all">'
            : '';
        $body = '<div>' . esc_html(sprintf(_n('%d offenes Stück wird voll bestückt und abgeschlossen.', '%d offene Stücke werden voll bestückt und abgeschlossen.', $open, 'taxmod-manufacturing'), $open)) . '</div>'
            . $minutes
            . ($categories === '' ? '' : '<div class="taxmod-mf-field">' . esc_html__('Material-Kategorie', 'taxmod-manufacturing') . ' ' . $categories . '</div>')
            // Nacht-Review 12.12., A7 (D-1701): the way back of a booking is its own step, not the change number.
            . '<div class="description">' . esc_html__('Bucht den Verbrauch aus dem Gebinde und legt die Stücke ungeprüft auf «Test». Fehlt im Gebinde etwas, geschieht nichts und der Grund wird genannt. Zurück über «← Zurück in Bau», solange kein Stück getestet ist.', 'taxmod-manufacturing') . '</div>';

        return '<form method="post" id="' . esc_attr(self::finishFormId($order)) . '" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-mf-inline">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . $this->hidden(['action' => self::ACTION, 'order' => (string) $order->id, 'tab' => $this->tab(), 'view' => ''])
            . ListPage::dialogAction('taxmod-mf-fitfinish-' . $order->id, __('In Test', 'taxmod-manufacturing') . ' →', sprintf(__('%1$s: %2$s', 'taxmod-manufacturing'), __('Alles bestücken und in Test', 'taxmod-manufacturing'), $order->label),
                $body, 'do', 'fit_finish', __('Bestücken und abschließen', 'taxmod-manufacturing'), '', self::ICON_FORWARD,
                tooltip: __('In Test: alle Stücke voll bestücken, abschließen und auf «Test» legen.', 'taxmod-manufacturing'), primary: true)
            . '</form>';
    }

    /**
     * D-1616 as a bulk action (Live-Check 80): the ticked orders in «Bau» fitted fully and finished, each with the same time per
     * piece. No category is asked: that is chosen per revision, at the row's «In Test →».
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function fitFinishBulk(): array
    {
        $switch  = 'taxmod-mf-bulk-fitfinish';
        $minutes = $this->service->canPrice()
            ? '<div class="taxmod-mf-field"><label>' . esc_html__('Produktionszeit je Stück', 'taxmod-manufacturing') . ' '
                // Live-Check 81: not «required» — the field hangs on the list form while its dialog is shut, and a required hidden
                // field stops «Anwenden» before the dialog opens. The server refuses an empty time instead.
                . ListPage::field(InputKind::Line, 'minutes', '', ['size' => 8, 'form' => self::FORM, 'placeholder' => '0:07:30']) . '</label></div>'
            : '';
        $body = $minutes . '<div class="description">' . esc_html__('Jeder markierte Auftrag wird voll bestückt, der Verbrauch aus seinem Gebinde gebucht und seine Stücke ungeprüft auf «Test» gelegt. Fehlt bei einem etwas, braucht er die Kategorie für ein neues Material, oder ist es ein Kit, bleibt er in Bau und wird genannt. Zurück über «← Zurück in Bau», solange kein Stück getestet ist.', 'taxmod-manufacturing') . '</div>';
        $label = __('In Test', 'taxmod-manufacturing') . ' →';

        return [$switch => [$label, ListPage::dialogAction($switch, $label, __('Alles bestücken und in Test: markierte Aufträge', 'taxmod-manufacturing'),
            $body, 'action', self::BULK_FIT_FINISH, __('Bestücken und abschließen', 'taxmod-manufacturing'), self::FORM)]];
    }

    /**
     * Stefan 08.12.: the ticked orders in «Test» finished — every open piece (board or kit) passed and moved, each with the same
     * test time per piece. An order that cannot (a position still «später», no production inbound) stays and is named.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    private function finishAllBulk(): array
    {
        $switch  = 'taxmod-mf-bulk-finishall';
        // Live-Check 81: not «required» on a field of the list form; empty means without test time.
        $minutes = $this->service->canRecalculate()
            ? '<div class="taxmod-mf-field"><label>' . esc_html__('Testzeit je Stück', 'taxmod-manufacturing') . ' '
                . ListPage::field(InputKind::Line, 'test_minutes', '', ['size' => 8, 'form' => self::FORM, 'placeholder' => '0:05:00']) . '</label></div>'
            : '';
        $body  = $minutes . '<div class="description">' . esc_html__('Jedes offene Stück der markierten Aufträge (Platine oder Kit) hat den Test bestanden und geht in «Wareneingang Produktion». Hat ein Auftrag noch Positionen «später», bleibt er in Test und wird genannt. Zurück über «← Zurück in Test».', 'taxmod-manufacturing') . '</div>';
        $label = __('Fertigstellen', 'taxmod-manufacturing') . ' →';

        return [$switch => [$label, ListPage::dialogAction($switch, $label, __('Fertigstellen: markierte Aufträge', 'taxmod-manufacturing'),
            $body, 'action', self::BULK_FINISH_ALL, __('Alle bestanden', 'taxmod-manufacturing'), self::FORM)]];
    }

    private function listCategoryChooser(BuildOrder $order, Assembly $assembly): string
    {
        $chooser = apply_filters(\Taxmod\WordPress\Plugin::NODE_CHOOSER_FILTER, '', [
            'name'        => 'category[' . $assembly->id . ']',
            'root'        => $this->service->structure()->node('hardware'),
            'preselected' => 0,
            'form'        => self::finishFormId($order),
        ]);

        return is_string($chooser) ? $chooser : '';
    }

    private static function finishFormId(BuildOrder $order): string
    {
        return 'taxmod-mf-finish-form-' . $order->id;
    }

    /**
     * D-1419 «Fertigung abschließen →»: how many of the fully fitted boards to complete (all of them preset); a partial
     * completion keeps the rest of the order in «In Fertigung» (his words 17.11. 16:52/16:53).
     *
     * @param array<int, string> $labels
     */
    private function finishDialog(BuildOrder $order, array $labels): string
    {
        $ready = $this->service->readyToFinish($order);
        $max   = $ready === [] ? 0 : min($ready);
        $done  = $order->assemblies === [] ? 0 : min(array_map(static fn (Assembly $a): int => $a->done, $order->assemblies));
        $label = ($order->kit ? __('Kits abschließen', 'taxmod-manufacturing') : __('Fertigung abschließen', 'taxmod-manufacturing')) . ' →';

        if ($max < 1) {
            // Nacht-Review 12.12. (D-1683): in the page's bar, so not filled blue.
            return ListPage::button($label, '', false, attributes: ['type' => 'button', 'disabled' => 'disabled', 'title' => __('Erst wenn ein Stück voll bestückt ist.', 'taxmod-manufacturing')]);
        }

        return $this->finishForm($order, $labels, $max, $done, $label);
    }

    /** @param array<int, string> $labels */
    private function finishForm(BuildOrder $order, array $labels, int $max, int $done, string $label): string
    {
        $categories = array_filter($order->assemblies, fn (Assembly $assembly): bool => $this->categoryChooser($order, $assembly) !== '');

        $body = $order->kit ? $this->kitBody($order, $max, $done, $categories, $labels) : '<div>' . esc_html(sprintf(__('Voll bestückt und offen: %1$d. Abgeschlossen sind %2$d von %3$d.', 'taxmod-manufacturing'), $max, $done, $order->count)) . '</div>'
            . '<div class="taxmod-mf-field"><label>' . esc_html__('Stücke abschließen', 'taxmod-manufacturing') . ' ' . ListPage::field(InputKind::Number, 'boards', (string) $max, ['min' => 1, 'max' => $max, 'required' => true]) . '</label></div>'
            . $this->minutesField($order)
            . ($categories === [] ? '' : '<div>' . esc_html__('Die Material-Kategorie des Stücks fehlt noch: oben in den Stammdaten wählen und 💾.', 'taxmod-manufacturing') . '</div>')
            . $this->systemsLines($categories, $labels)
            . '<div class="description">' . esc_html__('Bucht den Verbrauch ihrer Teile aus dem Gebinde und legt die Stücke ungeprüft auf den Platz «Test». Weniger als alle: der Rest bleibt in Bau, Gebinde und Reservierungen bleiben. Alle: der Auftrag geht in «Test». Zurück über «← Zurück in Bau», solange kein Stück getestet ist.', 'taxmod-manufacturing') . '</div>';

        return '<form method="post" id="' . esc_attr(self::finishFormId($order)) . '" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-mf-inline">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . $this->hidden(['action' => self::ACTION, 'order' => (string) $order->id, 'tab' => $this->tab(), 'view' => 'detail'])
            . ListPage::dialogAction('taxmod-mf-finish-' . $order->id, $label, sprintf(__('%1$s: %2$s', 'taxmod-manufacturing'), $order->kit ? __('Kits abschließen', 'taxmod-manufacturing') : __('Fertigung abschließen', 'taxmod-manufacturing'), $order->label), $body, 'do', 'finish', __('Abschließen', 'taxmod-manufacturing'),
                tooltip: __('Verbrauch buchen und die fertig bestückten Stücke auf «Test» legen.', 'taxmod-manufacturing'))
            . '</form>';
    }

    /**
     * D-1460: at the first completion of a revision its plan's «Systeme» are taken over once into the new material — said here
     * beforehand in one line, changed afterwards in the material (the modeller has no choice of several for modules yet).
     *
     * @param array<int, Assembly> $first the assemblies whose material this completion makes
     * @param array<int, string>   $labels
     */
    private function systemsLines(array $first, array $labels): string
    {
        $choices = $first === [] ? [] : $this->service->systemChoices();
        $html    = '';

        foreach ($choices === [] ? [] : $first as $assembly) {
            $names = array_values(array_intersect_key($choices, array_flip($this->service->planSystems($assembly->revision))));
            $html .= '<div>' . esc_html(($labels[$assembly->revision] ?? '#' . $assembly->revision) . ': ' . ($names === []
                ? __('Systeme: keine im Bauplan', 'taxmod-manufacturing')
                : sprintf(__('Systeme vom Bauplan: %s — werden einmal ins neue Material übernommen; ändern im Material.', 'taxmod-manufacturing'), implode(', ', $names)))) . '</div>';
        }

        return $html;
    }

    /**
     * D-1428: n of N kits packed — board and parts used up from the box, priced like a board with the packing time (D-1425).
     * Stefan 08.12.: the completeness check is the kit's test — the kits go untested onto «Test», like boards.
     */
    /**
     * @param array<int, Assembly> $categories the assemblies whose material this completion makes
     * @param array<int, string>   $labels
     */
    private function kitBody(BuildOrder $order, int $max, int $done, array $categories, array $labels): string
    {
        return '<div>' . esc_html(sprintf(__('Offen: %1$d. Abgeschlossen sind %2$d von %3$d Kits.', 'taxmod-manufacturing'), $max, $done, $order->count)) . '</div>'
            . '<div class="taxmod-mf-field"><label>' . esc_html__('Kits abschließen', 'taxmod-manufacturing') . ' ' . ListPage::field(InputKind::Number, 'boards', (string) $max, ['min' => 1, 'max' => $max, 'required' => true]) . '</label></div>'
            . $this->minutesField($order)
            . ($categories !== [] ? '<div>' . esc_html__('Die Material-Kategorie des Kits fehlt noch: oben in den Stammdaten wählen und 💾.', 'taxmod-manufacturing') . '</div>' : '')
            // D-1460 for kits too (his word 19.11. 07:01).
            . $this->systemsLines($categories, $labels)
            . '<div class="description">' . esc_html__('Bucht den Verbrauch von Platine und Teilen aus dem Gebinde und legt die Kits ungeprüft auf den Platz «Test» (Vollständigkeitskontrolle). Weniger als alle: der Rest bleibt in Bau. Alle: der Auftrag geht in «Test». Zurück über «← Zurück in Bau», solange kein Kit geprüft ist.', 'taxmod-manufacturing') . '</div>';
    }

    /**
     * D-1425: the production time per board, preset from the revision's last completion, else empty — never a guessed number.
     * Only when the stock prices; without it the completion books as before.
     */
    private function minutesField(BuildOrder $order): string
    {
        if (! $this->service->canPrice()) {
            return '';
        }

        $last = null;

        foreach ($order->assemblies as $assembly) {
            $last ??= $this->service->lastMinutes($assembly->revision, $order->kit);
        }

        $settings = SettingsTab::settings();
        $money    = static fn (float $n): string => ListPage::money($n, 'EUR');
        // D-1475: the stopwatch's time, the running stretch included, comes in as the time of all boards of this completion.
        $timed    = $this->service->canTime();
        $recorded = $timed ? $this->service->recordedMinutes($order) : 0.0;
        $forAll   = $recorded > 0.0;
        $value    = $forAll ? $recorded : $last;
        $label    = match (true) {
            $forAll     => $order->kit ? __('Packzeit aller Kits', 'taxmod-manufacturing') : __('Produktionszeit aller Stücke', 'taxmod-manufacturing'),
            $order->kit => __('Packzeit je Kit', 'taxmod-manufacturing'),
            default     => __('Produktionszeit je Stück', 'taxmod-manufacturing'),
        };
        // Stefan 01.12. 18:04: «alle Stücke» is the preset; with recorded time the time is that of all boards of this completion, no choice.
        $scope    = ! $timed ? '' : ($forAll
            ? '<input type="hidden" name="time_for" value="all"><div>' . esc_html(sprintf(__('Aus den Zeiteinträgen: %s, wird auf die abgeschlossenen Stücke geteilt und mit dem Abschluss abgerechnet.', 'taxmod-manufacturing'), TimeText::clock($recorded))) . '</div>'
            : '<div class="taxmod-mf-field"><label>' . esc_html__('Zeit gilt für', 'taxmod-manufacturing') . ' ' . SelectMarkup::of('time_for', [
                'all' => $order->kit ? __('alle Kits dieses Abschlusses (wird geteilt)', 'taxmod-manufacturing') : __('alle Stücke dieses Abschlusses (wird geteilt)', 'taxmod-manufacturing'),
                'one' => $order->kit ? __('ein Kit', 'taxmod-manufacturing') : __('ein Stück', 'taxmod-manufacturing'),
            ], 'all', false) . '</label></div>');

        return '<div class="taxmod-mf-field"><label>' . esc_html($label) . ' ' . ListPage::field(InputKind::Line, 'minutes', $value === null ? '' : TimeText::clock($value), ['required' => true, 'size' => 8, 'placeholder' => '1:30:00']) . '</label></div>'
            . $scope
            /* translators: 1: wage per hour, 2: set-up hours per order */
            . '<div class="description">' . esc_html(sprintf($order->kit
                /* translators: 1: wage per hour, 2: set-up hours per order */
                // Nacht-Review 12.12. (fertigung-a 25/28): the money format brings its «€»; «Einstandspreise», no «Kauf».
                ? __('Preis je Kit = Platine und Teile (Einstandspreise der verbrauchten Posten) + Bereitstellung (%2$s h je Auftrag, verteilt) + Packzeit × %1$s je Stunde. Einstellbar unter Produktion.', 'taxmod-manufacturing')
                : __('Preis je Stück = Teile (Einstandspreise der verbrauchten Posten) + Bereitstellung (%2$s h je Auftrag, verteilt) + Zeit × %1$s je Stunde. Einstellbar unter Produktion.', 'taxmod-manufacturing'), $money($settings->wage), ListPage::number($settings->setupHours, 2))) . '</div>';
    }

    /**
     * Stefan 26.11. «A»: one row per project, every project — its boxes («—» without), what lies in them, the revisions of its
     * plans (each opens its form in the model), its open orders, and «Neuer Auftrag» with the project filled in (D-1325: and the
     * box, when it has exactly one).
     *
     * @param list<BuildOrder> $orders
     * @param array<int, array{project: int, label: string, pieces: ?float}> $boxes place → box, read once by the page
     */
    private function projectList(array $orders, array $boxes): string
    {
        $this->projects ??= $this->service->projects();
        $this->boards   ??= $this->service->boardsOfProjects(array_keys($this->projects));
        $revisions = $this->service->revisionsOfProjects(array_keys($this->projects));
        $rows      = '';

        foreach (ProjectOverview::rows($this->projects, $boxes) as $row) {
            $project = $row['project'];
            $open    = array_filter($orders, static fn (BuildOrder $o): bool => $o->project === $project && ! $o->isClosed());
            // Stefan 01.12.: one entry per line, and a revision opens in the module's own «Revisionen», not in the model.
            // Nacht-Review 12.12. (fertigung-a 6/12): an order opens under the menu point of its step; links through the renderer.
            $orderLinks = implode('<br>', array_map(fn (BuildOrder $o): string => self::linkTo($this->orderUrl($o), $o->label), $open));
            $revisionLinks = implode('<br>', array_map(fn (array $r): string => self::linkTo($this->url(['tab' => 'revisions', 'revision' => $r['revision']]),
                $r['board_label'] . ' · ' . $r['revision_label']), $revisions[$project] ?? []));
            $rows .= ListPage::row('taxmod-mf-projects', (string) $project, [
                self::linkTo(ProjectPages::projectUrl($project), $row['label']),
                $row['boxes'] === [] ? '—' : esc_html(implode(', ', $row['boxes'])),
                esc_html($row['pieces'] === null ? '—' : ListPage::number($row['pieces'], 2)),
                $revisionLinks === '' ? '—' : $revisionLinks,
                $orderLinks === '' ? '—' : $orderLinks,
            ], ListPage::openButton(ProjectPages::projectUrl($project)) . ' ' . (isset($this->boards[$project])
                ? $this->createAction($project, ProjectOverview::onlyBox($row), true)
                : ListPage::iconButton(self::ICON_CREATE, self::createWord(), disabled: self::noPlanWord(), primary: true)), '');
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="7">' . esc_html__('Keine Projekte.', 'taxmod-manufacturing') . '</td></tr>';
        }

        return Table::list([
            [__('Projekt', 'taxmod-manufacturing')],
            [__('Gebinde', 'taxmod-manufacturing')],
            [__('Inhalt (Stück)', 'taxmod-manufacturing'), '8em'],
            [__('Revisionen', 'taxmod-manufacturing')],
            [__('Offene Aufträge', 'taxmod-manufacturing')],
        ], $rows);
    }

    /**
     * Stefan 26.11. «A»: every revision of every plan in one list — its project, plan, whether its bare board is a material,
     * and «Platinenmaterial erzeugen» (D-1572) where it is not yet.
     */
    private function revisionList(int $onlyProject = 0): string
    {
        $this->projects ??= $this->service->projects();
        $revisions = $this->service->revisionsOfProjects($onlyProject > 0 ? [$onlyProject] : array_keys($this->projects));
        $bare      = $this->service->bareBoards();
        $canMake   = $this->service->canMakeBareBoard();
        $rows      = '';
        $count     = 0;

        foreach ($revisions as $project => $list) {
            foreach ($list as $r) {
                $made  = $bare[$r['revision']] ?? 0;
                $open  = $made > 0 ? $this->service->materialUrl($made) : null;
                $page  = ProjectPages::revisionUrl($r['revision']);
                ++$count;
                // Stefan 01.12. «Projektverwaltung im Logistik-Modul»: project and revision open here, never in the model.
                // Stefan 07.12.: the revision leads as the link; on a project's page its own project is no column.
                $cells = [self::linkTo($page, $r['revision_label'])];

                if ($onlyProject === 0) {
                    $cells[] = self::linkTo(ProjectPages::projectUrl($project), $this->projects[$project] ?? '#' . $project);
                }

                $rows .= ListPage::row('taxmod-mf-revisions', (string) $r['revision'], [
                    ...$cells,
                    esc_html($r['board_label']),
                    // Stefan 29.11.: a material opens in the Lager module, never in the model.
                    $made === 0 ? esc_html__('nein', 'taxmod-manufacturing')
                        : ($open === null ? esc_html__('ja', 'taxmod-manufacturing') : self::linkTo($open, __('ja', 'taxmod-manufacturing'))),
                ], ListPage::openButton($page) . ($made === 0 && $canMake ? ' ' . ListPage::button(__('Platinenmaterial erzeugen', 'taxmod-manufacturing'), BareBoardPage::pageUrl($r['revision'])) : ''), '');
            }
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="' . ($onlyProject === 0 ? 6 : 5) . '">' . esc_html__('Keine Revisionen. Eine Revision entsteht am Bauplan eines Projekts.', 'taxmod-manufacturing') . '</td></tr>';
        }

        return Bar::list(sprintf(_n('%d Revision', '%d Revisionen', $count, 'taxmod-manufacturing'), $count))
            . Table::list(array_values(array_filter([
            [__('Revision', 'taxmod-manufacturing')],
            $onlyProject === 0 ? [__('Projekt', 'taxmod-manufacturing')] : null,
            [__('Bauplan', 'taxmod-manufacturing')],
            [__('Platine', 'taxmod-manufacturing'), '6em'],
        ])), $rows);
    }

    private function pages(): ProjectPages
    {
        return new ProjectPages($this->service, $this);
    }

    /** «Neuer Auftrag» for one project, its box filled in when it has exactly one (D-1325); greyed with its reason for a project without a plan. */
    private function createFor(int $project): string
    {
        if ($project <= 0) {
            return '';
        }

        $this->boards ??= $this->service->boardsOfProjects(array_keys($this->projects ??= $this->service->projects()));

        if (! isset($this->boards[$project])) {
            return ListPage::button(self::createWord(), attributes: ['type' => 'button', 'disabled' => '', 'title' => self::noPlanWord()], icon: self::ICON_CREATE);
        }

        $boxes = $this->service->boxesOf($project);

        return $this->createAction($project, count($boxes) === 1 ? (int) array_key_first($boxes) : 0);
    }

    /** Stefan 05.12.: one word for the action everywhere, in the bar, on a page and on a row. */
    private static function createWord(): string
    {
        return __('Neuer Auftrag', 'taxmod-manufacturing');
    }

    /** Stefan 05.12. «Warum fehlt denn da überall neuer Auftrag?»: the button stays, greyed, and says why and where to go. */
    private static function noPlanWord(): string
    {
        return __('Kein Bauplan mit Revision – erst unter «Revisionen» anlegen, dann Neuer Auftrag.', 'taxmod-manufacturing');
    }

    /**
     * «Neuer Auftrag»; from a project (D-1325) with its project and its only box filled in. On a project row it is the row's
     * main function: a round blue icon with its word as tooltip (D-1683), its dialog named by the project so rows don't share one.
     */
    private function createAction(int $project = 0, int $box = 0, bool $row = false): string
    {
        $this->projects ??= $this->service->projects();
        $this->boards   ??= $this->service->boardsOfProjects(array_keys($this->projects));
        $projects       = $project > 0 ? array_intersect_key($this->projects, [$project => true]) : $this->projects;

        $suffix = ($project > 0 ? '-p' . $project : '') . ($box > 0 ? '-' . $box : '');
        $formId = 'taxmod-mf-new-form' . $suffix;
        // His word 2026-11-15: «nimm … tree chooser der hat das ja alles schon und schränke auf die projekte ein» — the modeller's
        // record chooser, limited to the projects; its choice is a radio «project», which the board parts below follow (D-1311).
        $chooser = $project === 0 && has_filter('taxmod_record_chooser')
            ? (string) apply_filters('taxmod_record_chooser', '', [
                'name'       => 'project',
                'node'       => $this->service->structure()->node('project'),
                'label_field' => $this->service->structure()->field('label'),
                'unpickable' => array_keys(array_diff_key($this->projects, $this->boards)),
                'form'       => $formId,
                // His word 2026-11-15: the chooser inline in the dialog, not a second dialog on top of it (D-1084/D-1090 switch).
                'inline'     => true,
            ])
            : '';
        $picker = $chooser !== '' ? $chooser
            : SelectMarkup::of('project', $projects, $project > 0 ? (string) $project : null, attributes: ['required' => 'required'], nothingWord: __('— Projekt wählen —', 'taxmod-manufacturing'));
        $body   = '<div class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Projekt', 'taxmod-manufacturing') . '<br>' . $picker . '</div>'
            . '<label class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Stückzahl', 'taxmod-manufacturing') . '<br>' . ListPage::field(InputKind::Number, 'count', '1', ['min' => 1, 'step' => 1, 'required' => true]) . '</label>';

        // D-1428: «Bestücken» by default; «Kit» packs board and parts for sale.
        if ($this->service->canKit()) {
            $body .= '<div class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Art', 'taxmod-manufacturing') . '<br>'
                . ListPage::field(InputKind::Choice, 'art', 'fitting', ['choices' => ['fitting' => __('Bestücken', 'taxmod-manufacturing'), 'kit' => __('Kit (Platine + Teile zum Verkauf)', 'taxmod-manufacturing')]]) . '</div>';
        }

        // D-1311: the boards of the chosen project show in the dialog itself; the server still takes only that project's.
        // Live-Check 21.11.: with many projects every single board came ticked in its hidden part (28 ticks sent); only a
        // dialog for one project ticks its single board.
        $shown = array_intersect_key($this->boards, $projects);

        // e2e 14.12. (D-1766): with «Planung überspringen» the order starts in «Bereitstellung», where the head is fixed — so the
        // box is chosen here, its project's only box filled in. Hidden parts post too, so each project names its own field.
        $boxesOf = $this->service->boxesOfProjects(array_keys($shown));

        foreach ($shown as $project => $boards) {
            $body .= ListPage::shownBy('project', (string) $project, '<fieldset><legend>' . esc_html__('Baupläne', 'taxmod-manufacturing') . '</legend>' . $this->boardBoxes($boards, count($shown) === 1) . '</fieldset>'
                . $this->boxChoice($project, $boxesOf[$project] ?? [], $box));
        }

        $body .= $this->hidden(['choosing' => '1']);

        return '<form method="post" id="' . esc_attr($formId) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . $this->hidden(['action' => self::ACTION, 'tab' => $this->tab()])
            . ListPage::dialogAction('taxmod-mf-new' . $suffix, self::createWord(), __('Anlegen: Fertigungsauftrag', 'taxmod-manufacturing'), $body, 'do', 'create', __('Anlegen', 'taxmod-manufacturing'),
                icon: $row ? self::ICON_CREATE : '', tooltip: $row ? __('Neuer Fertigungsauftrag für dieses Projekt', 'taxmod-manufacturing') : '', primary: $row)
            . '</form>';
    }

    /**
     * The box of a new order, per project: the given one, else the project's only box; «— kein Gebinde —» stays choosable.
     *
     * @param array<int, string> $boxes box id → name
     */
    private function boxChoice(int $project, array $boxes, int $given = 0): string
    {
        $chosen = isset($boxes[$given]) ? $given : (count($boxes) === 1 ? (int) array_key_first($boxes) : 0);

        return '<label class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Gebinde', 'taxmod-manufacturing') . '<br>'
            . SelectMarkup::of(self::boxField($project), [0 => __('— kein Gebinde —', 'taxmod-manufacturing')] + $boxes, (string) $chosen, false) . '</label>';
    }

    /** The name of a new order's box field for one project ({@see boxChoice()}). */
    public static function boxField(int $project): string
    {
        return 'box_' . $project;
    }

    /** Second step of «Neuer Auftrag»: which boards of the chosen project are built, each in its newest revision (D-1300). */
    private function chooseBoards(): string
    {
        $project = absint($_GET['neu'] ?? 0);

        if ($project === 0) {
            return '';
        }

        $boards = $this->service->boardsOf($project);

        if ($boards === []) {
            return '<div class="notice notice-error"><p>' . esc_html($this->message(ManufacturingError::projectWithoutBoards($project))) . '</p></div>';
        }

        $boxes = $this->boardBoxes($boards);
        $name = $this->service->labelsOf([$project])[$project] ?? '#' . $project;

        return '<div class="notice notice-info"><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . $this->hidden(['action' => self::ACTION, 'tab' => $this->tab(), 'do' => 'create', 'choosing' => '1', 'project' => (string) $project, 'count' => sanitize_text_field(wp_unslash((string) ($_GET['count'] ?? '1')))])
            . '<p><strong>' . esc_html(sprintf(__('Welche Baupläne von «%s» sollen gebaut werden?', 'taxmod-manufacturing'), $name)) . '</strong></p>'
            . Bar::buttons([
                // Nacht-Review 12.12. (D-1683): in a bar, so not filled blue.
                ListPage::button(__('Anlegen', 'taxmod-manufacturing')),
                ListPage::button(__('Abbrechen', 'taxmod-manufacturing'), $this->url(['tab' => $this->tab()])),
            ])
            . $boxes
            . $this->boxChoice($project, $this->service->boxesOf($project))
            . '</form></div>';
    }

    /** D-1308: «Speichern» with the diskette, first in the toolbar above its form. */
    private function saveButton(string $form = ''): string
    {
        // A save that stands in a bar outside its form joins it by `form=` (D-1403: one row).
        return ControlMarkup::button(Control::saving('submit', '1', __('Speichern', 'taxmod-manufacturing'), __('Speichern', 'taxmod-manufacturing'), form: $form));
    }

    /** @param array<int, string> $boards newest revision id => label; a single board comes ticked when `$tickSingle` */
    private function boardBoxes(array $boards, bool $tickSingle = true): string
    {
        $only  = $tickSingle && count($boards) === 1;
        $boxes = '';

        foreach ($boards as $revision => $label) {
            $boxes .= '<p><label>' . ListPage::field(InputKind::Tick, 'boards[]', (string) $revision, ['checked' => (bool) ($only)]) . ' ' . esc_html($label) . '</label></p>';
        }

        return $boxes;
    }

    /**
     * D-1475: start or stop, and the time recorded. The server counts; the page only lets the shown time run on.
     */
    private function timerControl(BuildOrder $order, string $form): string
    {
        $runs    = Stopwatch::runs($order);
        $minutes = Stopwatch::minutes($order, ManufacturingService::now());
        $button  = ControlMarkup::button($runs
            ? new Control('do', 'timer_stop', __('Zeit anhalten', 'taxmod-manufacturing'), __('Zeit anhalten', 'taxmod-manufacturing'), true, false, 'controls-pause', $form)
            : new Control('do', 'timer_start', __('Zeit starten', 'taxmod-manufacturing'), __('Zeit starten', 'taxmod-manufacturing'), true, false, 'controls-play', $form));

        return $button . ' <span class="taxmod-mf-timer" data-taxmod-mf-timer="' . esc_attr($runs ? (string) round($minutes * 60) : '') . '" title="' . esc_attr__('Erfasste Zeit (Stunden:Minuten)', 'taxmod-manufacturing') . '">'
            . esc_html(Stopwatch::clock($minutes)) . ' h</span>';
    }

    /** D-1464 «Fehlgeschlagen …»: the plan does not work — the whole order, with what was found. */
    private function failDialog(BuildOrder $order): string
    {
        return $this->dialogForm('failed', $order, __('Fehlgeschlagen …', 'taxmod-manufacturing'), __('Fehlgeschlagen', 'taxmod-manufacturing'),
            '<label>' . esc_html__('Befund', 'taxmod-manufacturing') . '<br>' . ListPage::field(InputKind::Line, 'finding', '', ['required' => true, 'size' => 40]) . '</label></p>'
            . '<p class="description">' . esc_html__('Der Bauplan funktioniert nicht. Die Revision gilt dann als «Nicht bestätigt». Ein einzelnes Stück, das nicht geht, ist Ausschuss: «Verschrotten» unter Positionen. «Wieder aufnehmen» nimmt es zurück.', 'taxmod-manufacturing'), tooltip: __('Der Bauplan funktioniert nicht; mit Befund.', 'taxmod-manufacturing'));
    }

    /** Stefan 05.12.2026: why a later step is not deleted, and the way to it. */
    private function deleteRefusal(): string
    {
        $name = self::viewLabels();

        return sprintf(__('Löschen geht nur in «%1$s» oder «%2$s»: erst zurück nach «%2$s».', 'taxmod-manufacturing'), $name['order_planned'], $name['order_staging']);
    }

    /**
     * Nacht-Review 12.12., A5: the dialog is the action and «Abbrechen», the action blue — it had «Zurück» as the blue button
     * first and no «Abbrechen» (Prüftor 21.11., when the action itself was still called «Abbrechen»).
     */
    private function deleteDialog(BuildOrder $order, string $icon = self::ICON_DELETE): string
    {
        return $this->dialogForm('delete', $order, __('Löschen', 'taxmod-manufacturing'), __('Auftrag löschen', 'taxmod-manufacturing'),
            esc_html__('Der Auftrag wird gelöscht, seine Reservierungen werden storniert. Was schon im Gebinde liegt, bleibt dort. Die Änderungsnummer holt den Auftrag zurück, ohne Reservierungen; die müssen dann neu gesetzt werden.', 'taxmod-manufacturing'), $icon,
            __('Auftrag löschen', 'taxmod-manufacturing'), tooltip: __('Auftrag löschen; Reservierungen werden storniert.', 'taxmod-manufacturing'));
    }

    /**
     * Stefan 30.11. 20:26 «woher weißt du, wohin die Teile zurückkommen … eigentlich müssen wir auf den Bestand von der Box
     * kommen»: the box's stock in the stock module, where each lot is booked on with its own «Umbuchen» — nothing booked here.
     */
    /**
     * Nacht-Review 12.12. (fertigung-b 22): a row's Storno books at once, so it asks first, in the shared dialog — as the Storno
     * of a scrapped piece does. The attributes for the button.
     *
     * @return array<string, string>
     */
    public static function asks(string $message): array
    {
        ListPage::confirm($message);

        return ['data-taxmod-confirm' => $message];
    }

    /** D-1611: a way back that cannot go now stays visible, greyed out, with its reason as tooltip. */
    private static function refused(string $label, string $reason): string
    {
        return ListPage::button($label, attributes: ['type' => 'button', 'disabled' => '', 'title' => $reason]);
    }

    public static function isFitted(BuildOrder $order): bool
    {
        return array_filter($order->assemblies, static fn (Assembly $a): bool => array_filter(array_column($a->fitted, 'pieces')) !== []) !== [];
    }

    private function clearLink(int $box, string $label): string
    {
        $url = $this->service->placeUrl($box);

        return $url === null ? '' : ListPage::button($label, $url, attributes: ['title' => __('Öffnet den Bestand des Gebindes im Lager; dort jeden Posten an seinen Platz umbuchen.', 'taxmod-manufacturing')]);
    }

    private function dialogForm(string $do, BuildOrder $order, string $opener, string $title, string $body, string $icon = '', string $submit = '', string $back = '', string $tooltip = '', string $fields = '', bool $primary = false): string
    {
        // Nacht-Review 12.12. (fertigung-a 27): the confirm button says the action, without the opener's arrow or ellipsis.
        $submit = $submit !== '' ? $submit : trim(str_replace(['←', '→', '…'], '', $opener));

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-mf-inline">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . $this->hidden(['action' => self::ACTION, 'order' => (string) $order->id, 'tab' => $this->tab(), 'view' => absint($_GET['auftrag'] ?? 0) === $order->id ? 'detail' : ''])
            // D-1436: the title is the verb, and the order it acts on.
            . ListPage::dialogAction('taxmod-mf-' . $do . '-' . $order->id, $opener, sprintf(__('%1$s: %2$s', 'taxmod-manufacturing'), $title, $order->label), '<p>' . $body . '</p>' . $fields, 'do', $do,
                // D-1683: `primary` marks the row's main function; it shows on an icon opener only.
                $submit, '', $icon, back: $back, tooltip: $tooltip, primary: $primary)
            . '</form>';
    }

    private function testSection(): TestSection
    {
        return new TestSection($this->service, self::NONCE, $this->tab());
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

    private function notice(): string
    {
        $error = sanitize_text_field(rawurldecode(wp_unslash((string) ($_GET['err'] ?? ''))));

        if ($error !== '') {
            return '<div class="notice notice-error"><p>' . esc_html($error) . '</p></div>';
        }

        $text = [
            'created'   => __('Auftrag angelegt.', 'taxmod-manufacturing'),
            'saved'     => __('Baugruppe gespeichert.', 'taxmod-manufacturing'),
            'saved_booked'   => __('Baugruppe gespeichert, Verbrauch im Lager gebucht.', 'taxmod-manufacturing'),
            'saved_unbooked' => __('Baugruppe gespeichert. Der Verbrauch ist noch nicht gebucht: das Lager bietet die Buchung noch nicht an.', 'taxmod-manufacturing'),
            'box'       => __('Gebinde gespeichert.', 'taxmod-manufacturing'),
            'head'      => __('Auftrag gespeichert.', 'taxmod-manufacturing'),
            'options'   => __('Aufbau-Optionen gespeichert.', 'taxmod-manufacturing'),
            'readded'   => __('Position wieder hinzugefügt.', 'taxmod-manufacturing'),
            'stepped_back' => __('Einen Schritt zurück.', 'taxmod-manufacturing'),
            'stepped'      => __('Die gewählten Aufträge sind weitergestellt.', 'taxmod-manufacturing'),
            'stepped_back_fitted' => __('Schon bestückt, nicht zurückgestellt; erst die Bestückung auf 0 setzen:', 'taxmod-manufacturing'),
            'back_refused'  => __('Nicht zurückgestellt, bitte einzeln öffnen, der Grund steht am Knopf:', 'taxmod-manufacturing'),
            'fit_finish_refused' => __('Nicht in Test gelegt (Fehlteil im Gebinde, Kategorie für ein neues Material fehlt, oder Kit), bitte einzeln öffnen:', 'taxmod-manufacturing'),
            'fit_finish_no_time' => __('Nichts in Test gelegt: bitte die Produktionszeit je Stück angeben.', 'taxmod-manufacturing'),
            'finish_all_refused' => __('Nicht fertiggestellt (Positionen «später» offen oder kein Wareneingang Produktion), bitte einzeln öffnen:', 'taxmod-manufacturing'),
            'finished_all_bulk'  => __('Die markierten Aufträge sind fertiggestellt: alle offenen Stücke bestanden und in «Wareneingang Produktion». Zurück über «← Zurück in Test».', 'taxmod-manufacturing'),
            'fit_finished'  => __('Die markierten Aufträge sind voll bestückt und liegen ungeprüft auf «Test». Zurück über «← Zurück in Bau», solange kein Stück getestet ist.', 'taxmod-manufacturing'),
            'stepped_short' => __('Nicht in Bau gegangen (Fehlteile oder kein Gebinde), bitte einzeln öffnen:', 'taxmod-manufacturing'),
            'reordered' => __('Fehlendes als Bedarf im Einkauf angelegt.', 'taxmod-manufacturing'),
            'nothing_missing' => __('Es fehlt nichts, was nirgends am Lager liegt.', 'taxmod-manufacturing'),
            'withdrawn' => __('Bedarf zurückgenommen: angemeldete Positionen und Positionen in Händler-Entwürfen sind aus dem Einkauf entfernt. Bestelltes bleibt.', 'taxmod-manufacturing'),
            'picked'    => __('Abgehakte Teile ins Gebinde umgebucht.', 'taxmod-manufacturing'),
            'nothing_picked' => __('Nichts abgehakt, nichts gebucht.', 'taxmod-manufacturing'),
            'whole_pieces' => __('Ablängen geht nur in ganzen Stück, nichts gebucht.', 'taxmod-manufacturing'),
            // Nacht-Review 12.12. (fertigung-b 5): the way back a finished order really has.
            'closed'    => __('Auftrag abgeschlossen.', 'taxmod-manufacturing') . ' ' . $this->doneWayBack(),
            'cancelled' => __('Abgebrochen. «Wieder aufnehmen» macht das rückgängig.', 'taxmod-manufacturing'),
            'deleted'   => __('Auftrag gelöscht, Reservierungen storniert. Die Änderungsnummer holt den Auftrag zurück, ohne Reservierungen.', 'taxmod-manufacturing'),
            'delete_refused' => __('Nicht gelöscht, bitte einzeln öffnen, der Grund steht am Knopf:', 'taxmod-manufacturing'),
            'reopened'  => __('Wieder aufgenommen.', 'taxmod-manufacturing'),
            // Nacht-Review 12.12., A9: «Wieder aufnehmen» is refused for an order that has not ended.
            'reopen_refused' => __('Nicht wieder aufgenommen: das geht nur für abgebrochene oder fehlgeschlagene Aufträge. Diese bleiben, wie sie sind:', 'taxmod-manufacturing'),
            'failed'    => __('Fehlgeschlagen eingetragen; die Revision gilt als «Nicht bestätigt».', 'taxmod-manufacturing'),
            'staging'   => __('In Bereitstellung.', 'taxmod-manufacturing'),
            'reserved'  => __('Abgehakte Teile für den Auftrag reserviert.', 'taxmod-manufacturing'),
            'changed'   => __('Reservierung geändert.', 'taxmod-manufacturing'),
            'released'  => __('Reservierung aufgehoben (Storno im Lager).', 'taxmod-manufacturing'),
            'taken'     => __('Bestand in die Position übernommen: dort «Reservieren» oder «Umbuchen».', 'taxmod-manufacturing'),
            'rounded'   => __('Rundkontakt-Leisten für die fehlenden Positionen reserviert.', 'taxmod-manufacturing'),
            'no_round'  => __('Keine Rundkontakt-Leiste derselben Art in genug Menge am Lager.', 'taxmod-manufacturing'),
            'cleared'   => __('Gebinde leer geräumt, alles zurück an seinen Platz.', 'taxmod-manufacturing'),
            'building'  => __('In Bau.', 'taxmod-manufacturing'),
            'kits_finished' => __('Kits abgeschlossen: Verbrauch von Platine und Teilen gebucht, Kits ungeprüft auf «Test». Der Auftrag ist jetzt in Test. Zurück über «← Zurück in Bau», solange kein Kit geprüft ist.', 'taxmod-manufacturing'),
            'finished'      => __('Fertigung abgeschlossen: Verbrauch gebucht, Stücke ungeprüft auf «Test». Der Auftrag ist jetzt in Test. Zurück über «← Zurück in Bau», solange kein Stück getestet ist.', 'taxmod-manufacturing'),
            'kits_part'     => __('Kits teilweise abgeschlossen: Verbrauch gebucht, Kits ungeprüft auf «Test». Der Rest bleibt in Bau.', 'taxmod-manufacturing'),
            'finished_part' => __('Teil abgeschlossen: Verbrauch gebucht, Stücke ungeprüft auf «Test». Der Rest bleibt in Bau.', 'taxmod-manufacturing'),
            'test_passed'   => __('Test bestanden eingetragen.', 'taxmod-manufacturing'),
            'test_failed'   => __('Nacharbeit eingetragen; das Stück wartet auf Nacharbeit und neuen Test.', 'taxmod-manufacturing'),
            'scrapped'      => __('Verschrottet (Defekt/Ausschuss im Lager). Zurück per «Stornieren» am Stück.', 'taxmod-manufacturing'),
            // Nacht-Review 12.12. (fertigung-a 26): the Storno stands in the head's row «Ausschuss», not under «Gebucht».
            'scrapped_parts'    => __('Ausschuss gebucht (Defekt/Ausschuss aus dem Gebinde). «Stornieren» steht im Kopf in der Zeile «Ausschuss».', 'taxmod-manufacturing'),
            'scrapped_replaced' => __('Ausschuss gebucht und Ersatz ins Gebinde umgebucht. «Stornieren» im Kopf in der Zeile «Ausschuss» nimmt beides zurück.', 'taxmod-manufacturing'),
            /* translators: %s: pieces for which no replacement was found in stock */
            'scrapped_short'    => sprintf(__('Ausschuss gebucht; für %s Stück fand sich kein Ersatz am Lager.', 'taxmod-manufacturing'), ListPage::number((float) DecimalText::typed(sanitize_text_field(wp_unslash((string) ($_GET['ohne'] ?? '0')))))),
            'alternative_remembered' => __('Als Alternative gemerkt: die Positionen mit diesem Material erlauben es jetzt. Rückgängig mit «Nicht mehr als Alternative führen».', 'taxmod-manufacturing'),
            'alternative_forgotten'  => __('Nicht mehr als Alternative geführt.', 'taxmod-manufacturing'),
            'scrap_cancelled'   => __('Ausschuss storniert, Ersatz zurück an seinen Platz.', 'taxmod-manufacturing'),
            'deferred'          => __('Später bestücken vermerkt. «Fertig» geht ohne diese Positionen.', 'taxmod-manufacturing'),
            'refilled'          => __('Nachbestückt: Verbrauch für die fertigen Stücke gebucht, Vermerk entfernt. Zurück per «Stornieren» im Kopf in der Zeile «Nachbestückung».', 'taxmod-manufacturing'),
            'refill_cancelled'  => __('Nachbestückung storniert; die Positionen sind wieder «später bestücken».', 'taxmod-manufacturing'),
            'passed_moved'  => __('Bestanden: fertig und auf «Wareneingang Produktion» umgebucht. Zurück über «← Zurück in Test» am Stück.', 'taxmod-manufacturing'),
            'retested'      => __('Nacharbeit erledigt: das Stück ist wieder in Test, ungetestet.', 'taxmod-manufacturing'),
            'unscrapped'    => __('Verschrotten storniert: das Stück liegt wieder da und steht in «Nacharbeit».', 'taxmod-manufacturing'),
            'pick_cancelled' => __('Umbuchung storniert: die Teile liegen wieder an ihrem Platz.', 'taxmod-manufacturing'),
            'price_recalculated'     => __('Preis neu berechnet: Teile zu heutigen Werten, Zeiten unverändert, nichts gebucht.', 'taxmod-manufacturing'),
            'price_still_incomplete' => __('Preis neu berechnet, aber noch unvollständig: mindestens ein verbrauchter Posten hat weiterhin keinen Wert je Stück.', 'taxmod-manufacturing'),
            'finished_all'  => __('Fertig: alle offenen Stücke bestanden und auf «Wareneingang Produktion» umgebucht. Zurück über «← Zurück in Test».', 'taxmod-manufacturing'),
            'back_to_test'  => __('Zurück in Test: die fertigen Stücke liegen wieder ungetestet auf «Test».', 'taxmod-manufacturing'),
            'back_to_build' => __('Zurück in Bau: die Fertigmeldung ist zurückgenommen, die Teile liegen wieder im Gebinde.', 'taxmod-manufacturing'),
            'timer_started' => __('Zeitmessung läuft.', 'taxmod-manufacturing'),
            'timer_stopped' => __('Zeitmessung angehalten, Zeit summiert.', 'taxmod-manufacturing'),
        ][$key = sanitize_key((string) ($_GET['msg'] ?? ''))] ?? '';
        $act  = absint($_GET['act'] ?? 0);

        if ($text !== '' && $act > 0) {
            // Nacht-Review 12.12., A7 (D-1701): the stock refuses the undo of an act that holds a booking (its way back is the
            // Storno or the step back, named in the message) — only an act without a booking promises the change number as way back.
            $text .= ' ' . (in_array($key, self::UNDOABLE, true)
                /* translators: %d: the change number of the modeller (D-1410) */
                ? sprintf(__('Änderung Nr. %d, zurücknehmen unter Taxonomy Modeller › Änderungen.', 'taxmod-manufacturing'), $act)
                /* translators: %d: the change number of the modeller (D-1410) */
                : sprintf(__('Änderung Nr. %d.', 'taxmod-manufacturing'), $act));
        }

        // D-1460: the new material named with the systems taken over, linked where they are changed.
        $made = absint($_GET['made'] ?? 0);
        $tail = '';

        if ($text !== '' && $made > 0) {
            $names = array_values(array_intersect_key($this->service->systemChoices(), array_flip(array_map('absint', explode(',', (string) ($_GET['systems'] ?? ''))))));
            $url   = $this->service->stockUrl($made);
            $tail  = ' ' . esc_html($names === [] ? __('Systeme: keine im Bauplan.', 'taxmod-manufacturing') : sprintf(__('Systeme übernommen: %s.', 'taxmod-manufacturing'), implode(', ', $names)))
                . ($url === null ? '' : ' ' . self::linkTo($url, __('Neues Material öffnen', 'taxmod-manufacturing')));
        }

        // Prüftor 21.11. (b): the orders a bulk «In Bau» left standing, each linked to its own page, where it is given its reason.
        $short = array_filter(array_map('absint', explode(',', (string) ($_GET['short'] ?? ''))));

        if ($short !== []) {
            $names = array_map(fn (BuildOrder $o): string => self::linkTo($this->orderUrl($o), $o->label),
                array_values(array_filter($this->service->orders(), static fn (BuildOrder $o): bool => in_array($o->id, $short, true))));

            return '<div class="notice notice-warning"><p>' . esc_html($text) . ' ' . implode(', ', $names) . '</p></div>';
        }

        return $text === '' ? '' : '<div class="notice notice-success"><p>' . esc_html($text) . $tail . '</p></div>';
    }

    public function message(ManufacturingError $error): string
    {
        return match ($error->reason) {
            'not_configured'           => sprintf(__('Im Modell fehlt %s.', 'taxmod-manufacturing'), $error->detail),
            'not_a_revision'           => sprintf(__('#%s ist keine Revision eines Bauplans.', 'taxmod-manufacturing'), $error->detail),
            'shortage_without_reason'  => __('Es fehlen noch Teile: bitte einen Grund angeben.', 'taxmod-manufacturing'),
            'no_board_chosen'          => __('Kein Bauplan gewählt.', 'taxmod-manufacturing'),
            'project_without_boards'   => __('Das Projekt hat keinen Bauplan mit Revision.', 'taxmod-manufacturing'),
            'count_not_positive'       => __('Die Stückzahl muss eine ganze Zahl ab 1 sein.', 'taxmod-manufacturing'),
            /* translators: %s: the parts the box lacks, «2 × name, …» */
            'short_at_finish'          => sprintf(__('Im Gebinde fehlt für «Fertig»: %s. Erst umbuchen oder «Aus Bestand wählen», dann fertig melden.', 'taxmod-manufacturing'), $error->detail),
            'due_not_date'             => __('Der Wunschtermin ist kein gültiges Datum.', 'taxmod-manufacturing'),
            'count_below_done'         => __('Die Stückzahl darf nicht unter die fertigen Stücke fallen.', 'taxmod-manufacturing'),
            'unknown_order'            => __('Diesen Auftrag gibt es nicht.', 'taxmod-manufacturing'),
            'assembly_not_of_order'    => __('Diese Baugruppe gehört nicht zum Auftrag.', 'taxmod-manufacturing'),
            'boards_out_of_range'      => __('Eine Stückzahl liegt außerhalb von 0 bis zur Stückzahl.', 'taxmod-manufacturing'),
            'pieces_out_of_range'      => __('Bestückt liegt außerhalb von 0 bis zum Bedarf.', 'taxmod-manufacturing'),
            'done_beyond_fitted'       => __('Fertig können höchstens so viele Stücke sein, wie voll bestückt sind.', 'taxmod-manufacturing'),
            'sparte_needed'            => __('Für das erste fertige Stück dieser Revision bitte die Material-Kategorie wählen.', 'taxmod-manufacturing'),
            /* translators: %s: what was typed */
            'not_a_duration'           => sprintf(__('«%s» ist keine Zeit, die das Feld versteht. Beispiele: 1:30, 90 min, 1,5 h.', 'taxmod-manufacturing'), $error->detail),
            'not_an_amount'            => __('Die Produktionszeit fehlt oder ist keine Zeit ab 0 (z. B. 1:30:00, 90 min oder 7,5 für Minuten).', 'taxmod-manufacturing'),
            'text_needed'              => $error->detail === 'reason' ? __('Bitte einen Grund für das Verschrotten angeben; nichts gebucht.', 'taxmod-manufacturing') : __('Bitte eintragen, was beim Test aufgefallen ist; nichts gebucht.', 'taxmod-manufacturing'),
            /* translators: %s: asked > ready */
            'not_ready_to_finish'      => sprintf(__('So viele Stücke sind nicht voll bestückt und offen (%s).', 'taxmod-manufacturing'), $error->detail),
            'no_act_bracket'           => __('Der Abschluss braucht einen neueren Taxonomy Modeller (ein Vorgang für alle Buchungen); nichts gebucht.', 'taxmod-manufacturing'),
            'boards_tested'            => __('Zurück in Bau geht nur, solange kein Stück getestet ist und alle auf «Test» liegen. Erst «← Zurück in Test».', 'taxmod-manufacturing'),
            'tests_open'               => __('Erst wenn jedes Stück den Test bestanden hat oder verschrottet ist.', 'taxmod-manufacturing'),
            'nothing_selected'         => __('Kein Stück dieses Auftrags angehakt.', 'taxmod-manufacturing'),
            'not_deletable'            => __('Löschen geht nur in Planung oder Bereitstellung: erst zurück nach Bereitstellung.', 'taxmod-manufacturing'),
            'bookings_left'            => __('Der Auftrag hat noch eigene Buchungen (Verbrauch, Zugang oder Ausschuss): erst stornieren, dann löschen.', 'taxmod-manufacturing'),
            'stock_refused'            => sprintf(__('Das Lager hat die Buchung abgelehnt, nichts gespeichert: %s', 'taxmod-manufacturing'), $error->detail),
            'cut_not_reserved'         => sprintf(/* translators: %s: why the stock refused */ __('Abgelängt; die Stücke liegen im Gebinde, die Reservierung für die Position hat das Lager abgelehnt: %s', 'taxmod-manufacturing'), $error->detail),
            'assemblies_not_done'      => __('Erst wenn alle Stücke fertig sind, lässt sich der Auftrag abschließen.', 'taxmod-manufacturing'),
            'position_not_on_revision' => __('Nur optionale Positionen der Stückliste lassen sich weglassen.', 'taxmod-manufacturing'),
            'no_production_inbound'    => __('Im Lager ist kein Platz für «Wareneingang Produktion» eingestellt. Bitte unter Lager › Grundeinstellungen wählen; danach geht «Bestanden».', 'taxmod-manufacturing'),
            'boards_fixed'             => __('Baupläne ändern geht nur, solange der Auftrag in Planung ist.', 'taxmod-manufacturing'),
            'boards_reserved'          => __('Der Auftrag hat Reservierungen. Erst freigeben, dann einen Bauplan entfernen.', 'taxmod-manufacturing'),
            'head_fixed'               => __('Ein abgeschlossener Auftrag behält seine Stückzahl.', 'taxmod-manufacturing'),
            'foreign_variant'          => __('Diese Variante gehört nicht zum Bauplan der Platine.', 'taxmod-manufacturing'),
            'readd_after_use'          => __('Von dieser Baugruppe ist schon etwas verbraucht; die Position kommt nur noch über eine Nachbuchung dazu.', 'taxmod-manufacturing'),
            'no_step_back'             => __('Zurück geht nur, solange nichts bestückt ist: zuerst die Bestückung je Position zurücknehmen (Positionen markieren → «Bestückt auf 0»).', 'taxmod-manufacturing'),
            'later_after_done'         => __('«Später bestücken» geht nur, solange von dieser Baugruppe noch kein Stück fertig ist. Erst die Fertigmeldung zurücknehmen.', 'taxmod-manufacturing'),
            /* translators: %s: the open positions, «JP1, JP2» */
            'deferred_undecided'       => sprintf(__('Für jede offene Position bitte «Nachbestücken» oder «Nicht im Lieferumfang» wählen: %s. Nichts gebucht.', 'taxmod-manufacturing'), $error->detail),
            'model_refused'            => sprintf(__('Das Modell hat abgelehnt: %s', 'taxmod-manufacturing'), $error->detail),
            'unknown_status'           => __('In diesem Schritt nicht möglich.', 'taxmod-manufacturing'),
            default                    => __('Unbekannte Aktion.', 'taxmod-manufacturing'),
        };
    }

    /** The step, and «Fehlteile» while an order that went into building with parts missing still lacks some (D-1301). */
    private function stepCell(BuildOrder $order, int $missing): string
    {
        $html = esc_html($this->orderStepLabel($order->step));

        if ($order->step === 'order_building' && $order->shortageReason !== '' && $missing > 0) {
            $html .= ' <strong title="' . esc_attr($order->shortageReason) . '">' . esc_html__('Fehlteile', 'taxmod-manufacturing') . '</strong>';
        }

        return $html;
    }

    /** Nacht-Review 12.12. (fertigung-b 28): the step by the word of its menu point and process bar («In Bau», «Fertig»). */
    private function orderStepLabel(string $step): string
    {
        return self::viewLabels()[self::stepTab($step)] ?? $step;
    }

    public function tab(): string
    {
        $slug = sanitize_key((string) ($_GET['module'] ?? ''));
        // The navigation may send an empty «tab»; then the menu point's slug names the view.
        $tab  = sanitize_key((string) ($_REQUEST['tab'] ?? '')) ?: (array_search($slug, self::VIEWS, true) ?: 'boxes');

        return in_array($tab, self::TABS, true) ? $tab : 'boxes';
    }

    private function inTab(BuildOrder $order, string $tab): bool
    {
        return match ($tab) {
            'done', 'order_done' => $order->step === 'order_done',
            'cancelled'          => $order->step === 'order_cancelled',
            'order_planned', 'order_staging', 'order_building', 'order_test', 'order_failed' => $order->step === $tab,
            'order_rework'       => $order->step === 'order_test' && $this->service->inRework($order->id),
            'all'                => true,
            default     => ! $order->isClosed(),
        };
    }

    /** A refusal (capability, nonce) as a message on the page instead of a bare error page (D-1254). */
    public function refuse(string $message): never
    {
        ListPage::fail($message, $this->url(['tab' => sanitize_key((string) ($_POST['tab'] ?? ''))]));
    }

    /** @param array<string, string|int> $args */
    /**
     * D-1601: «position:material[:place:quantity]» just taken in «Aus Bestand wählen», from the address the act returned to.
     *
     * @return array{0?: int, 1?: int, 2?: int, 3?: float}
     */
    private static function take(): array
    {
        $text = sanitize_text_field(wp_unslash((string) ($_GET['take'] ?? '')));

        return preg_match('/^(\d+):(\d+)(?::(\d+):([\d.]+))?$/', $text, $m) === 1 ? [(int) $m[1], (int) $m[2], (int) ($m[3] ?? 0), (float) ($m[4] ?? 0)] : [];
    }

    public function url(array $args): string
    {
        $view = (string) ($args['tab'] ?? '');

        if (isset(self::VIEWS[$view])) {
            $args['module'] = self::VIEWS[$view];
            unset($args['tab']);
        } elseif ($view === 'order_rework') {
            // Nacht-Review 12.12. (fertigung-a 6): «Nacharbeit» is a view of «In Test», so that menu point is marked, not «Projekte».
            $args['module'] = self::VIEWS['order_test'];
        }

        // The arguments win: a view names its own menu point's slug.
        return add_query_arg(array_filter($args + ['page' => 'taxmod-lager-modul', 'module' => self::SLUG], static fn ($v): bool => $v !== '' && $v !== 0), admin_url('admin.php'));
    }
}
