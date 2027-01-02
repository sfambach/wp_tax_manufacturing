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
use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\Core\Demand;
use TaxmodManufacturing\Core\Staging;
use TaxmodManufacturing\Core\Stopwatch;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\Core\Positions;
use TaxmodManufacturing\Core\ProjectLinks;
use TaxmodManufacturing\Core\LatestRevisions;
use TaxmodManufacturing\Core\ProjectOverview;
use TaxmodManufacturing\Core\RevisionPlans;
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
    /** The switch of the stock's «Neue Projektbox» dialog, followed by the project's id (wp_tax_stock StockPage::projectBoxDialog). */
    private const PROJECT_BOX_DIALOG = 'taxmod-stock-project-box-';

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
        // Stefan 28.12.2026: the heads of the menu's groups — «Fertigung» shows every order, «Endkontrolle» test and rework,
        // «Abgeschlossen» the three ends; the points below them show only their own state.
        'all'            => self::SLUG . '-alle',
        'final_check'    => self::SLUG . '-endkontrolle',
        'order_rework'   => self::SLUG . '-nacharbeit',
        'ended'          => self::SLUG . '-abgeschlossen',
    ];

    /** Stefan 28.12.2026: the menu's groups under «Entwicklung & Fertigung»; a group's head view opens when its name is clicked. */
    public const DEVELOPMENT = 'development';

    public const PRODUCTION = 'production';

    /** @return array<string, list<string>> view → the groups above its menu point */
    public static function menuPaths(): array
    {
        $development = __('Development', 'taxmod-manufacturing');
        $production  = __('Manufacturing', 'taxmod-manufacturing');
        $check       = [$production, __('Final check', 'taxmod-manufacturing')];
        $ended       = [$production, __('Completed', 'taxmod-manufacturing')];

        return [
            'boxes'          => [$development],
            'revisions'      => [$development],
            'all'            => [$production],
            'order_planned'  => [$production],
            'order_staging'  => [$production],
            'order_building' => [$production],
            'final_check'    => $check,
            'order_test'     => $check,
            'order_rework'   => $check,
            'ended'          => $ended,
            'order_done'     => $ended,
            'order_failed'   => $ended,
            'cancelled'      => $ended,
        ];
    }

    /** The views that open a group of the menu instead of standing in it. */
    public const HEADS = ['all', 'final_check', 'ended'];

    /** The view each status shows in when it is opened alone; {@see self::inTab()} says which orders a view holds. */
    public const GROUPS = ['final_check' => ['order_test', 'order_rework'], 'ended' => ['order_done', 'order_failed', 'cancelled']];

    /** @return array<string, string> view → its name, the same for the menu point and the arrow */
    public static function viewLabels(): array
    {
        return [
            // Stefan 26.11. «A»: «Projekte» replaces «Projektgebinde» — orders grow out of the project, not out of its box.
            'boxes'          => __('Projects', 'taxmod-manufacturing'),
            'revisions'      => __('Revisions', 'taxmod-manufacturing'),
            'order_planned'  => __('In planning', 'taxmod-manufacturing'),
            'order_staging'  => __('In staging', 'taxmod-manufacturing'),
            'order_building' => __('In build', 'taxmod-manufacturing'),
            'order_test'     => __('In test', 'taxmod-manufacturing'),
            // Prüftor 20.11. (3b): the orders with a board in «Nacharbeit» — no status of its own; since 28.12. a menu point under «Endkontrolle».
            'order_rework'   => __('Rework', 'taxmod-manufacturing'),
            'order_done'     => __('Done', 'taxmod-manufacturing'),
            'order_failed'   => __('Failed', 'taxmod-manufacturing'),
            'cancelled'      => __('Cancelled', 'taxmod-manufacturing'),
            'all'            => __('Manufacturing', 'taxmod-manufacturing'),
            'final_check'    => __('Final check', 'taxmod-manufacturing'),
            'ended'          => __('Completed', 'taxmod-manufacturing'),
        ];
    }

    /** Every view the list knows; «open», «done» and «all» stay for old links. */
    /** Stefan 01.01.2027: `alle_revisionen=1` in the address shows every revision of a plan, not only its newest. */
    public const ALL_REVISIONS = 'alle_revisionen';

    public const TABS = ['boxes', 'revisions', 'open', 'done', 'cancelled', 'all', 'final_check', 'ended', 'order_planned', 'order_staging', 'order_building', 'order_test', 'order_rework', 'order_done', 'order_failed'];

    public const ACTION = 'taxmod_manufacturing';

    /** Stefan 19.12.: the order's tab «Log» (Lager-Umbuchungen and Buchungen), named in the address as `ansicht`. */
    public const LEDGER_LOG = 'log';

    /** Stefan 26.12. «Ausschuss und Nachbestücken sollten eigene Tabs sein»: the tabs of both, beside «Log». */
    public const TAB_SCRAP = 'scrap';

    public const TAB_LATER = 'later';

    public const BULK_DELETE = 'taxmod_manufacturing_delete';

    public const BULK_REOPEN = 'taxmod_manufacturing_reopen';

    /** Stefan 21.11. 10:30 «zurück in Planung und vor in Bau, dass das klar ist»: the steps as bulk choices. */
    public const BULK_STAGING = 'taxmod_manufacturing_to_staging';

    public const BULK_BUILDING = 'taxmod_manufacturing_to_building';

    public const BULK_BACK = 'taxmod_manufacturing_back';
    /** Stefan 26.12.2026: an order back in planning keeps its reservations; this gives them all free, ticked orders at once. */
    public const BULK_RELEASE = 'taxmod_manufacturing_release_all';
    private const ICON_RELEASE = 'unlock';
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
    private const UNDOABLE = ['head', 'deleted', 'timer_started', 'timer_stopped', 'price_recalculated', 'price_still_incomplete', 'fitting_order'];

    public const STEPPING = [self::BULK_STAGING, self::BULK_BUILDING, self::BULK_BACK];

    /** @var list<string> the admin-post actions this page answers */
    /** D-1403: the pick list's choices of its one bulk selection. */
    public const BULK_PICK = StagingSection::PICK;

    public const BULK_RESERVE = StagingSection::RESERVE;

    /** D-1403: the fitting table's choices of its one bulk selection (his word 17.11. «keine kästchen am anfang für bulk operation»). */
    public const BULK_FIT_FULL = 'taxmod_manufacturing_fit_full';

    public const BULK_FIT_NONE = 'taxmod_manufacturing_fit_none';

    public const BULK_UNUSE = 'taxmod_manufacturing_unuse';
    /** Planning: per board the positions left out, as the ticks say — only so the head's 💾 sees the change (Stefan 28.12.2026). */
    public const LEFT_OUT = 'left_out';
    /**
     * Stefan 28.12.2026 (147524): the order's step forms (on, back, finish, delete …) replace the page; the modeller's save-state.js
     * asks «Speichern und weiter / Ohne Speichern weiter / Abbrechen» first when the head holds unsaved changes (F62, ControlMarkup::LEAVES).
     */
    public const LEAVES = 'data-taxmod-leaves';

    /** The mark of a step form, only where the modeller asks on it (Plugin::LEAVES_MODELLER); older ones go on as before. */
    private static function leaves(): string
    {
        return class_exists(\Taxmod\WordPress\Plugin::class) && version_compare(\Taxmod\WordPress\Plugin::VERSION, \TaxmodManufacturing\WordPress\Plugin::LEAVES_MODELLER, '>=') ? self::LEAVES : '';
    }

    public const BULK_USE = 'taxmod_manufacturing_use';

    /** D-1652: «Später bestücken» and its way back «Doch jetzt bestücken» (a refill: the finished boards' parts are booked). */
    public const BULK_LATER = 'taxmod_manufacturing_later';

    public const BULK_NOW = 'taxmod_manufacturing_now';

    public const FITTING = [self::BULK_FIT_FULL, self::BULK_FIT_NONE, self::BULK_UNUSE, self::BULK_USE, self::BULK_LATER, self::BULK_NOW];

    /** D-1615: scrap of positions in a dialog, and its Storno with the replacement from the head's «Gebucht». */
    public const BULK_SCRAP = 'taxmod_manufacturing_scrap_parts';

    public const CANCEL_SCRAP = 'taxmod_manufacturing_cancel_scrap';
    /** Stefan 19.12.: the Storno of one «Ablängen» from the order's log. */
    public const CANCEL_CUT = 'taxmod_manufacturing_cancel_cut';

    public const ACTIONS = [self::ACTION, self::BULK_DELETE, self::BULK_RELEASE, self::BULK_REOPEN, self::BULK_BACK_TEST, self::BULK_BACK_BUILD, self::BULK_FIT_FINISH, self::BULK_FINISH_ALL, ...self::STEPPING, StagingSection::PICK, StagingSection::RESERVE, StagingSection::CHANGE, StagingSection::RELEASE, StagingSection::REMEMBER, StagingSection::FORGET, StagingSection::WITHDRAW, ...self::FITTING, ...TestSection::ACTIONS, self::BULK_SCRAP, self::CANCEL_SCRAP, self::CANCEL_CUT, StagingSection::CANCEL_PICK, ...LaterSection::ACTIONS];

    public const NONCE = 'taxmod_manufacturing';

    /** Stage 2.0 item 62: the query key of the step-by-step fitting (its assembly); `schritt` is the step. */
    public const FIT_STEP = 'bestuecken';

    /** Stefan 19.12.: the log's kind of the Umbuchung «Gebinde leer räumen». */
    private const EMPTIED = 'emptied';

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

    /** Stefan 26.12.: what the tabs «Ausschuss» and «Nachbestücken» count, for the head's lines. */
    private int $scrapCount = 0;

    private int $laterCount = 0;

    private ?array $projects = null;

    /** @var array<int, array<int, string>>|null */
    private ?array $boards = null;
    /** @var array<string, string> Review F5: order:assembly → its category chooser, drawn once per page */
    private array $choosers = [];

    /** @var array<int, ?int> revision → its board material, as the list read them once (D-1616) */
    private array $materials = [];

    /** @var array<int, int> order → its reservation lines, read once for the list (CD-7) */
    private array $held = [];

    public function __construct(private readonly ManufacturingService $service = new ManufacturingService())
    {
    }

    public function render(): string
    {
        if (! class_exists(ListPage::class)) {
            return '<div class="notice notice-error"><p>' . esc_html__('The Taxonomy Modeller is too old: the shared list view is missing.', 'taxmod-manufacturing') . '</p></div>';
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
        $title = in_array($view, ['boxes', 'revisions', 'final_check', 'ended'], true) ? self::viewLabels()[$view] : __('Orders', 'taxmod-manufacturing');

        $content = $this->content();

        if ($this->opened !== null) {
            $record            = $this->opened;
            // Gesamttest 1.9.2: 132 warnings on Revisionen — an opened record without a summary has none to add to.
            $record['summary'] = $content . ($record['summary'] ?? '');

            return Screen::record(__('Manufacturing', 'taxmod-manufacturing'), $record, (string) TAXMOD_MANUFACTURING_VERSION, __('Logistics', 'taxmod-manufacturing'));
        }

        // D-1675: the process bar stands in the first card, under the head with the log line.
        // D-1675 (1), final drawing: «Logistik › Fertigung – …» — the module is the logistics menu, Fertigung its area.
        // Stefan 21.12. (G23): the page kind «list», not the old parts.
        return Screen::list(__('Manufacturing', 'taxmod-manufacturing') . ' – ' . $title, [['html' => $content]], $this->processBar, (string) TAXMOD_MANUFACTURING_VERSION, __('Logistics', 'taxmod-manufacturing'));
    }

    private function content(): string
    {
        // 2.0 item 6: what a bulk action left behind, each order with its reason, as the modeller's error log.
        $html = $this->notice() . BulkReport::take(function (int $id): array {
            $order = array_values(array_filter($this->service->orders(), static fn (BuildOrder $o): bool => $o->id === $id))[0] ?? null;

            return $order === null ? ['label' => '#' . $id, 'url' => ''] : ['label' => $order->label, 'url' => $this->orderUrl($order)];
        });

        $missing = $this->service->structure()->missing();

        if ($missing !== []) {
            return $html . '<div class="notice notice-warning"><p>' . esc_html__('The manufacturing model is not installed yet. Missing:', 'taxmod-manufacturing') . ' <code>' . esc_html(implode(', ', $missing)) . '</code></p></div>';
        }

        $asked = sanitize_key((string) ($_GET['tab'] ?? ''));

        if ($asked !== '' && ! in_array($asked, self::TABS, true)) {
            return $html . '<div class="notice notice-error"><p>' . esc_html__('This view does not exist.', 'taxmod-manufacturing')
                . ' ' . self::linkTo($this->url(['tab' => 'boxes']), __('To the projects', 'taxmod-manufacturing')) . '</p></div>';
        }

        // Stefan 01.12. «Projektverwaltung im Logistik-Modul»: a project and a revision open on the module's own page.
        $revision = $this->tab() === 'revisions' ? absint($_GET['revision'] ?? 0) : 0;
        $project  = $this->tab() === 'boxes' ? absint($_GET['projekt'] ?? 0) : 0;

        if ($revision > 0) {
            $board = $this->service->boardsOfRevisions([$revision])[$revision] ?? 0;

            if ($board > 0) {
                $this->opened = $this->pages()->revision($revision, $this->createFor($this->service->projectOfBoard($board), $revision));

                return $html;
            }

            return $html . '<div class="notice notice-error"><p>' . esc_html(sprintf(__('#%s is not a revision of a build plan.', 'taxmod-manufacturing'), $revision)) . '</p></div>' . $this->revisionList();
        }

        if ($this->tab() === 'revisions') {
            return $html . $this->revisionList();
        }

        if ($project > 0) {
            $this->projects ??= $this->service->projects();

            if (! isset($this->projects[$project])) {
                return $html . '<div class="notice notice-error"><p>' . esc_html(sprintf(__('#%s is not a project.', 'taxmod-manufacturing'), $project)) . '</p></div>';
            }

            try {
                $open = $this->openOf($project);
            } catch (ManufacturingError $error) {
                return $html . '<div class="notice notice-error"><p>' . esc_html($this->message($error)) . '</p></div>';
            }

            $this->opened = $this->pages()->project($project, $this->createFor($project), $this->revisionList($project), $this->ordersHtml($open));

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
        // Stefan 28.12.2026 «dass Projekte vorne wegfällt»: projects and revisions stand under «Entwicklung», the bar starts at «Planung».
        $steps = array_values(array_filter([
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
        $this->processBar = $tab === 'boxes' ? '' : StatusBar::process($steps, $tab, fn (string $slug): string => $this->url(['tab' => $slug]), $beside, ['all', __('All', 'taxmod-manufacturing'), count($orders)]);
        $html .= $this->chooseBoards();

        // Nacht-Review 12.12., A15: «Projekte» lists projects — the bar counts them («113 Projekte», not «4 Aufträge») and offers
        // no bulk action of the orders, which could reach none of its rows.
        if ($tab === 'boxes') {
            return $html . Bar::list(sprintf(_n('%d project', '%d projects', count($this->projects), 'taxmod-manufacturing'), count($this->projects)), '', '', false, $this->createAction())
                . $this->projectList($orders, $boxes);
        }

        $html .= Bar::bulk(self::FORM, self::NONCE, $this->bulkChoices($tab),
            sprintf(_n('%d order', '%d orders', count($shown), 'taxmod-manufacturing'), count($shown)), '<div class="alignleft actions taxmod-list-buttons">' . $this->createAction() . '</div>',
            // Live check 21.11. C3: the rows no longer open (Stefan 21.11. 10:32 «aufklappen weg»), so «Expand all» went with them (D-1183).
            false, match ($tab) { 'order_building' => $this->fitFinishBulk(), 'order_test', 'order_rework', 'final_check' => $this->finishAllBulk(), default => [] })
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
        // D-1616, Prüftor (CD-7): the board materials of every order in «Bau» on this page, read once for the «→ In Test» dialogs.
        $building        = array_filter($shown, static fn (BuildOrder $o): bool => $o->step === 'order_building' && ! $o->kit);
        $this->materials = $building === [] || ! $this->service->canReceive() ? [] : $this->service->existingMaterials(array_values(array_unique(array_merge([], ...array_map(static fn (BuildOrder $o): array => array_column($o->assemblies, 'revision'), $building)))));

        $this->held      = $this->service->reservationCounts($ids);

        foreach ($shown as $order) {
            $rows .= $this->row($order, $labels, $own[$order->id], Demand::of($order->assemblies, $own[$order->id], $order->count, $this->service->available($order, $reserved[$order->id] ?? [], $shares[$order->id] ?? [])));
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="10">' . esc_html__('No orders.', 'taxmod-manufacturing') . '</td></tr>';
        }

        // Stefan 30.11.: short values get narrow columns with a breaking head, the text columns the room (ListPage::FIT, Modeller ≥ the release that has it).
        $fit = defined(ListPage::class . '::FIT') ? ListPage::FIT : '';

        return $html . Table::list([
            [__('Order', 'taxmod-manufacturing')],
            [__('Project', 'taxmod-manufacturing')],
            [__('Pieces', 'taxmod-manufacturing'), $fit ?: '5em'],
            [__('Status', 'taxmod-manufacturing'), $fit ?: '8em'],
            [__('Fitted/Done', 'taxmod-manufacturing'), $fit ?: '9em'],
            [__('Container', 'taxmod-manufacturing')],
            ...($this->endTab() ? [] : [[__('Missing pos.', 'taxmod-manufacturing'), $fit ?: '8em']]),
            [__('Started', 'taxmod-manufacturing'), $fit ?: '8em'],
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
            return '<div class="notice notice-error"><p>' . esc_html__('This order does not exist.', 'taxmod-manufacturing')
                . ' ' . self::linkTo($list, __('To the list', 'taxmod-manufacturing')) . '</p></div>';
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
        // Stefan 28.12.2026 «wenn ich umschalte, müsste es auch unten umschalten … interaktiv»: a variant chosen in the head and not
        // saved yet is shown too — the positions below follow it.
        $order     = $order->step === 'order_planned' && isset($_GET['taxmod_chosen']) ? $order->withVariants(self::chosenVariants(), $this->service->revisionVariants()) : $order;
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
        // Stefan 26.12.2026 (D-1837, card «Behalten, Abgleich jetzt vor 1.0»): back in «Planung» the reservations stay and everything can be
        // changed; what no longer fits is given free when it is saved (D-1384: the box keeps its parts).
        // Nacht-Review 12.12. (Rückwege, D-1611): in «Test» with a piece tested (passed, in rework or scrapped) the way back to
        // «Bau» stays visible, greyed out with its reason — it was hidden or replaced by «← Übersicht», while the list's row offered it.
        $noBuild = self::refused('← ' . __('Back to build', 'taxmod-manufacturing'), __('Back to build only works while all pieces lie untested on «Test»: finished pieces first «← Back to test», pieces in rework first «Rework done …», scrapped ones first cancel.', 'taxmod-manufacturing'));
        $back = match (true) {
            // D-1433 D, architecture 18.11.: the finished boards go back onto «Test», untested; before the completion only the undo.
            $counts[Positions::DONE] > 0 && in_array($order->step, ['order_test', 'order_done'], true) => $this->dialogForm('back_test', $order, '← ' . __('Back to test', 'taxmod-manufacturing'), __('Back to test', 'taxmod-manufacturing'),
                // Nacht-Review 12.12., A7 (D-1701): a booking goes back by its own step or Storno, never by the change number.
                esc_html(sprintf(_n('%d finished piece goes back to «Test», untested. Forward again with «Passed» or «Finish →».', '%d finished pieces go back to «Test», untested. Forward again with «Passed» or «Finish →».', $counts[Positions::DONE], 'taxmod-manufacturing'), $counts[Positions::DONE])),
                tooltip: __('Finished pieces back to «Test», untested.', 'taxmod-manufacturing')) . ($order->step === 'order_test' ? ' ' . $noBuild : ''),
            // Stefan 30.11. 20:35 «von fertig nach Test, von Test nach Bau kann man zurückstellen … dann müssen die Bestände wieder da
            // sein»: while no board is tested, the completion is taken back — the parts into the box, the boards out of the stock.
            $order->step === 'order_test' && $counts[Positions::DONE] === 0 && $counts[Positions::REWORK] === 0 && $counts[Positions::TEST] > 0
                => $this->dialogForm('back_build', $order, '← ' . __('Back to build', 'taxmod-manufacturing'), __('Back to build', 'taxmod-manufacturing'),
                    esc_html(sprintf(_n('The completion is undone: %d piece leaves stock, the consumed parts come back into the container. Then complete again, with time and price.', 'The completion is undone: %d pieces leave stock, the consumed parts come back into the container. Then complete again, with time and price.', $counts[Positions::TEST], 'taxmod-manufacturing'), $counts[Positions::TEST])),
                    tooltip: __('Undo completion: pieces out of stock, parts back into the container.', 'taxmod-manufacturing')),
            $order->step === 'order_test'                          => $noBuild,
            // D-1611: a way back that cannot go now is refused with its reason, not hidden.
            $order->step === 'order_building' && $fitted          => self::refused('← ' . $name[$staging ? 'order_staging' : 'order_planned'], __('Back only works while nothing is fitted: first undo the fitting per position (mark positions → «Fitted to 0»).', 'taxmod-manufacturing')),
            // Nacht-Review 12.12. (fertigung-a 21): without a step back the page's own «← Aufträge» is the one way to the list.
            $previous === ''                                       => '',
            // Stefan 30.11. 20:04: «wenn der auf in Planung zurückklickt, dann soll irgendwie ein Hinweisdialog kommen»; since
            // 26.12.2026 it says the reservations stay; what lies in the box is named (D-1384).
            $previous === 'order_planned' && $order->step === 'order_staging' => $this->dialogForm('back', $order, '← ' . $name[$previous], sprintf(__('Back to «%s»', 'taxmod-manufacturing'), $name[$previous]),
                esc_html(self::backNote(count($held), count(array_filter($share, static fn (float $q): bool => $q > 0.0)))),
                tooltip: __('Back to planning; the reservations stay.', 'taxmod-manufacturing')),
            // Nacht-Review 12.12. (fertigung-b 23): out of «Bau» the page asks like the list's row does.
            default                                                => $this->dialogForm('back', $order, '← ' . $name[$previous], sprintf(__('Back to «%s»', 'taxmod-manufacturing'), $name[$previous]),
                esc_html__('The order goes one step back; reservations and container stay.', 'taxmod-manufacturing'), tooltip: sprintf(__('Back to «%s».', 'taxmod-manufacturing'), $name[$previous])),
        };

        $forward = match (true) {
            // Nacht-Review 12.12. (D-1683): the step forward stands in the page's bar, so it is no filled blue button.
            $order->step === 'order_planned' && $staging => ListPage::button($name['order_staging'] . ' →', '', false, 'do', 'staging', $form),
            in_array($order->step, ['order_planned', 'order_staging'], true) => $missing > 0 && $order->box !== null
                ? $this->dialogForm('building', $order, $name['order_building'] . ' →', __('Release to build despite missing parts', 'taxmod-manufacturing'),
                    esc_html(sprintf(_n('%d position is still missing. The order stays marked «Missing parts» until everything is there.', '%d positions are still missing. The order stays marked «Missing parts» until everything is there.', $missing, 'taxmod-manufacturing'), $missing))
                    . '</p><p><label>' . esc_html__('Reason', 'taxmod-manufacturing') . '<br>' . ListPage::field(InputKind::Line, 'reason', '', ['required' => true, 'size' => 40]) . '</label>', tooltip: __('Release to build although parts are still missing; with a reason.', 'taxmod-manufacturing'))
                : ListPage::button($name['order_building'] . ' →', '', false, 'do', 'building', $form),
            // D-1419: «Fertigung abschließen» for the fully fitted boards; once all are completed the order is in «Test».
            $order->step === 'order_building' && ! $order->isFinished() && $this->service->structure()->hasField('assembly_done') => $this->finishDialog($order, $labels),
            $order->step === 'order_building' && $order->isFinished() && ! $this->service->structure()->hasValue('order_test') => ListPage::button($name['order_done'] . ' →', '', false, 'do', 'done', $form),
            // D-1433 D: «Fertigstellen» passes every open board and moves it to «Wareneingang Produktion».
            $order->step === 'order_test' => $this->dialogForm('finish_all', $order, __('Finish', 'taxmod-manufacturing') . ' →', __('Finish all open pieces', 'taxmod-manufacturing'),
                esc_html(sprintf(_n('%d open piece counts as passed and goes to «Production goods in». Back via «← Back to test».', '%d open pieces count as passed and go to «Production goods in». Back via «← Back to test».', $counts[Positions::TEST] + $counts[Positions::REWORK], 'taxmod-manufacturing'), $counts[Positions::TEST] + $counts[Positions::REWORK])),
                tooltip: __('All open pieces count as passed and go into production goods in.', 'taxmod-manufacturing'),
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
            $actions[] = $this->clearLink($order->box, __('Empty the container', 'taxmod-manufacturing'));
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
            $actions[] = $this->dialogForm('reopen', $order, __('Resume', 'taxmod-manufacturing'), __('Resume', 'taxmod-manufacturing'),
                esc_html__('The order comes back, with the state of its pieces.', 'taxmod-manufacturing'), tooltip: __('Bring back a cancelled or failed order, with the state of its pieces.', 'taxmod-manufacturing'));
        }

        // Stefan 05.12.2026: «Löschen» instead of «Abbrechen» — only out of «Planung» or «Bereitstellung» (or an old «Abgebrochen»);
        // in «Bau», «Test» and «Nacharbeit» it stays greyed out with the way back as its reason (D-1611).
        // Stefan 26.12.2026: back in planning the order keeps its reservations; they hold stock, so they can all be given free here.
        if ($order->step === 'order_planned' && $held !== []) {
            $actions[] = $this->releaseDialog($order, count($held), '');
        }

        if (in_array($order->step, ManufacturingService::DELETABLE, true)) {
            $actions[] = $this->deleteDialog($order, '', true);
        } elseif (! $order->isClosed()) {
            $actions[] = self::refused(__('Delete', 'taxmod-manufacturing'), $this->deleteRefusal());
        }

        $sections = [];
        // His word 2026-11-15: taking parts out belongs to «Bereitstellung», not to «Angelegt» (without that stage in the model it stays at «Angelegt»).
        // Stefan 13.12. «Wenn ich was umändern müsste, … zum Schritt zurückführen»: in «Bau» no staging any more — changes go
        // back through «← In Bereitstellung» (D-1611); where the parts lie shows the fitting's column «Lagerort».
        $picking  = $order->step === 'order_staging' || ($order->step === 'order_planned' && ! $staging);
        $stagingSection = $picking ? new StagingSection($this->service, self::NONCE, self::ACTION, $this->tab()) : null;
        $picks    = $stagingSection?->render($order, $demand, $plain, $share, $held, $labels, $this->boxTakers($orders, $order), self::take()) ?? '';
        // Prüftor 28.12. (87247 SW1/SW2): a row with a stand-in ready does not count as missing in the head; it is named apart.
        [$missingHead, $possible] = Staging::missingSplit($demand, $stagingSection?->standInPossible() ?? []);

        // Live 20.12. (Auftrag 138338, «Planung überspringen»): in «Bereitstellung» without a box the list stayed away without a word.
        if ($picks === '' && $order->step === 'order_staging' && $order->box === null) {
            $picks = '<p class="taxmod-mf-status taxmod-mf-status-info">' . esc_html__('No container is assigned to the order: first choose a container in the header and save it (💾) — then the parts to stage show here.', 'taxmod-manufacturing') . '</p>';
        }

        if ($picks !== '') {
            $sections[] = ['title' => __('Stage material', 'taxmod-manufacturing'), 'html' => $picks, 'open' => ! $started, 'slug' => 'stage'];
        }

        // Stefan 26.12.2026: back in planning the order keeps its reservations; before a change the page names them and says
        // that what no longer fits is released when saving — nothing goes silently.
        if ($order->step === 'order_planned' && $held !== []) {
            $sections[] = ['title' => __('Kept reservations', 'taxmod-manufacturing'), 'html' => $this->keptReservations($held), 'open' => true, 'slug' => 'kept'];
        }

        // His word 2026-11-15: at «Angelegt» only the build options are chosen; everything else happens from «Bereitstellung» on.
        [$options, $count] = $order->step === 'order_planned' ? $this->optionsForm($order, $labels, $demand, $plain) : ['', 0];

        // Stefan 20.11. 19:51, Prüftor: «Positionen (n)» as the section's title, one bar under it; no heading per plan.
        if ($order->step === 'order_planned') {
            // D-1551: the positions follow the plans chosen in the head, fetched anew on `taxmod:chosen`, saved by its 💾.
            $sections[] = ['title' => sprintf(__('Positions (%d)', 'taxmod-manufacturing'), $count), 'html' => '<div id="taxmod-mf-positions-' . esc_attr((string) $order->id)
                . '" data-taxmod-follows="' . esc_attr(implode(' ', self::planNames(count($this->chosenPlans($order)) + 1)) . ' ' . implode(' ', array_map(static fn (Assembly $a): string => 'variant[' . $a->id . ']', $order->assemblies))) . '" form="' . esc_attr(self::headFormId($order)) . '">' . $options . '</div>'];
        } elseif ($options !== '') {
            $sections[] = ['title' => sprintf(__('Positions (%d)', 'taxmod-manufacturing'), $count), 'html' => $options, 'slug' => 'options'];
        }

        // N19a (2.0, provisional): in planning the whole parts list against the stock, information only.
        $glance = $order->step === 'order_planned' ? $this->availabilityAtGlance($order, $labels, $demand) : '';

        if ($glance !== '') {
            $sections[] = ['title' => __('Availability (information)', 'taxmod-manufacturing'), 'html' => $glance, 'open' => false, 'slug' => 'availability'];
        }

        $leftOut = $order->isClosed() || $order->step === 'order_planned' ? '' : $this->leftOut($order, $labels, $demand);

        if ($leftOut !== '') {
            $sections[] = ['title' => __('Not selected for the build', 'taxmod-manufacturing'), 'html' => $leftOut, 'open' => ! $started, 'slug' => 'left-out'];
        }

        // D-1428: a kit is packed, not fitted; Stefan 08.12.: its completeness check is the test.
        if ($started && ! $order->kit) {
            $fitting = '';

            foreach ($order->assemblies as $assembly) {
                $fitting .= $this->assemblyForm($order, $assembly, $labels, $lists[$assembly->revision] ?? [], $demand[$assembly->id] ?? [], $where);
            }

            // Stage 2.0 item 62 (provisional): one position at a time, large, for the phone at the bench.
            $stepping = absint($_GET[self::FIT_STEP] ?? 0);
            $assembly = $stepping > 0 && $order->step === 'order_building' && ! $order->isClosed() ? $order->assembly($stepping) : null;

            if ($assembly !== null) {
                $sections[] = ['title' => __('Fitting step by step', 'taxmod-manufacturing'), 'html' => $this->fitStep($order, $assembly, $labels, $lists[$assembly->revision] ?? [], $demand[$assembly->id] ?? [], $where), 'open' => true, 'slug' => 'fit-step'];
            }

            $sections[] = ['title' => __('Fitting', 'taxmod-manufacturing'), 'html' => $fitting, 'open' => $order->step === 'order_building' && $assembly === null, 'slug' => 'fitting'];
        }

        // D-1419, D-1433: the boards with their statuses from the first completion on; a kit's too, for its labels.
        if (in_array($order->step, ['order_building', 'order_test', 'order_done', 'order_failed'], true) && $order->doneBoards() > 0) {
            $sections[] = ['title' => __('Positions', 'taxmod-manufacturing'), 'html' => $this->testSection()->render($order, $labels, $lots, $counts), 'open' => $order->step !== 'order_building', 'slug' => 'pieces'];
        }

        // Stefan 30.11. 20:31 «es sollte hier ersichtlich sein»: what the stock booked for the order; D-1611: what «Ins Gebinde
        // umbuchen» brought into the box. Read once — the head takes the scraps, the tabs below the rest (Stefan 19.12.).
        // Stefan 19.12.: from «Bereitstellung» on — a cut is booked there.
        $showBookings = in_array($order->step, ['order_staging', 'order_building', 'order_test', 'order_done', 'order_failed', 'order_cancelled'], true);
        $showPicks    = in_array($order->step, ['order_staging', 'order_building', 'order_test', 'order_done', 'order_failed', 'order_cancelled'], true) && has_filter(ManufacturingService::CANCEL_TRANSFER_FILTER);
        $bookings     = $showBookings ? $this->service->bookingsOf($order->id) : [];
        $transfers    = $showPicks ? $this->service->picksOf($order->id) : [];
        // Stefan 26.12.: «Ausschuss» and «Nachbestücken» are positions — each in a tab of its own, the head only counts them.
        $scraps = array_values(array_filter($bookings, static fn (array $b): bool => $b['kind'] === 'scrap'));

        if ($scraps !== []) {
            [$html, $this->scrapCount] = $this->scrapTab($order, $scraps);
            $sections[] = ['title' => sprintf(__('Scrap (%d)', 'taxmod-manufacturing'), $this->scrapCount), 'html' => $html, 'open' => false, 'slug' => self::TAB_SCRAP];
        }

        [$html, $this->laterCount] = (new LaterSection($this->service, self::NONCE, $this->tab()))->tab($order, $this->service->partsLists(array_column($order->assemblies, 'revision')), $labels);

        if ($html !== '') {
            $sections[] = ['title' => sprintf(__('Later fitting (%d)', 'taxmod-manufacturing'), $this->laterCount), 'html' => $html, 'open' => false, 'slug' => self::TAB_LATER];
        }

        $sections     = $order->step === 'order_planned' ? $sections : $this->ledgerTabs($order, $sections, $transfers, $bookings, $showPicks, $showBookings);

        // Stefan 20.11. 20:39 «oben wieder Fertigung, Aufträge und da kommt dann der Name hin»: D-1665/D-1675 the modeller's
        // record page — head «Auftrag – Name», «← Aufträge» first in the bar, then the step back, the actions and the step forward.
        $this->opened = [
            'kind'      => __('Order', 'taxmod-manufacturing'),
            'name'      => $order->label,
            'back'      => $list,
            'backLabel' => __('Orders', 'taxmod-manufacturing'),
            // Stefan 2026-12-18: the head every record page has — the order's main data; it has no pictures of its own, so its
            // revisions' and then its project's stand in (his choice: the pictures of what it refers to).
            'head'      => [
                'record'   => $order->id,
                'facts'    => [
                    ...$this->stepFact($order, $name, $counts),
                    [__('Count', 'taxmod-manufacturing'), esc_html((string) $order->count)],
                    ...($order->due === null || $order->due === '' ? [] : [[__('Desired date', 'taxmod-manufacturing'), esc_html(ListPage::date($order->due) ?: $order->due)]]),
                ],
                'pictures' => [...array_values(array_unique(array_map(static fn (Assembly $a): int => $a->revision, $order->assemblies))), $order->project],
            ],
            // Stefan 28.12.2026 (147524): a status step with the head's changes unsaved asks first (F62 of the modeller).
            'summary'   => '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '" ' . self::leaves() . '>' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
                . $this->hidden(['action' => self::ACTION, 'order' => (string) $order->id, 'tab' => $this->tab(), 'view' => 'detail', 'ansicht' => sanitize_key((string) ($_GET['ansicht'] ?? ''))]) . '</form>',
            // «Nacharbeit» lights when every open board waits for it; with boards still in test «In Test» does.
            'status'    => StatusBar::status($steps, self::shownStep($order, $counts)),
            'bar'       => Bar::buttons([$back, $actions, $forward === '' ? '' : '<span class="taxmod-record-forward">' . $forward . '</span>']),
            'details'   => $this->headForm($order, $labels, $missingHead, $demand, $possible),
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
        $left   = '';
        $count  = 0;

        foreach ($order->assemblies as $assembly) {
            $all   = $demand[$assembly->id] ?? [];

            // D-1598, Stefan 28.12.2026: the variant is chosen in the head (headForm()); the list shows only its positions.
            $rows  = array_filter($all, static fn (array $row): bool => $row['position'] > 0);
            $lines = array_column($plain[$assembly->revision] ?? [], null, 'id');
            // D-1178/D-1398, Stefan 20.11. 19:44 («80 Stück»): a piece cut from a strip says its poles and its designator, and
            // what is missing says «Pins» — the strip's own name alone read as whole strips.
            $miss  = static fn (array $row, int $piece): string => $row['missing'] <= 0.0 ? '' : ($piece > 0
                ? sprintf(__('missing %s pins', 'taxmod-manufacturing'), ListPage::number($row['missing'], 2))
                : sprintf(__('missing %s', 'taxmod-manufacturing'), ListPage::number($row['missing'], 2)));
            $a     = (string) $assembly->id;

            // His word 2026-11-15 «die platine wird auch nicht aufgelistet»: the bare board heads the list; it is always built.
            if (isset($all[0]) && $all[0]['position'] === 0) {
                $list .= '<tr><th scope="row" class="check-column"><span class="dashicons dashicons-yes" role="img" aria-label="' . esc_attr__('is always built', 'taxmod-manufacturing') . '"></span></th><td>' . esc_html(sprintf(__('Build plan: %s', 'taxmod-manufacturing'), $boards[$assembly->revision] ?? '#' . $assembly->revision))
                    . '</td><td>' . esc_html($miss($all[0], 0)) . '</td><td></td></tr>';
                $count++;
            }

            foreach ($rows as $row) {
                $line  = $lines[$row['position']] ?? [];
                $piece = (int) ($line['piece'] ?? 0);
                $ref   = trim((string) ($line['ref'] ?? ''));
                $name  = ($labels[$row['thing']] ?? '#' . $row['thing'])
                    . (max($piece, (int) ($line['cut'] ?? 0)) > 0 ? ' · ' . sprintf(__('%d-pin', 'taxmod-manufacturing'), max($piece, (int) ($line['cut'] ?? 0))) : '')
                    . ($ref !== '' ? ' (' . $ref . ')' : '');
                $list .= '<tr><th scope="row" class="check-column">' . ListPage::field(InputKind::Tick, 'build[' . $a . '][]', (string) $row['position'], ['checked' => (string) (! $row['unused']) === '1', 'form' => $formId])
                    . '<input type="hidden" name="optional[' . esc_attr($a) . '][]" form="' . esc_attr($formId) . '" value="' . esc_attr((string) $row['position']) . '"></th>'
                    . '<td>' . esc_html($name) . '</td><td>' . esc_html($row['unused'] ? '' : $miss($row, $piece)) . '</td><td></td></tr>';
                $count++;
            }

            // Stefan 28.12.2026 (Auftrag 147524, «ich kann gar nicht speichern»): the ticks stand in the check column, which the
            // modeller's save state takes for a bulk selection (F60) — unticking woke no 💾 and the choice was lost. This field
            // outside the column holds the positions left out; manufacturing.js writes it and announces the change, so the 💾 wakes
            // and leaving asks. The server reads the ticks themselves ({@see OrderActions::saveOptions()}), not this field.
            $left .= '<input type="hidden" name="' . esc_attr(self::LEFT_OUT . '[' . $a . ']') . '" form="' . esc_attr($formId) . '" value="'
                . esc_attr(implode(',', array_map(static fn (array $row): string => (string) $row['position'], array_filter($rows, static fn (array $row): bool => $row['unused'])))) . '" data-taxmod-mf-left-out="' . esc_attr($a) . '">';
        }

        // Architecture 16.11.: «Alle auswählen / abwählen» is the tick in the table head, not two buttons. One bar above the
        // table (D-1500), into which the list head puts grouping, filter and search.
        return [Bar::list(sprintf(_n('%d position', '%d positions', $count, 'taxmod-manufacturing'), $count)) . Table::list([[__('Position', 'taxmod-manufacturing')], [__('Missing', 'taxmod-manufacturing')]], $list) . $left, $count];
    }

    /**
     * The positions left out at «Angelegt», each with «wieder hinzufügen» while nothing of its board is used yet.
     *
     * @param array<int, string> $labels
     * @param array<int, list<array{position: int, thing: int, unused: bool}>> $demand
     */
    /**
     * N19a (2.0, provisional — chosen by the coordinator after the recommendation, 23.12.): while planning, per material what the
     * order still needs, what lies free in the stock outside its box, what is ordered for it and what is short then. Nothing is
     * reserved and nothing counts as missing here (Stefan 21.11. 10:34); substitutes are offered in «Bereitstellung».
     *
     * @param array<int, string> $labels
     * @param array<int, list<array<string, mixed>>> $demand
     */
    private function availabilityAtGlance(BuildOrder $order, array $labels, array $demand): string
    {
        $things = array_values(array_unique(array_map('intval', array_merge([], ...array_map(static fn (array $rows): array => array_column($rows, 'thing'), array_values($demand))))));

        if ($things === []) {
            return '';
        }

        $free = array_map(static fn (array $at): float => array_sum($at), $this->service->placesOf($things, (int) $order->box));
        $rows = \TaxmodManufacturing\Core\Availability::rows($demand, $free, array_map(static fn (array $stages): float => $stages['ordered'], $this->service->supplyOf($order->id)));

        if ($rows === []) {
            return '';
        }

        $labels += $this->service->labelsOf(array_values(array_diff(array_column($rows, 'thing'), array_keys($labels))));
        $html    = '';
        $short   = 0;

        foreach ($rows as $row) {
            $short += $row['short'] > 0.0 ? 1 : 0;
            $html  .= '<tr><th scope="row" class="check-column"></th><td>' . $this->part($row['thing'], $labels, $order) . '</td>'
                . '<td class="taxmod-right">' . esc_html(ListPage::number($row['needed'])) . '</td>'
                . '<td class="taxmod-right">' . esc_html(ListPage::number($row['free'])) . '</td>'
                . '<td class="taxmod-right">' . esc_html(ListPage::number($row['ordered'])) . '</td>'
                . '<td class="taxmod-right">' . ($row['short'] > 0.0 ? '<span class="taxmod-warning">' . esc_html(ListPage::number($row['short'])) . '</span>' : '—') . '</td></tr>';
        }

        return '<p class="description">' . esc_html__('Information only: nothing is reserved here. What is missing counts from «Staging» on, substitutes are offered there.', 'taxmod-manufacturing') . '</p>'
            /* translators: %d: materials short */
            . Bar::list(sprintf(_n('%d material short', '%d materials short', $short, 'taxmod-manufacturing'), $short))
            . Table::list([[__('Material', 'taxmod-manufacturing')], [__('Still needed', 'taxmod-manufacturing'), '7em'], [__('Free in stock', 'taxmod-manufacturing'), '7em'],
                [__('Ordered', 'taxmod-manufacturing'), '7em'], [__('Short', 'taxmod-manufacturing'), '6em']], $html);
    }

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
                    ? ListPage::iconButton('undo', __('add again', 'taxmod-manufacturing'), disabled: $this->message(ManufacturingError::readdAfterUse($assembly->id)))
                    : ListPage::iconButton('undo', __('add again', 'taxmod-manufacturing'), '', 'readd', $assembly->id . ':' . $row['position'], 'taxmod-mf-step-' . $order->id)) . '</li>';
            }
        }

        return $items === '' ? '' : '<ul>' . $items . '</ul>';
    }

    /**
     * D-1615, D-1611, Stefan 26.12. (tab «Ausschuss»): the order's scraps as a table — date, material, pieces, reason,
     * replacement, status — each with «Stornieren», ticked ones together. The form stands in the tab, beside no other.
     *
     * @param list<array{deal: int, date: string, lines: array<int, float>, reason: string, cancelled: bool, replacements: list<array{deal: int, lines: array<int, float>, cancelled: bool}>}> $scraps
     * @return array{0: string, 1: int} the tab, and how many scraps it counts
     */
    private function scrapTab(BuildOrder $order, array $scraps): array
    {
        $form   = 'taxmod-mf-scrapcancel-' . $order->id;
        $things = $this->service->labelsOf(array_values(array_unique(array_merge([], ...array_map(static fn (array $b): array => array_keys($b['lines']), $scraps)))));
        // D-1693: the row's Storno asks the right to cancel, the ticks and «Ausgewählte stornieren» also the right to change many.
        $can    = $this->service->canCancelScrap() && current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL);
        $many   = \TaxmodManufacturing\WordPress\ManufacturingRights::mayCancelMany();
        $open   = 0;
        $rows   = [];

        foreach ($scraps as $scrap) {
            $replaced = array_sum(array_map(static fn (array $r): float => $r['cancelled'] ? 0.0 : array_sum($r['lines']), $scrap['replacements']));
            $live     = $can && ! $scrap['cancelled'];
            $open    += $live ? 1 : 0;
            $first    = true;

            foreach ($scrap['lines'] as $thing => $quantity) {
                // Nacht-Review 12.12. (fertigung-b 14): each material opens its stock.
                $part   = $this->part((int) $thing, $things, $order);
                $rows[] = [
                    $first && $live && $many ? ListPage::field(InputKind::Tick, 'scrap_deal[]', (string) $scrap['deal'], ['form' => $form, 'label' => __('Select', 'taxmod-manufacturing')]) : '',
                    $first ? self::day($scrap['date']) : '',
                    $scrap['cancelled'] ? '<del>' . $part . '</del>' : $part,
                    esc_html(ListPage::number(abs((float) $quantity))),
                    $first ? esc_html($scrap['reason']) : '',
                    $first && $replaced > 0.0 ? esc_html(ListPage::number($replaced)) : '',
                    $first ? self::bookedState($scrap['cancelled']) : '',
                    $first && $live ? ListPage::iconButton(ListPage::ICON_UNDO, __('Cancel: scrap back into the container, replacement back to its place', 'taxmod-manufacturing'), '', 'action', self::CANCEL_SCRAP, $form, '', add_query_arg('row', (string) $scrap['deal'], admin_url('admin-post.php')),
                        attributes: self::asks(__('Cancel the scrap? The scrap comes back into the container, the replacement back to its place.', 'taxmod-manufacturing'))) : '',
                ];
                $first  = false;
            }
        }

        $bulk = $open > 1 && $many ? '<div class="taxmod-mf-ledger-bar">' . ListPage::button(__('Cancel selected', 'taxmod-manufacturing'), '', false, 'action', self::CANCEL_SCRAP, $form, ['title' => __('Cancel the ticked scrap entries with their replacements in one step.', 'taxmod-manufacturing')], icon: 'undo') . '</div>' : '';

        return [($open === 0 ? '' : '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
                . $this->hidden(['order' => (string) $order->id, 'tab' => $this->tab(), 'ansicht' => self::TAB_SCRAP]) . '</form>')
            . '<p class="description">' . esc_html__('«Cancel» books the scrap back into the container and the replacement back to its place, in one step.', 'taxmod-manufacturing') . '</p>'
            . $bulk
            . Table::plain([[__('Select all', 'taxmod-manufacturing')], [__('Date', 'taxmod-manufacturing')], [__('Material', 'taxmod-manufacturing')], [__('Count', 'taxmod-manufacturing'), GridMarkup::NUMBER], [__('Reason', 'taxmod-manufacturing')], [__('Replacement', 'taxmod-manufacturing'), GridMarkup::NUMBER], [__('Status', 'taxmod-manufacturing')], [__('Functions', 'taxmod-manufacturing')]],
                $rows, '', 'taxmod-mf-ledger' . ($open > 0 && $many ? ' taxmod-mf-ticks' : '')),
            count($scraps)];
    }

    /**
     * Stefan 19.12. «alles Buchungen … einen Reiter … Log», «warum unterschiedliche Tabellen»: one table of what moved for the order,
     * by date — the transfers into the container (D-1611, each with its Storno, ticked ones together, D-1693) and the stock's
     * bookings, each Vorgang on its own (E47: a cut shows − and +). One row per
     * material; «−» left the container, «+» came in. A Vorgang a Storno took back stays, struck through (D-1701). The ticks and
     * buttons belong to a form of their own (forms do not nest).
     *
     * @param list<array{deal: int, date: string, lines: array<int, float>, cancelled: bool}> $picks
     * @param list<array<string, mixed>>                                                      $bookings
     */
    private function logTable(BuildOrder $order, array $picks, array $bookings): string
    {
        $form    = 'taxmod-mf-pickcancel-' . $order->id;
        $things  = $this->service->labelsOf(array_values(array_unique(array_merge([], ...array_map(static fn (array $b): array => array_keys($b['lines']), [...$picks, ...$bookings])))));
        // 2.0 R5 (B14): each quantity of the log with its material's unit, read once with the names.
        $units   = $this->service->unitsOf(array_map('intval', array_keys($things)));
        $can     = current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL);
        $many    = \TaxmodManufacturing\WordPress\ManufacturingRights::mayCancelMany();
        $words   = [
            'transfer'                                   => __('Transferred', 'taxmod-manufacturing'),
            self::EMPTIED                                => __('Container emptied', 'taxmod-manufacturing'),
            \TaxmodManufacturing\Core\Booked::CONSUMED => __('Consumption', 'taxmod-manufacturing'),
            \TaxmodManufacturing\Core\Booked::RETURNED => __('Back into the container', 'taxmod-manufacturing'),
            \TaxmodManufacturing\Core\Booked::RECEIVED => __('Goods in', 'taxmod-manufacturing'),
            \TaxmodManufacturing\Core\Booked::REMOVED  => __('Pieces taken back', 'taxmod-manufacturing'),
            \TaxmodManufacturing\Core\Booked::CUT      => __('Cut to length', 'taxmod-manufacturing'),
        ];
        $loose   = in_array($order->step, ['order_planned', 'order_staging', 'order_building'], true);
        $entries = [];

        $emptied = ManufacturingService::emptiedTitle($order->label);

        foreach ($picks as $pick) {
            // Stefan 19.12.: «Gebinde leer räumen» is an Umbuchung too — named as such, and its Storno (back into the container)
            // stays open after the order ended, when the emptying happens.
            $out       = ($pick['title'] ?? '') === $emptied;
            // Earth-e2e 19.12.: emptying takes the parts out of the container — «−», like any other Abgang from it.
            $entries[] = ['date' => $pick['date'], 'kind' => $out ? self::EMPTIED : 'transfer', 'lines' => array_map(static fn (float $q): float => $out ? -abs($q) : abs($q), $pick['lines']), 'cancelled' => $pick['cancelled'],
                'deal' => $can && ($loose || $out) && ! $pick['cancelled'] ? $pick['deal'] : 0];
        }

        // Stefan 19.12. «warum werden die anderen Buchungen anders behandelt»: every booking as its own Vorgang, like the
        // transfers — no netting per day any more (replaces D-1608's view); a pair −9/+9 reads as Verbrauch and Zurück ins Gebinde.
        foreach ($bookings as $b) {
            if (! in_array($b['kind'], ['consumption', 'receipt'], true)) {
                continue;
            }

            $lines = array_filter(array_map('floatval', $b['lines']), static fn (float $q): bool => abs($q) >= 1e-9);
            $signs = array_map(static fn (float $q): int => $q <=> 0.0, $lines);
            $kind  = match (true) {
                $b['kind'] === 'consumption' && in_array(-1, $signs, true) && in_array(1, $signs, true) => \TaxmodManufacturing\Core\Booked::CUT,
                $b['kind'] === 'consumption' => array_sum($lines) < 0 ? \TaxmodManufacturing\Core\Booked::CONSUMED : \TaxmodManufacturing\Core\Booked::RETURNED,
                default                      => array_sum($lines) > 0 ? \TaxmodManufacturing\Core\Booked::RECEIVED : \TaxmodManufacturing\Core\Booked::REMOVED,
            };

            if ($lines !== []) {
                $entries[] = ['date' => $b['date'], 'kind' => $kind, 'lines' => $lines, 'cancelled' => (bool) $b['cancelled'], 'deal' => 0, 'booking' => (int) $b['deal']];
            }
        }

        // By day; within a day the transfers first — they come before the cut and the consumption they feed.
        usort($entries, static fn (array $x, array $y): int => [$x['date'], $x['kind'] !== 'transfer'] <=> [$y['date'], $y['kind'] !== 'transfer']);
        $open = count(array_filter($entries, static fn (array $e): bool => $e['deal'] > 0));
        // Stefan 19.12. 23:37: a cut goes back whole; what the step does not allow stays grey with its way back.
        // Stefan 19.12. 23:39: what lies in the container is not built in before «Test» — a transfer or a cut goes back in
        // «Bereitstellung» and «Bau» (the fitting's row then shows the part missing, «Bestand hinzufügen» assigns another); from
        // «Test» on it is built in and only the step back changes it.
        $cutHere = $loose && $can && has_filter(ManufacturingService::CANCEL_LOSS_FILTER);
        $formOn  = $open > 0 || ($cutHere && array_filter($entries, static fn (array $e): bool => $e['kind'] === \TaxmodManufacturing\Core\Booked::CUT && ! $e['cancelled']) !== []);
        $rows = [];

        foreach ($entries as $e) {
            $first = true;

            foreach ($e['lines'] as $thing => $quantity) {
                // Nacht-Review 12.12. (fertigung-b 14): each material opens its stock.
                $part   = $this->part((int) $thing, $things, $order);
                $rows[] = [
                    $first && $e['deal'] > 0 && $many ? ListPage::field(InputKind::Tick, 'pick_deal[]', (string) $e['deal'], ['form' => $form, 'label' => __('Select', 'taxmod-manufacturing')]) : '',
                    $first ? self::day($e['date']) : '',
                    $first ? '<strong>' . esc_html($words[$e['kind']]) . '</strong>' : '',
                    $e['cancelled'] ? '<del>' . $part . '</del>' : $part,
                    '<span class="taxmod-mf-signed ' . ($quantity < 0 ? 'is-out' : 'is-in') . '">' . esc_html(($quantity < 0 ? '−' : '+') . ListPage::number(abs((float) $quantity)))
                        . (($units[(int) $thing] ?? '') === '' ? '' : ' <span class="taxmod-quantity-unit">' . esc_html($units[(int) $thing]) . '</span>') . '</span>',
                    $first ? self::bookedState($e['cancelled']) : '',
                    $first ? $this->logUndo($e, $form, $cutHere, $order->step) : '',
                ];
                $first  = false;
            }
        }

        $bulk = $open > 1 && $many ? '<div class="taxmod-mf-ledger-bar">' . ListPage::button(__('Cancel selected', 'taxmod-manufacturing'), '', false, 'action', StagingSection::CANCEL_PICK, $form, ['title' => __('Cancel the ticked transfers in one step.', 'taxmod-manufacturing')], icon: 'undo') . '</div>' : '';

        return (! $formOn ? '' : '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
                . $this->hidden(['order' => (string) $order->id, 'tab' => $this->tab(), 'ansicht' => self::LEDGER_LOG]) . '</form>')
            . '<p class="description">' . esc_html__('What moved for the order, each Vorgang on its own: «−» left the container, «+» came in. «Cancel» takes a Vorgang back whole; what the order\'s step does not allow is grey and names the way back.', 'taxmod-manufacturing') . '</p>'
            . $bulk
            . Table::plain([[__('Select all', 'taxmod-manufacturing')], [__('Date', 'taxmod-manufacturing')], [__('Kind', 'taxmod-manufacturing')], [__('Material', 'taxmod-manufacturing')], [__('Quantity', 'taxmod-manufacturing'), GridMarkup::NUMBER], [__('Status', 'taxmod-manufacturing')], [__('Functions', 'taxmod-manufacturing')]],
                $rows, __('Nothing booked yet.', 'taxmod-manufacturing'), 'taxmod-mf-ledger' . ($open > 0 && $many ? ' taxmod-mf-ticks' : ''));
    }

    /**
     * D-1611 for a row of the log (Stefan 19.12. 23:37): the Storno where the step allows it, else greyed with the way back — the
     * user decides, nothing goes back two steps by itself.
     *
     * @param array{kind: string, cancelled: bool, deal: int, booking?: int} $entry
     */
    private function logUndo(array $entry, string $form, bool $cutHere, string $step): string
    {
        if ($entry['cancelled']) {
            return '';
        }

        if ($entry['kind'] === 'transfer' && $entry['deal'] === 0) {
            return in_array($step, ['order_planned', 'order_staging', 'order_building'], true) ? '' : ListPage::iconButton(ListPage::ICON_UNDO, __('Cancel booking', 'taxmod-manufacturing'), disabled: self::builtInWayBack($step));
        }

        if ($entry['kind'] === self::EMPTIED) {
            return $entry['deal'] > 0 ? ListPage::iconButton(ListPage::ICON_UNDO, __('Cancel: parts back into the container', 'taxmod-manufacturing'), '', 'action', StagingSection::CANCEL_PICK, $form, '', add_query_arg('row', (string) $entry['deal'], admin_url('admin-post.php')),
                attributes: self::asks(__('Cancel emptying the container? The parts go back into the container.', 'taxmod-manufacturing'))) : '';
        }

        if ($entry['kind'] === 'transfer') {
            return $entry['deal'] > 0 ? ListPage::iconButton(ListPage::ICON_UNDO, __('Cancel: parts back to their place', 'taxmod-manufacturing'), '', 'action', StagingSection::CANCEL_PICK, $form, '', add_query_arg('row', (string) $entry['deal'], admin_url('admin-post.php')),
                attributes: self::asks(__('Cancel the transfer? The parts go back to their place.', 'taxmod-manufacturing'))) : '';
        }

        $label = __('Cancel booking', 'taxmod-manufacturing');

        if ($entry['kind'] === \TaxmodManufacturing\Core\Booked::CUT) {
            // Loose, but no right to cancel (or no Storno at the stock): no button, as for a transfer.
            if (! $cutHere && in_array($step, ['order_planned', 'order_staging', 'order_building'], true)) {
                return '';
            }

            return $cutHere
                ? ListPage::iconButton(ListPage::ICON_UNDO, __('Cancel the cut: strip back to its place, pieces out of the container', 'taxmod-manufacturing'), '', 'action', self::CANCEL_CUT, $form, '', add_query_arg('row', (string) ($entry['booking'] ?? 0), admin_url('admin-post.php')),
                    attributes: self::asks(__('Cancel the cut? The strip comes back to its place, the pieces and rests leave the container, and the order\'s reservations of these lengths are released. Refused if a piece is no longer there.', 'taxmod-manufacturing')))
                : ListPage::iconButton(ListPage::ICON_UNDO, $label, disabled: self::builtInWayBack($step));
        }

        // A consumption or receipt of the completion belongs to the step that booked it; its way back is the step back.
        return ListPage::iconButton(ListPage::ICON_UNDO, $label, disabled: self::bookingWayBack($step));
    }

    /** From «Test» on the parts are built in: a transfer or cut changes only after the steps back to «Bau». */
    private static function builtInWayBack(string $step): string
    {
        return match ($step) {
            'order_test', 'order_rework' => __('Built in: first «← Back to build», then cancel.', 'taxmod-manufacturing'),
            'order_done', 'order_failed' => __('Built in: first «← Back to test», then «← Back to build», then cancel.', 'taxmod-manufacturing'),
            default                      => __('First «Resume» the order, then go back step by step.', 'taxmod-manufacturing'),
        };
    }

    /** The way back of the completion's bookings, from where the order stands. */
    private static function bookingWayBack(string $step): string
    {
        return match ($step) {
            'order_test', 'order_rework'  => __('Taken back with the step: «← Back to build» takes consumption and goods in back together.', 'taxmod-manufacturing'),
            'order_done', 'order_failed'  => __('Taken back with the steps: first «← Back to test», then «← Back to build».', 'taxmod-manufacturing'),
            'order_cancelled'             => __('First «Resume» the order, then go back step by step.', 'taxmod-manufacturing'),
            default                       => __('Taken back with the step that booked it: complete pieces go back with «← Back to test» and «← Back to build».', 'taxmod-manufacturing'),
        };
    }

    /** A stored day as the site writes it (Nacht-Review 12.12., fertigung-a 20). */
    private static function day(string $date): string
    {
        $shown = ListPage::dateCell($date);

        return esc_html($shown !== '' ? wp_strip_all_tags($shown) : $date);
    }

    private static function bookedState(bool $cancelled): string
    {
        return $cancelled
            ? '<span class="taxmod-mf-status taxmod-mf-status-info">' . esc_html__('cancelled', 'taxmod-manufacturing') . '</span>'
            : '<span class="taxmod-mf-status taxmod-mf-status-ok">' . esc_html__('booked', 'taxmod-manufacturing') . '</span>';
    }

    /**
     * Stefan 19.12. «drei schöne Tabs in Verbindung unten mit der Liste … standardmäßig bei allen Schritten»: the order's lists
     * as tabs of one card — the step's own lists (Bereitstellung, Bestückung, Positionen …), then «Log», the one table of
     * transfers and bookings. The open tab is the step's work list unless the address names another (`ansicht`).
     *
     * All panels are drawn, the closed ones hidden: the fitting's fields belong to the head's 💾 ({@see OrderActions::saveFittings()}
     * reads «unused» from them), so a panel left out would send its positions as used. Switching is the page script's; each tab
     * is also a link to its own address.
     *
     * @param list<array{title: string, html: string, open?: bool, slug?: string}> $sections
     * @return list<array{title: string, html: string, open?: bool}>
     */
    private function ledgerTabs(BuildOrder $order, array $sections, array $picks, array $bookings, bool $showPicks, bool $showBookings): array
    {
        $tabs = array_map(static fn (array $s): array => [$s['slug'] ?? sanitize_title($s['title']), $s['title'], $s['html']], $sections);

        // Stefan 19.12. «alles Buchungen … einen Reiter … Log»: transfers and bookings in one table.
        $log = $showPicks || $showBookings ? $this->logTable($order, $picks, $bookings) : '';

        if ($log !== '') {
            $tabs[] = [self::LEDGER_LOG, __('Log', 'taxmod-manufacturing'), $log];
        }

        if (count($tabs) < 2) {
            return $sections;
        }

        $slugs  = array_column($tabs, 0);
        $asked  = sanitize_key((string) ($_GET['ansicht'] ?? ''));
        $work   = match ($order->step) {
            'order_staging'  => 'stage',
            'order_building' => 'fitting',
            'order_test', 'order_rework', 'order_done', 'order_failed' => in_array('pieces', $slugs, true) ? 'pieces' : 'fitting',
            default          => '',
        };
        // Zwischenlauf 5: «Step by step» and each «Fitted, next» open on the step's own tab — it stood hidden behind «Bestückung».
        // The address of a step carries no other view (a tab link drops the step), so the step wins over a view kept in the form.
        $asked  = absint($_GET[self::FIT_STEP] ?? 0) > 0 && in_array('fit-step', $slugs, true) ? 'fit-step' : $asked;
        $active = in_array($asked, $slugs, true) ? $asked : (in_array($work, $slugs, true) ? $work : $slugs[0]);
        $here   = $this->url(['auftrag' => $order->id, 'tab' => $this->tab()]);
        $panels = '';

        foreach ($tabs as [$slug, , $html]) {
            $panels .= '<div class="taxmod-record-panel" data-taxmod-mf-panel="' . esc_attr($slug) . '"' . ($slug === $active ? '' : ' hidden') . '>' . $html . '</div>';
        }

        // D-1675 (3) T1: the modeller's record tabs; the page script shows a panel on click, each tab stays a link of its own.
        return [['title' => '', 'html' => '<div class="taxmod-record-tabbed taxmod-mf-tabbed" data-taxmod-mf-tabs>'
            . Screen::recordViews(array_map(static fn (array $t): array => [$t[0], $t[1]], $tabs), $active, static fn (string $slug): string => add_query_arg('ansicht', $slug, $here))
            . $panels . '</div>']];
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

    /** «Nacharbeit» lights when every open board waits for it; with boards still in test «In Test» does. */
    private static function shownStep(BuildOrder $order, array $counts): string
    {
        return $order->step === 'order_test' && ($counts[Positions::TEST] ?? 0) === 0 && ($counts[Positions::REWORK] ?? 0) > 0 ? 'order_rework' : $order->step;
    }

    /**
     * R9 2.0 (Earth 26.12., order 144826): the head's «Status» is the step the page shows, derived from the pieces (Positions::derive),
     * in place of the stored head field — a finished order said «In Bau». Older modellers draw the stored field; then nothing is added.
     *
     * @param array<string, string> $name step → its word
     * @param array<string, int>    $counts
     * @return list<array{0: string, 1: string, 2: int}>
     */
    private function stepFact(BuildOrder $order, array $name, array $counts): array
    {
        $s = $this->service->structure();

        if (version_compare(\Taxmod\WordPress\Plugin::VERSION, \TaxmodManufacturing\WordPress\Plugin::HEAD_FACT_MODELLER, '<') || ! $s->hasField('order_status')) {
            return [];
        }

        $step = self::shownStep($order, $counts);
        $word = $name[$step] ?? ($step === 'order_cancelled' ? ($name['cancelled'] ?? '') : '');

        return $word === '' ? [] : [[__('Status', 'taxmod-manufacturing'), esc_html($word), $s->field('order_status')]];
    }

    /**
     * D-1376: the order's fields through the form renderer. Count and the board's revision change while it is «Angelegt»
     * (one revision per order for now), the box while it is open; the rest is shown.
     *
     * @param array<int, string> $labels
     * @param array<int, list<array{boards: int, position: int, unused: bool}>> $demand assembly → rows, from Demand::of
     */
    private function headForm(BuildOrder $order, array $labels, int $missing, array $demand = [], int $possible = 0): string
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
        // Live 20.12. (Auftrag 138338): an order that skipped planning without a box chooses it in «Bereitstellung» — nothing rests on it yet.
        $boxOpen  = $planned || ($order->step === 'order_staging' && $order->box === null);

        // Stefan 21.11. 10:34 «Baupläne hinzufügen, entfernen»: while planned each plan is a standard chooser (D-1488) of the
        // project's revisions, its ✕ drops it, the empty one below adds one; the 💾 of the head saves them (Prüftor 21.11.).
        if ($planned) {
            $tree         = $this->service->planTree($order->project);
            $chosen       = $this->chosenPlans($order);
            // Each chooser has a name of its own: under one shared `revisions[]` their radios were one group, so the empty chooser
            // below unchecked the plan above and the 💾 sent no plan at all (Stefan 01.12. «Kein Bauplan gewählt»).
            // Stefan 26.12.2026: one revision per order — no empty chooser to add a second plan; an old order with several keeps
            // its choosers until it comes down to one.
            $plans        = $chosen === [] ? [null] : $chosen;
            $names        = self::planNames(count($plans));
            // Gesamttest 2.0 (26.12.): the chooser's dialog and search are named by the field, not by the tree's first group.
            $label        = __('Revision', 'taxmod-manufacturing');
            // Stefan 02.01.2027: a chosen revision stands as its link with the bin; the bin brings the chooser back (RecordPick::field href).
            $linkedPick   = self::linkedPick();
            $boardControl = implode('', array_map(static fn (string $name, ?int $rev): string => '<div class="taxmod-mf-plan">' . ($linkedPick ? RecordPick::field($name, $tree, $rev, '', true, $label, $rev === null ? '' : ProjectPages::revisionUrl($rev)) : RecordPick::field($name, $tree, $rev, '', true, $label)) . '</div>', $names, $plans));
        } else {
            // Nacht-Review 12.12. (fertigung-b 14): each plan opens its revision.
            $boardControl = '<strong>' . implode(', ', array_map(static fn (Assembly $a): string => self::linkTo(ProjectPages::revisionUrl($a->revision), $board($a->revision)), $order->assemblies)) . '</strong>';
        }

        $boxes = [0 => __('— no container —', 'taxmod-manufacturing')];

        foreach ($this->service->boxesOf($order->project) as $box => $label) {
            $boxes[$box] = $label;
        }

        // Stefan 20.12. (Auftrag 138338): «Ich kann das Gebinde in der Planung nicht zuweisen» — the project had no box. While the
        // box may be chosen, «+» right behind the choice opens the stock's «Neue Projektbox» (F49, as on the project page; Stefan
        // 20.12. «ein Plus-Button hinter Gebinde zum Anlegen»); it comes back to this order. The dialog's form follows the head form
        // (a form may not stand in another); the «+» is a label of its switch, so it opens it from inside the head.
        $boxForm = $boxOpen ? (string) apply_filters('taxmod_stock_project_box_dialog', '', ['project' => $order->project,
            'name' => $labels[$order->project] ?? '', 'origin' => $this->orderUrl($order), 'context' => 'order:' . $order->id]) : '';
        // Design-Nachtcheck 21.12. (G22/D-1661): the second opener of the stock's dialog is the modeller's building block.
        $boxNew  = $boxForm === '' ? '' : ' ' . ListPage::dialogOpener(self::PROJECT_BOX_DIALOG . $order->project, __('New project box', 'taxmod-manufacturing'), ListPage::ICON_NEW);

        $statuses = $this->service->revisionStatuses(array_column($order->assemblies, 'revision'));
        $rows     = [
            // Stefan 06.12. «mir fehlt der Absprungpunkt zum Beitrag … und auch zu GitHub»: the project opens its page (same area,
            // same tab), its posts and links follow (another site or area: a new tab, D-1682).
            // Stefan 26.12.2026: the order builds a revision — it leads; the project follows from it and is shown below.
            ['label' => _n('Revision', 'Revisions', count($order->assemblies), 'taxmod-manufacturing'), 'control' => $boardControl,
                // D-1463: the revision's status as its first order says it, read here, kept nowhere.
                'hint' => implode(' · ', array_map(static fn (int $rev, array $status): string => sprintf(__('Status of revision %1$s: %2$s', 'taxmod-manufacturing'), $named[$rev] ?? '#' . $rev, $status['label']),
                    array_keys($statuses), $statuses))],
            ...$this->variantRows($order, $id),
            ['label' => __('Project', 'taxmod-manufacturing'), 'control' => '<strong>' . self::linkTo(ProjectPages::projectUrl($order->project), $labels[$order->project] ?? '#' . $order->project) . '</strong>'],
            ...self::jumpRows($this->service->projectLinks([$order->project])[$order->project] ?? []),
            ...($this->service->canKit() ? [['label' => __('Kind', 'taxmod-manufacturing'), 'control' => $text($order->kit ? __('Kit', 'taxmod-manufacturing') : __('Fit', 'taxmod-manufacturing'))]] : []),
            // Stefan 24.12.: schematic and assembly plan of the revision, each in a new window.
            ...$this->planRows($order, $named),
            ['label' => __('Pieces', 'taxmod-manufacturing'), 'for' => $fixed ? '' : $id . '-count', 'control' => $fixed
                ? $text((string) $order->count)
                : ListPage::field(InputKind::Number, 'count', (string) $order->count, ['id' => $id . '-count', 'min' => max([1, ...array_map(static fn ($a): int => $a->done, $order->assemblies)]), 'step' => 1]),
                'hint' => $planned || $locked ? '' : __('Change only in planning: «← In planning» lifts all reservations.', 'taxmod-manufacturing')],
            ['label' => __('Container', 'taxmod-manufacturing'), 'for' => $boxOpen ? $id . '-box' : '', 'control' => ! $boxOpen
                ? ($order->box === null ? $text(ManufacturingService::buildsWithoutBox() ? __('none — parts are reserved in the stock and used up where they lie', 'taxmod-manufacturing') : '—') : '<strong>' . $this->placeLink($order->box, $this->service->labelsOf([$order->box])[$order->box] ?? '#' . $order->box) . '</strong>')
                : $this->boxChosen($order, $boxes, $id, $boxNew),
                'hint' => $boxOpen
                    ? ($boxForm !== '' && count($boxes) === 1 ? __('The project has no container yet: create one with «+».', 'taxmod-manufacturing')
                        : __('Whatever lies in the container and below counts as present. You create project containers in the stock.', 'taxmod-manufacturing'))
                    : ($locked ? '' : __('Change only in planning: «← In planning» lifts all reservations.', 'taxmod-manufacturing'))],
            // N19c with N10 (2.0, provisional): where the order is worked on — a place with the function «Arbeitsplatz».
            ...$this->workplaceRow($order, $id),
            // Stefan 21.11. 10:34: what is missing matters from «Bereitstellung» on, not while planning.
            ...($planned || $order->isClosed() ? [] : [['label' => __('Missing pos.', 'taxmod-manufacturing'), 'control' => $text($order->box === null ? '—' : (string) $missing)
                // Prüftor 28.12.: the rows a stand-in could fill stand beside the count, not in it.
                . ($order->box === null || $possible === 0 ? '' : ' <span class="taxmod-mf-status taxmod-mf-status-maybe">' . esc_html(sprintf(_n('%d with replacement possible', '%d with replacement possible', $possible, 'taxmod-manufacturing'), $possible)) . '</span>')]]),
        ];

        // Stefan 19.12.: what the stock booked and what was transferred stand in the tab «Log»; Stefan 26.12.: scrap and later
        // fitting in tabs of their own too — the head keeps one counting line each, a link to its tab.
        foreach ([[self::TAB_SCRAP, __('Scrap', 'taxmod-manufacturing'), $this->scrapCount], [self::TAB_LATER, __('Later fitting', 'taxmod-manufacturing'), $this->laterCount]] as [$slug, $label, $count]) {
            if ($count > 0) {
                $rows[] = ['label' => $label, 'control' => '<a href="' . esc_url($this->url(['auftrag' => $order->id, 'tab' => $this->tab(), 'ansicht' => $slug])) . '">'
                    . esc_html(sprintf(_n('%d position', '%d positions', $count, 'taxmod-manufacturing'), $count)) . '</a>'];
            }
        }

        if ($this->service->structure()->hasField('order_due')) {
            // Stefan 20.12.: the desired date is given at «Neuer Auftrag» and changed in «Planung» only, later it stands.
            $rows[] = ['label' => __('Desired date', 'taxmod-manufacturing'), 'for' => $planned ? $id . '-due' : '', 'control' => ! $planned
                ? $text($day($order->due))
                : ListPage::field(InputKind::Moment, 'due', (string) $order->due, ['id' => $id . '-due', 'note' => 'date']),
                'hint' => $planned ? __('Optional. Plans nothing, only stands on the order.', 'taxmod-manufacturing') : ''];
        }

        $rows = [...$rows,
            ['label' => __('Started', 'taxmod-manufacturing'), 'control' => $text($day($order->started))],
            ['label' => __('Done on', 'taxmod-manufacturing'), 'control' => $text($day($order->finished))],
        ];

        // D-1629 (Stefan 01.12. 14:57 «Bauzeit, Testzeit … Gesamtzeit»): the block «Zeiten» of the modeller, one row per kind.
        // Stefan 2026-12-18: one row per process step, also after the order ended (then only to read).
        $entries = $this->service->timeEntries() !== null;

        if ($entries) {
            $rows[] = ['label' => __('Times', 'taxmod-manufacturing'), 'control' => \Taxmod\WordPress\TimeLogRest::block($order->id),
                'hint' => __('Each process step has its row; the time runs in the step the order stands in and goes on in the next one. ▶ starts and ⏸ stops it, a time can also be added by hand (1:30:00, 90 min), with an optional info. Completing or «Passed» carries it over to the pieces.', 'taxmod-manufacturing')];
        }

        // D-1612 (Stefan 01.12. «als Feld des Kopfes»): the recorded time, typed or counted by its stopwatch, while it may run.
        $watch = ! $entries && in_array($order->step, Stopwatch::STEPS, true) ? $this->service->headStopwatch() : null;

        if ($watch !== null) {
            $state  = $this->service->stopwatchOf($order->id);
            $rows[] = ['label' => __('Recorded time', 'taxmod-manufacturing'), 'for' => $id . '-worked', 'control' => ListPage::duration('worked', $state['seconds'], $watch['units'], [
                'since' => $state['since'], 'name' => OrderActions::STOPWATCH, 'start' => 'start', 'stop' => 'stop', 'now' => ManufacturingService::now(), 'record' => $order->id, 'field' => $watch['field'],
            ], ['id' => $id . '-worked']),
                'hint' => __('Enter by hand (1:30:00, 90 min, 1,5 h) or start with ▶ and stop with ⏸; ▶ and ⏸ also save the header. Spread over the pieces on completion.', 'taxmod-manufacturing')];
        }

        // D-1625, Stefan 01.12. 12:47 «ein weiteres Feld und das ist dann offen bei Test»: the test time with its stopwatch.
        $testWatch = ! $entries && $order->step === 'order_test' ? $this->service->testStopwatch() : null;

        if ($testWatch !== null) {
            $state  = $this->service->testStopwatchOf($order->id);
            $rows[] = ['label' => __('Test time', 'taxmod-manufacturing'), 'for' => $id . '-test-worked', 'control' => ListPage::duration('test_worked', $state['seconds'], $testWatch['units'], [
                'since' => $state['since'], 'name' => OrderActions::STOPWATCH, 'start' => 'test_start', 'stop' => 'test_stop', 'now' => ManufacturingService::now(), 'record' => $order->id, 'field' => $testWatch['field'],
            ], ['id' => $id . '-test-worked']),
                'hint' => __('Time for test and rework: enter by hand (1:30:00) or start with ▶ and stop with ⏸; ▶ and ⏸ also save the header. «Passed» takes it over; after the last open piece it is set to 0.', 'taxmod-manufacturing')];
        }

        if ($order->shortageReason !== '') {
            $rows[] = ['label' => __('Reason for missing parts', 'taxmod-manufacturing'), 'control' => $text($order->shortageReason)];
        }

        // D-1419 and his report 17.11. «button chaos»: the fitting is saved with the master data, by this one 💾; per board its
        // count «Fertig» (shown, not entered), its note and the reason for scrap stand here.
        foreach (in_array($order->step, ['order_building', 'order_test', 'order_done'], true) ? $order->assemblies : [] as $assembly) {
            $a     = (string) $assembly->id;
            $name  = count($order->assemblies) > 1 ? ' · ' . ($named[$assembly->revision] ?? '#' . $assembly->revision) : '';
            $rows[] = $order->kit
                ? ['label' => __('Done', 'taxmod-manufacturing') . $name, 'control' => $text(sprintf(__('%1$d of %2$d kits completed', 'taxmod-manufacturing'), $assembly->done, $order->count)),
                    'hint' => __('Packed kits are completed by «Complete kits» above: book consumption of board and parts, kits into stock.', 'taxmod-manufacturing')]
                : ['label' => __('Done', 'taxmod-manufacturing') . $name, 'control' => $text(sprintf(__('%1$d fully fitted · %2$d of %3$d completed', 'taxmod-manufacturing'), Demand::boardsFitted($demand[$assembly->id] ?? []), $assembly->done, $order->count)),
                    'hint' => __('Fully fitted pieces are completed by «Complete manufacturing» above: book consumption, pieces untested to «Test».', 'taxmod-manufacturing')];

            // His question 18.11. «was ist Hinweis, Grund Ausschuss»: the note belongs to the fitting, so only to «In Fertigung»;
            // scrap is a function of each position since D-1615.
            if ($order->step !== 'order_building') {
                continue;
            }

            $category = $order->step === 'order_building' ? $this->categoryChooser($order, $assembly) : '';

            if ($category !== '') {
                $rows[] = ['label' => __('Material category', 'taxmod-manufacturing') . $name, 'control' => $category,
                    'hint' => __('Where the finished piece is created in the catalogue. 💾 creates the material there, without stock.', 'taxmod-manufacturing')];
            } elseif (($made = $this->madeIn($order, $assembly)) !== '') {
                $rows[] = ['label' => __('Material category', 'taxmod-manufacturing') . $name, 'control' => $made];
            }

            if ($this->service->structure()->hasField('assembly_note')) {
                $rows[] = ['label' => __('Note', 'taxmod-manufacturing') . $name, 'for' => $id . '-note-' . $a, 'control' => ListPage::field(InputKind::Line, 'note[' . $a . ']', $assembly->note, ['id' => $id . '-note-' . $a, 'size' => 40])];
            }

        }

        // Stefan 26.12.2026 (card «… mit Dialog»): in planning an order holding reservations asks before its 💾 — what the save no
        // longer fits is released (Storno) and named afterwards; the shared confirm dialog (D-804), no `window.confirm`.
        $kept    = $planned ? count($this->service->reservationRows($order->id)) : 0;
        $confirm = $kept === 0 ? '' : ListPage::confirm(sprintf(_n('This order keeps %d reservation. If this save changes pieces, variant, options, revision or build plan, the reservations that no longer fit are released (Storno, not undone with the change) and named afterwards. Save?', 'This order keeps %d reservations. If this save changes pieces, variant, options, revision or build plan, the reservations that no longer fit are released (Storno, not undone with the change) and named afterwards. Save?', $kept, 'taxmod-manufacturing'), $kept));

        return '<form method="post" id="' . esc_attr(self::headFormId($order)) . '" action="' . esc_url(admin_url('admin-post.php')) . '"' . $confirm . '>' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . $this->hidden(['action' => self::ACTION, 'do' => 'head', 'order' => (string) $order->id, 'tab' => $this->tab(), 'ansicht' => sanitize_key((string) ($_GET['ansicht'] ?? ''))])
            . ListPage::form($rows)
            . '</form>' . ($boxForm === '' ? '' : '<div class="taxmod-mf-box-new">' . $boxForm . '</div>');
    }

    /**
     * D-1598, Stefan 28.12.2026 («gehört eigentlich in den Kopf … ändern nur in der Planung, im Bau nur angezeigt»): one row
     * «Variante» per board whose revision names variants — a choice while planning, which the positions below follow at once
     * and the 💾 saves; afterwards the variant built, to read.
     *
     * @return list<array{label: string, control: string, for?: string, hint?: string}>
     */
    private function variantRows(BuildOrder $order, string $id): array
    {
        $named = $this->service->revisionVariants();
        $own   = array_values(array_filter($order->assemblies, static fn (Assembly $a): bool => ($named[$a->revision]['variants'] ?? []) !== []));

        if ($own === []) {
            return [];
        }

        $names  = $this->service->variantNames(array_merge(...array_map(static fn (Assembly $a): array => $named[$a->revision]['variants'], $own)));
        $planned = $order->step === 'order_planned';
        $rows   = [];

        foreach ($own as $assembly) {
            $label = count($own) > 1 ? sprintf(__('Variant (%s)', 'taxmod-manufacturing'), $this->service->labelsOf([$assembly->revision])[$assembly->revision] ?? '#' . $assembly->revision) : __('Variant', 'taxmod-manufacturing');

            if (! $planned) {
                $rows[] = ['label' => $label, 'control' => '<strong>' . esc_html($names[$assembly->variant] ?? '—') . '</strong>'];

                continue;
            }

            $choices = [];

            foreach ($named[$assembly->revision]['variants'] as $variant) {
                $choices[(string) $variant] = $names[$variant] ?? '#' . $variant;
            }

            $rows[] = ['label' => $label, 'control' => ListPage::field(InputKind::Choice, 'variant[' . $assembly->id . ']', (string) $assembly->variant, ['choices' => $choices, 'form' => self::headFormId($order), 'id' => $id . '-variant-' . $assembly->id]),
                'hint' => __('The positions below follow the choice at once; 💾 saves it. Changed in planning only.', 'taxmod-manufacturing')];
        }

        return $rows;
    }

    /**
     * The variants chosen in the head and not saved yet (assembly → variant), as `taxmod_chosen` sends them.
     *
     * @return array<int, int>
     */
    private static function chosenVariants(): array
    {
        $sent = json_decode(wp_unslash((string) ($_GET['taxmod_chosen'] ?? '')), true);
        $out  = [];

        foreach (is_array($sent) ? $sent : [] as $key => $value) {
            if (preg_match('/^variant\[(-?\d+)\]$/', (string) $key, $m) === 1 && is_scalar($value)) {
                $out[(int) $m[1]] = absint($value);
            }
        }

        return $out;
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
     * by its caption, folded behind their count (Stefan 31.12.). Empty when the project names none.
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
            $rows[] = ['label' => _n('Post', 'Posts', count($posts), 'taxmod-manufacturing'), 'control' => implode('<br>', array_map(static fn (array $l): string => self::linkTo($l['url'], $l['label'])
                . ($l['post'] > 0 && current_user_can('edit_post', $l['post'])
                    ? ' ' . self::iconTo(admin_url('post.php?post=' . $l['post'] . '&action=edit'), 'edit', sprintf(__('Edit post: %s', 'taxmod-manufacturing'), $l['label']))
                    : ''), $posts))];
        }

        if ($other !== []) {
            // Stefan 31.12.2026 (Auftrag 87247, 13 Links): the links take the head's room on every stage — folded, opened on a click.
            // They come with the posts in one read, so opening draws them at once; asking the server again would only cost a trip.
            $rows[] = ['label' => __('Links', 'taxmod-manufacturing'), 'control' => '<details class="taxmod-mf-links"><summary>'
                . esc_html(sprintf(_n('%d link', '%d links', count($other), 'taxmod-manufacturing'), count($other))) . '</summary>'
                . implode('<br>', array_map(static fn (array $l): string => self::linkTo($l['url'], $l['label']), $other)) . '</details>'];
        }

        return $rows;
    }

    /**
     * Stefan 24.12. «Schaltplan an jeder Revision, damit man ihn bei der Fertigung in neuem Fenster anzeigen kann», dazu der
     * Bestückungsplan: one row «Pläne», per revision its links; nothing while no revision has one.
     *
     * @param array<int, string> $named revision → name
     * @return list<array{label: string, control: string}>
     */
    private function planRows(BuildOrder $order, array $named): array
    {
        $revisions = array_values(array_unique(array_column($order->assemblies, 'revision')));
        $plans     = $this->service->revisionPlans($revisions);

        if ($plans === []) {
            return [];
        }

        $word  = static fn (string $kind): string => match ($kind) {
            RevisionPlans::SCHEMATIC => __('Schematic', 'taxmod-manufacturing'),
            RevisionPlans::GERBER    => __('Gerber', 'taxmod-manufacturing'),
            default                  => __('Assembly plan', 'taxmod-manufacturing'),
        };
        $lines = [];

        foreach ($revisions as $revision) {
            $links = array_map(static fn (array $p): string => self::windowLink($p['url'], $word($p['kind'])), $plans[$revision] ?? []);
            $links === [] || $lines[] = (count($revisions) > 1 ? esc_html($named[$revision] ?? '#' . $revision) . ': ' : '') . implode(' · ', $links);
        }

        return [['label' => __('Plans', 'taxmod-manufacturing'), 'control' => implode('<br>', $lines)]];
    }

    /**
     * A plan's link: the renderer's own (D-1680). A file of the media library or a foreign site is no Taxmod area, so
     * Link::to opens it in a new tab with its ↗ (Design-Nachtcheck 25.12., G26: no target of our own).
     */
    private static function windowLink(string $url, string $label): string
    {
        return \Taxmod\WordPress\Admin\Link::to($url, $label);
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

    /**
     * Stage 2.0 item 61 (provisional, coordinator 23.12.): the container is chosen from every storage place in the stock's tree,
     * the project's boxes first — they are normal containers on the shelf (Stefan's card 23.12. 09:35). Without the stock's
     * chooser the project's boxes as before.
     *
     * @param array<int, string> $boxes 0 → «no container», then the project's boxes
     */
    private function boxChooser(BuildOrder $order, array $boxes, string $id, ?int $chosen = null): string
    {
        $chosen ??= (int) $order->box;
        $tree     = (string) apply_filters('taxmod_stock_place_picker', '', ['name' => 'box', 'chosen' => $chosen, 'preferred' => array_values(array_filter(array_keys($boxes))),
            'title' => __('Container', 'taxmod-manufacturing')]);

        return $tree !== '' ? $tree : SelectMarkup::of('box', $boxes, (string) $chosen, false, '', ['id' => $id . '-box']);
    }

    /**
     * Stefan 02.01.2027 «auge an gebinde zum hinspringen fehlt» and «Für Ausgewählte, die werden als Link gezeigt, dann kann man es löschen
     * oder hinspringen. Und wenn noch nichts da ist, dann haben wir die Box zur Auswahl und ein Plus»: a chosen box stands as its link with
     * the bin; the bin shows the chooser with its «+» (RecordPick::linkedOr). An older modeller keeps the chooser ({@see self::linkedPick()}).
     */
    /**
     * Stefan 02.01.2027 (screenshot «Anlegen: Fertigungsauftrag» with «#94225»): the project's newest revision was preselected although the
     * dialog offers only released ones — the chooser found no word for it and showed its number. Preselected is the newest revision only
     * when it is offered; otherwise the newest offered one of the same tree, if it holds a single plan; otherwise nothing.
     *
     * @param list<array{depth: int, name: string, records: array<int, string>}> $tree
     */
    public static function offeredRevision(array $tree, int $newest): ?int
    {
        $plans = array_values(array_filter($tree, static fn (array $row): bool => ($row['records'] ?? []) !== []));

        foreach ($plans as $row) {
            if (isset($row['records'][$newest])) {
                return $newest;
            }
        }

        return count($plans) === 1 ? max(array_map('intval', array_keys($plans[0]['records']))) : null;
    }

    /** D-1422: the modeller with the linked choice (wp-taxonomy-modeler#1170); an older one keeps the chooser as it was. */
    private static function linkedPick(): bool
    {
        return class_exists(\Taxmod\WordPress\Plugin::class) && version_compare(\Taxmod\WordPress\Plugin::VERSION, \TaxmodManufacturing\WordPress\Plugin::MIN_MODELLER_LINKED_PICK, '>=');
    }

    private function boxChosen(BuildOrder $order, array $boxes, string $id, string $boxNew): string
    {
        $url = $order->box === null ? null : $this->service->placeUrl($order->box);

        if ($url === null || ! self::linkedPick()) {
            return $this->boxChooser($order, $boxes, $id) . $boxNew;
        }

        return RecordPick::linkedOr($this->boxChooser($order, $boxes, $id, 0) . $boxNew, 'box', $order->box,
            $boxes[$order->box] ?? ($this->service->labelsOf([$order->box])[$order->box] ?? ''), $url);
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
        return in_array($this->tab(), ['done', 'ended', 'order_done', 'order_failed', 'cancelled'], true);
    }

    /**
     * @param array<int, string> $labels
     * @param array<int, list<array{id: int, thing: int, count: float, fitting: string, ref: string}>> $lists
     * @param array<int, list<array{position: int, thing: int, needed: float, present: float, missing: float, optional: bool, unused: bool}>> $demand
     */
    private function row(BuildOrder $order, array $labels, array $lists, array $demand): string
    {
        $cells = [
            // Stefan 31.12. (card «Auftragsliste: nur Auftragsname»): the name already holds board and revision, and the project has
            // its column; the build plan beneath (30.11.) only repeated them. D-1652 «Nachbestückung offen: JP1» stays beneath.
            self::named('<strong>' . self::linkTo($this->url(['auftrag' => $order->id, 'tab' => $this->tab()]), $order->label) . '</strong>',
                LaterSection::note($order, $lists)),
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
        $cancel = [self::BULK_DELETE => [__('Delete', 'taxmod-manufacturing'), \TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL,
            // Stefan 05.12.2026: «Löschen» instead of «Abbrechen», where the orders may be deleted.
            SettingsTab::settings()->clearOnDelete
                // Stefan 27.12.2026: «Return the container on delete» is on.
                ? __('The orders are deleted, their reservations cancelled. First the parts each order moved into its container go back to their places. Orders from «In build» on stay and are named.', 'taxmod-manufacturing')
                : __('The orders are deleted, their reservations cancelled. Whatever already lies in the container stays there. Orders from «In build» on stay and are named.', 'taxmod-manufacturing')]];
        $reopen = [self::BULK_REOPEN => [__('Resume', 'taxmod-manufacturing'), $right,
            __('Cancelled and failed orders come back, with the state of their pieces. Others stay and are named.', 'taxmod-manufacturing')]];
        $toPlan = [self::BULK_BACK => ['← ' . $name['order_planned'], $right, self::backNote(null, null)]];
        // Nacht-Review 12.12. (fertigung-b 24): one word for the way back at the row, the bar and the page.
        $toBuild = [self::BULK_BACK_BUILD => ['← ' . __('Back to build', 'taxmod-manufacturing'), $right,
            __('The completion is undone: the pieces leave stock, the consumed parts come back into the container. Only while no piece is tested; the other orders stay and are named.', 'taxmod-manufacturing')]];

        return match ($tab) {
            'order_planned' => [...($this->service->structure()->hasValue('order_staging') ? [self::BULK_STAGING => $name['order_staging'] . ' →'] : []), self::BULK_BUILDING => $name['order_building'] . ' →',
                // Stefan 26.12.2026: kept reservations given free for the ticked orders at once.
                self::BULK_RELEASE => [__('Release reservations', 'taxmod-manufacturing'), $right,
                    __('All reservations of the orders are cancelled (Storno); the stock is free for others again. Orders outside planning stay and are named.', 'taxmod-manufacturing')],
                ...$cancel],
            'order_staging' => [...$toPlan, self::BULK_BUILDING => $name['order_building'] . ' →', ...$cancel],
            'order_building' => [self::BULK_BACK => ['← ' . $name[$this->service->structure()->hasValue('order_staging') ? 'order_staging' : 'order_planned'], $right,
                __('The orders go one step back; reservations and container stay. Orders already fitted stay and are named.', 'taxmod-manufacturing')]],
            // Stefan 28.12.2026: the groups' heads offer what fits their states; each step names the orders it leaves.
            'order_test', 'final_check' => $toBuild,
            // Nacht-Review 12.12. (fertigung-b 3): «Nacharbeit» shows orders in «Test» — «Fertigstellen →» comes as the bar's
            // dialog; «Wieder aufnehmen» and «Löschen» never apply there, and «← Zurück in Bau» never goes with a piece in rework.
            // Stefan 19.12. «grau, mit dem Hinweis, welcher Status-Rücksprung nötig ist»: the way back stands greyed with its step
            // (the modeller's blocked bar actions, wp-taxonomy-modeler#873), instead of an empty bar. A modeller without them
            // offers it as a plain choice; the step itself refuses an order with a piece in rework, naming why.
            'order_rework' => [self::BULK_BACK_BUILD => [$toBuild[self::BULK_BACK_BUILD][0], $right, '',
                'disabled' => __('first «Rework done …» or scrap, then from «Test» back to build', 'taxmod-manufacturing')]],
            'done', 'order_done' => $this->service->structure()->hasValue('order_test') ? [self::BULK_BACK_TEST => ['← ' . __('Back to test', 'taxmod-manufacturing'), $right,
                __('The orders\' finished pieces go back to «Test», untested.', 'taxmod-manufacturing')]] : [],
            'cancelled' => [...$cancel, ...$reopen],
            'order_failed' => $reopen,
            'ended' => [...($this->service->structure()->hasValue('order_test') ? [self::BULK_BACK_TEST => ['← ' . __('Back to test', 'taxmod-manufacturing'), $right,
                __('The orders\' finished pieces go back to «Test», untested.', 'taxmod-manufacturing')]] : []), ...$reopen],
            default => [...$cancel, ...$reopen],
        };
    }

    /**
     * N19c: the head row «Arbeitsplatz» — a choice while the order is open, the place afterwards; nothing while the model has no
     * field or the stock no workplace.
     *
     * @return list<array<string, string>>
     */
    private function workplaceRow(BuildOrder $order, string $id): array
    {
        $places = $this->service->workplaces();

        if ($places === []) {
            return [];
        }

        $chosen = $this->service->workplaceOf($order->id);

        if ($order->isClosed()) {
            return [['label' => __('Workplace', 'taxmod-manufacturing'), 'control' => '<strong>' . ($chosen > 0 ? $this->placeLink($chosen, $places[$chosen] ?? '#' . $chosen) : '—') . '</strong>']];
        }

        return [['label' => __('Workplace', 'taxmod-manufacturing'), 'for' => $id . '-workplace',
            'control' => SelectMarkup::of('workplace', [0 => __('— no workplace —', 'taxmod-manufacturing')] + $places, (string) $chosen, false, '', ['id' => $id . '-workplace']),
            'hint' => __('Where the order is worked on: a place with the function «Workplace».', 'taxmod-manufacturing')]];
    }

    /**
     * The note of «← In Planung» (Stefan 30.11. 20:04): every reservation goes and is set anew later; what was booked into the
     * box stays there and counts again at the next staging (D-1384). Null where the list does not know the counts.
     */
    private static function backNote(?int $reservations, ?int $inBox): string
    {
        $note = __('The reservations stay. Whatever no longer fits after a change in planning is released when saving, and named.', 'taxmod-manufacturing');

        if ($reservations !== null) {
            $note .= ' ' . sprintf(_n('Affects %d reservation.', 'Affects %d reservations.', $reservations, 'taxmod-manufacturing'), $reservations);
        }

        $note .= ' ' . ($inBox === null
            ? __('Whatever is already transferred into the container stays there and counts again at the next staging.', 'taxmod-manufacturing')
            : ($inBox > 0
                ? sprintf(_n('%d material already lies in the container for this order; it stays there and counts again at the next staging.', '%d materials already lie in the container for this order; they stay there and count again at the next staging.', $inBox, 'taxmod-manufacturing'), $inBox)
                : __('Nothing lies in the container for this order yet.', 'taxmod-manufacturing')));

        return $note . ' ' . __('Pieces and container can then be changed in planning.', 'taxmod-manufacturing');
    }

    /**
     * Stefan 26.12.2026: the reservations an order in planning keeps — material, pieces, place — with what a change does to them.
     *
     * @param list<array{line: int, thing: int, quantity: float, places: array<int, float>, position: int}> $held
     */
    private function keptReservations(array $held): string
    {
        $names = $this->service->labelsOf(array_values(array_unique([...array_column($held, 'thing'), ...array_merge([], ...array_map(static fn (array $row): array => array_keys($row['places']), $held))])));
        $items = '';

        foreach ($held as $row) {
            $where  = implode(', ', array_map(static fn (int $place): string => $names[$place] ?? '#' . $place, array_keys($row['places'])));
            $items .= '<li>' . esc_html(ListPage::number($row['quantity'], 2) . ' × ' . ($names[$row['thing']] ?? '#' . $row['thing']) . ($where === '' ? '' : ' · ' . $where)) . '</li>';
        }

        return '<p class="taxmod-mf-status taxmod-mf-status-info">' . esc_html(sprintf(_n('%d reservation is kept for this order and holds its stock. Whatever no longer fits after a change (pieces, variant, options, revision, build plan) is released when saving (💾) and named; reserved parts stay valid where they lie, also with another container.', '%d reservations are kept for this order and hold their stock. Whatever no longer fits after a change (pieces, variant, options, revision, build plan) is released when saving (💾) and named; reserved parts stay valid where they lie, also with another container.', count($held), 'taxmod-manufacturing'), count($held))) . '</p>'
            . '<ul>' . $items . '</ul>';
    }

    /** Stefan 26.12.2026: «Reservierungen lösen» — all reservations of an order in planning given free in one Storno. */
    private function releaseDialog(BuildOrder $order, int $lines, string $icon): string
    {
        return $this->dialogForm('release_all', $order, __('Release reservations', 'taxmod-manufacturing'), __('Release reservations', 'taxmod-manufacturing'),
            esc_html(sprintf(_n('%d reservation of this order is cancelled (Storno); the stock is free for others again. What lies in the container stays there.', '%d reservations of this order are cancelled (Storno); the stock is free for others again. What lies in the container stays there.', $lines, 'taxmod-manufacturing'), $lines)),
            $icon, tooltip: sprintf(_n('%d reservation held: release it', '%d reservations held: release them', $lines, 'taxmod-manufacturing'), $lines));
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
            $buttons .= $this->dialogForm('back', $order, '← ' . $name['order_planned'], sprintf(__('Back to «%s»', 'taxmod-manufacturing'), $name['order_planned']),
                esc_html(self::backNote(null, null)), self::ICON_BACK, tooltip: sprintf(__('Back to «%s»; the reservations stay.', 'taxmod-manufacturing'), $name['order_planned']));
        }

        // Stefan 26.12.2026: an order in planning that holds reservations can give them free from its row too (D-1611: row, bulk, page).
        if ($order->step === 'order_planned' && ($this->held[$order->id] ?? 0) > 0) {
            $buttons .= $this->releaseDialog($order, $this->held[$order->id], self::ICON_RELEASE);
        }

        // D-1611: back out of «Bau» while nothing is fitted; once fitted, refused with its reason.
        if ($order->step === 'order_building') {
            $to       = $name[$staging ? 'order_staging' : 'order_planned'];
            // Stefan 01.12. 06:59 «Buttons verwenden, Pfeil nach links, Pfeil nach rechts … Kreuz für Abbrechen»: icons, each with its tooltip.
            $buttons .= self::isFitted($order)
                ? ListPage::iconButton(self::ICON_BACK, '← ' . $to, disabled: __('Back only works while nothing is fitted: first undo the fitting per position (mark positions → «Fitted to 0»).', 'taxmod-manufacturing'))
                : $this->dialogForm('back', $order, '← ' . $to, sprintf(__('Back to «%s»', 'taxmod-manufacturing'), $to),
                    esc_html__('The order goes one step back; reservations and container stay.', 'taxmod-manufacturing'), self::ICON_BACK, tooltip: sprintf(__('Back to «%s».', 'taxmod-manufacturing'), $to));
            // Nacht-Review 12.12. (fertigung-a 11, fertigung-b 26): a kit is finished on its page — the step stays visible, greyed out with the way.
            $buttons .= $order->kit
                ? ListPage::iconButton(self::ICON_FORWARD, __('In test', 'taxmod-manufacturing') . ' →', disabled: __('A kit goes into test on the order page: there «Complete kits →».', 'taxmod-manufacturing'), primary: true)
                : $this->fitFinishDialog($order);
        }

        // D-1608, D-1611: «Test» → «Bau» from the list too; the action itself refuses once a board is tested (CD-7: the list reads no boards).
        if ($order->step === 'order_test') {
            $buttons .= $this->dialogForm('back_build', $order, '← ' . __('Back to build', 'taxmod-manufacturing'), __('Back to build', 'taxmod-manufacturing'),
                // Nacht-Review 12.12., A7 (D-1701): no «zurücknehmen über die Änderungsnummer» — a booking goes back by its own step.
                esc_html__('The completion is undone: the pieces leave stock, the consumed parts come back into the container. Only while no piece is tested. Then complete again, with time and price.', 'taxmod-manufacturing'),
                self::ICON_BACK, tooltip: __('Back to build: undo completion, pieces out of stock, parts back into the container.', 'taxmod-manufacturing'));
        }

        if ($order->step === 'order_planned' && $staging) {
            $buttons .= $this->dialogForm('staging', $order, $name['order_staging'] . ' →', __('Release to staging', 'taxmod-manufacturing'),
                // Nacht-Review 12.12. (fertigung-a 16): the step itself books nothing; the parts are moved or reserved there.
                esc_html__('The order goes into staging. There the parts are transferred into the container or reserved.', 'taxmod-manufacturing'),
                self::ICON_FORWARD, tooltip: sprintf(__('On to «%s»: transfer parts into the container or reserve them there.', 'taxmod-manufacturing'), $name['order_staging']), primary: true);
        }

        // Stefan 21.11. 10:28: one «In Bau geben»; when something is missing it warns, and the user decides (D-1301: with a reason).
        // D-1300: only out of «Bereitstellung», out of «Planung» only where the model has no «Bereitstellung» (Stefan 02.12.).
        if ($order->step === ($staging ? 'order_staging' : 'order_planned')) {
            // E22 (e2e 11.12.): without a box «In Bau» is refused — the button is greyed out with the reason, not «Alle Teile sind bereit».
            // Stage 1.4 (Variante A): where the stock builds without a box, «In Bau» goes on without one.
            $buttons .= $order->box === null && ! ManufacturingService::buildsWithoutBox()
                ? ListPage::iconButton(self::ICON_FORWARD, $name['order_building'] . ' →', disabled: __('No container is assigned to the order: first choose a container in the header, then «In build».', 'taxmod-manufacturing'), primary: true)
                : ($missing === 0
                ? $this->dialogForm('building', $order, $name['order_building'] . ' →', __('Release to build', 'taxmod-manufacturing'),
                    esc_html__('All parts are ready.', 'taxmod-manufacturing'), self::ICON_FORWARD, tooltip: sprintf(__('On to «%s»: the order goes into build.', 'taxmod-manufacturing'), $name['order_building']), primary: true)
                : $this->dialogForm('building', $order, $name['order_building'] . ' →', __('Release to build despite missing parts', 'taxmod-manufacturing'),
                    esc_html(sprintf(_n('Caution: %d position is still missing. The order stays marked «Missing parts» until everything is there.', 'Caution: %d positions are still missing. The order stays marked «Missing parts» until everything is there.', $missing, 'taxmod-manufacturing'), $missing))
                    . '</p><p><label>' . esc_html__('Reason', 'taxmod-manufacturing') . '<br>' . ListPage::field(InputKind::Line, 'reason', '', ['required' => true, 'size' => 40]) . '</label>',
                    self::ICON_FORWARD, tooltip: sprintf(__('On to «%s» although parts are still missing; with a reason.', 'taxmod-manufacturing'), $name['order_building']), primary: true));
        }

        if ($order->step === 'order_test') {
            // Nacht-Review 12.12. (fertigung-a 7, fertigung-b 6): the row offers «Fertigstellen →» as the page and the bar do —
            // it stood there as «Abschließen», greyed out for good while a piece is open (and in «Test» one always is).
            $open     = $this->service->openTestsOf($order);
            $minutes  = $this->service->canRecalculate()
                ? '<div class="taxmod-mf-field"><label>' . esc_html__('Test time per piece', 'taxmod-manufacturing') . ' '
                    . ListPage::field(InputKind::Line, 'test_minutes', '', ['size' => 8, 'placeholder' => '0:05:00']) . '</label></div>' . $this->hidden(['time_for' => 'one'])
                : '';
            $buttons .= $this->dialogForm('finish_all', $order, __('Finish', 'taxmod-manufacturing') . ' →', __('Finish all open pieces', 'taxmod-manufacturing'),
                esc_html(($open > 0
                    ? sprintf(_n('%d open piece counts as passed and goes to «Production goods in». Back via «← Back to test».', '%d open pieces count as passed and go to «Production goods in». Back via «← Back to test».', $open, 'taxmod-manufacturing'), $open)
                    : __('All open pieces count as passed and go to «Production goods in». Back via «← Back to test».', 'taxmod-manufacturing'))
                    . ' ' . __('If the order still has positions «later», nothing happens: they are decided on the order page.', 'taxmod-manufacturing')),
                self::ICON_FORWARD, __('All passed', 'taxmod-manufacturing'),
                tooltip: __('Finish: all open pieces count as passed and go into production goods in.', 'taxmod-manufacturing'), fields: $minutes, primary: true);
        } elseif (! $order->isClosed() && $order->isFinished()) {
            $buttons .= $this->dialogForm('done', $order, $name['order_done'] . ' →', __('Complete', 'taxmod-manufacturing'),
                // Nacht-Review 12.12. (fertigung-b 5): with a test stage a finished order goes back by «← Zurück in Test».
                esc_html__('All pieces of all assemblies are done. The order is marked as done.', 'taxmod-manufacturing') . ' ' . esc_html($this->doneWayBack()),
                self::ICON_FORWARD, __('Complete', 'taxmod-manufacturing'), tooltip: sprintf(__('On to «%s»: mark the order as done.', 'taxmod-manufacturing'), $name['order_done']), primary: true);
        }

        // His word 17.11. 22:04 «warum ist der button gebinde leer räumen überall in fertigung zu sehen»: what is left goes back
        // once the order has ended, and only when something is left.
        if ($order->box !== null && $order->isClosed() && has_filter(ManufacturingService::RETURN_FILTER) && $this->service->presentIn($order->box) !== []) {
            $buttons .= $this->clearLink($order->box, __('Empty the container', 'taxmod-manufacturing'));
        }

        if ($order->step === 'order_done' && $test) {
            // The list does not read the boards (CD-7): the action itself refuses an order without finished boards.
            return $buttons . $this->dialogForm('back_test', $order, '← ' . __('Back to test', 'taxmod-manufacturing'), __('Back to test', 'taxmod-manufacturing'),
                esc_html__('The finished pieces go back to «Test», untested. Forward again with «Passed» or «Finish →».', 'taxmod-manufacturing'),
                self::ICON_BACK, tooltip: __('Back to test: finished pieces back to «Test», untested.', 'taxmod-manufacturing'));
        }

        if ($order->isClosed()) {
            // Stefan 05.12.2026: an old «Abgebrochen» can still be deleted.
            $buttons .= $order->step === 'order_cancelled' ? $this->deleteDialog($order) : '';

            // Nacht-Review 12.12. (fertigung-b 27): no step «Offen» any more — the order comes back with the state of its pieces.
            return $buttons . $this->dialogForm('reopen', $order, __('Resume', 'taxmod-manufacturing'), __('Resume', 'taxmod-manufacturing'),
                esc_html__('The order comes back, with the state of its pieces.', 'taxmod-manufacturing'), ListPage::ICON_UNDO,
                tooltip: __('Resume: bring back a cancelled or failed order, with the state of its pieces.', 'taxmod-manufacturing'));
        }

        // Stefan 05.12.2026: «Löschen» instead of «Abbrechen», only out of «Planung» or «Bereitstellung»; later steps go back to
        // «Bereitstellung» first — the bin stays visible, greyed out, with the way as its tooltip (D-1611).
        return $buttons . (in_array($order->step, ManufacturingService::DELETABLE, true)
            ? $this->deleteDialog($order)
            : ListPage::iconButton(self::ICON_DELETE, __('Delete', 'taxmod-manufacturing'), disabled: $this->deleteRefusal()));
    }

    /** How a finished order comes back (Nacht-Review 12.12., fertigung-b 5): by its pieces where the model tests, else «Wieder aufnehmen». */
    private function doneWayBack(): string
    {
        return $this->service->structure()->hasValue('order_test')
            ? __('Back goes via «← Back to test».', 'taxmod-manufacturing')
            : __('«Resume» undoes this.', 'taxmod-manufacturing');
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
        $rows    = $this->fittingRows($rows, $positions);
        $method  = [\TaxmodManufacturing\Core\FittingMethod::HAND => __('by hand', 'taxmod-manufacturing'), \TaxmodManufacturing\Core\FittingMethod::REFLOW => __('reflow', 'taxmod-manufacturing'), \TaxmodManufacturing\Core\FittingMethod::NONE => __('not fitted', 'taxmod-manufacturing')];

        foreach ($rows as $row) {
            $position = (string) $row['position'];
            // His report 17.11. «button chaos»: the fields join the master data's form, whose one 💾 saves both.
            $later    = (bool) ($row['later'] ?? false);
            $fit      = $row['position'] === 0 || $row['unused'] || $later || $closed
                ? esc_html($count($row['fitted']))
                // D-1763 (Stefan 13.12. «Einzelschritt»): the parts one by one, not in steps of a whole board.
                : ListPage::field(InputKind::Number, 'fitted[' . $a . '][' . $position . ']', $point($row['fitted']), ['form' => $form, 'label' => __('Fitted (parts)', 'taxmod-manufacturing'), 'min' => '0', 'max' => $point($row['needed']), 'step' => fmod($row['count'], 1.0) === 0.0 ? '1' : 'any']);
            // D-1403: what acts on rows is a bulk choice («Nicht verwenden», «Wieder verwenden»); the save keeps what is left out.
            $kept     = $row['unused'] ? '<input type="hidden" name="unused[' . esc_attr($a) . '][]" form="' . esc_attr($form) . '" value="' . esc_attr($position) . '">' : '';
            $tick     = $row['position'] === 0 || $closed ? '' : ListPage::field(InputKind::Tick, 'selected[]', $position, ['form' => $bulk, 'label' => __('Select', 'taxmod-manufacturing')]);
            $cells    = [
                $tick,
                esc_html($row['position'] === 0 ? __('Board', 'taxmod-manufacturing') : (string) ($refs[$row['position']] ?? ''))
                    . (($row['method'] ?? '') === '' ? '' : '<br><span class="description">' . esc_html($method[$row['method']] ?? '') . '</span>'),
                $this->part($row['thing'], $labels, $order),
                implode(', ', array_map(fn (int $place): string => $this->placeLink($place, $labels[$place] ?? '#' . $place), $where[$row['thing']] ?? [])) ?: '—',
                esc_html($count($row['needed'])),
                // Stefan 13.12. «nach jeder Position nach oben scrollen und speichern»: each count saves itself — the renderer's
                // autosave (D-854/D-1089) on the count alone, so the ticks of the bulk form never send that form.
                '<span class="taxmod-mf-nowrap"' . ($closed ? '' : ' data-taxmod-autosave="on"') . '>' . $fit . '</span>',
                esc_html($boxed ? $count($row['present']) : '—'),
                $boxed && $row['missing'] > 0.0 ? '<span class="taxmod-mf-status taxmod-mf-status-warn">' . esc_html($count($row['missing'])) . '</span>' : '',
                match (true) {
                    $row['unused'] => '<span class="taxmod-mf-status taxmod-mf-status-info">' . esc_html__('not used', 'taxmod-manufacturing') . '</span>' . $kept,
                    // D-1652: open, not missing — «Fertig» goes without it.
                    $later         => '<span class="taxmod-mf-status taxmod-mf-status-warn">' . esc_html(in_array($row['position'], $assembly->notSupplied, true) ? __('not included', 'taxmod-manufacturing') : __('fit later', 'taxmod-manufacturing')) . '</span>',
                    default        => $row['optional'] ? esc_html__('optional', 'taxmod-manufacturing') : '',
                },
            ];

            if ($functions) {
                $name    = $row['position'] === 0 ? __('Board', 'taxmod-manufacturing') : (string) ($refs[$row['position']] ?? '') . ' · ' . ($labels[$row['thing']] ?? '#' . $row['thing']);
                $cells[] = '<span class="taxmod-mf-functions">'
                    . ($scrap && ! $row['unused'] ? $this->scrapRow($order, $assembly, (int) $row['position'], $name, array_sum($outside[$row['thing']] ?? [])) : '')
                    // Stefan 30.12. «grundsätzlich wäre vorbelegt das, was der Bedarf auch ist … eine Position, die später bestückt wird»:
                    // a later position needs nothing now (D-1652), so its amount is what the parts list asks for the order.
                    . ($staging !== null && ! $row['unused'] ? $staging->addStock($order, (int) $row['thing'], (int) $row['position'], $labels, $later ? max(0.0, (float) $row['count'] * $order->count - (float) $row['present']) : (float) $row['missing']) : '')
                    . '</span>';
            }

            // The gate 18.11.: a fitting that is only shown has no tick column.
            $grid[] = $closed ? array_slice($cells, 1) : $cells;
        }

        // The lines of a form, not a list: no filter, grouping or actions column (his report 17.11.).
        $table = Table::plain(array_merge($closed ? [] : [[__('Select all', 'taxmod-manufacturing')]], [
            // Nacht-Review 12.12. (fertigung-b 30): the column is called «Material», as in «Material bereitstellen».
            [__('Reference', 'taxmod-manufacturing')], [__('Material', 'taxmod-manufacturing')], [__('Storage place', 'taxmod-manufacturing')], [__('Demand (parts)', 'taxmod-manufacturing'), GridMarkup::NUMBER],
            [__('Fitted (parts)', 'taxmod-manufacturing')], [__('In container', 'taxmod-manufacturing'), GridMarkup::NUMBER], [__('Missing', 'taxmod-manufacturing'), GridMarkup::NUMBER],
            [__('Option', 'taxmod-manufacturing')],
        ], $functions ? [[__('Functions', 'taxmod-manufacturing')]] : []), $grid, '', $closed ? '' : 'taxmod-mf-ticks');

        // D-1403: the choices on ticked rows; the save is the master data's one 💾.
        // Live-Check 21.11. (88226): a board with nothing to fit has no row to tick — and no bar that acts on none.
        $tickable = array_filter($rows, static fn (array $row): bool => $row['position'] > 0) !== [];
        $bar = $closed || ! $tickable ? '' : Bar::bulk($bulk, self::NONCE, [
            self::BULK_FIT_FULL => __('Fully fitted (all pieces)', 'taxmod-manufacturing'),
            self::BULK_FIT_NONE => __('Fitted to 0', 'taxmod-manufacturing'),
            self::BULK_UNUSE    => __('Do not use', 'taxmod-manufacturing'),
            self::BULK_USE      => __('Use again', 'taxmod-manufacturing'),
            ...($this->service->canDefer() ? [
                self::BULK_LATER => __('Fit later', 'taxmod-manufacturing'),
                self::BULK_NOW   => __('Fit now after all', 'taxmod-manufacturing'),
            ] : []),
        ], '', '', false, $scrap ? [$bulk . '-scrap' => [__('Scrap …', 'taxmod-manufacturing'), ListPage::dialogAction($bulk . '-scrap', __('Scrap …', 'taxmod-manufacturing'),
            __('Scrap: selected positions', 'taxmod-manufacturing'), $this->scrapBody($bulk, null, true) . '<p class="description">' . esc_html__('Applies to every selected position with the same quantity.', 'taxmod-manufacturing') . '</p>',
            'action', self::BULK_SCRAP, __('Book scrap', 'taxmod-manufacturing'), $bulk, tooltip: __('Book scrap of the selected positions, with a reason', 'taxmod-manufacturing'))]] : [])
            . $this->hidden(['order' => (string) $order->id, 'assembly' => (string) $assembly->id, 'tab' => $this->tab()], $bulk);

        $stepper = $closed || ! $tickable ? '' : '<p>' . ListPage::button(__('Step by step', 'taxmod-manufacturing'), $this->url(['tab' => $this->tab(), 'auftrag' => $order->id, self::FIT_STEP => $assembly->id]) . '#fit-step') . '</p>';

        return '<h3>' . esc_html($labels[$assembly->revision] ?? '#' . $assembly->revision)
            . ' · ' . esc_html(sprintf(__('%1$d of %2$d fitted', 'taxmod-manufacturing'), Demand::boardsFitted($rows), $order->count)) . '</h3>'
            . $stepper . $bar . $table;
    }

    /**
     * The rows of a fitting in the order they are fitted: the parts list's order (Stefan 26.12.2026, card «Ja, Stückliste =
     * Reihenfolge» — the parts list is the one fitting order, no view sorts by rules of its own); the board (position 0) first.
     * Each row carries its 'method' (stage 1.4 question 6), shown under the designators.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $positions
     * @return list<array<string, mixed>>
     */
    private function fittingRows(array $rows, array $positions): array
    {
        $methods = $this->service->fittingMethodsOf(array_column($positions, 'id'), array_column($positions, 'thing', 'id'));
        $board   = array_values(array_filter($rows, static fn (array $row): bool => $row['position'] === 0));
        $parts   = array_values(array_filter($rows, static fn (array $row): bool => $row['position'] !== 0));

        return [...$board, ...array_map(static fn (array $row): array => $row + ['method' => $methods[$row['position']] ?? ''], $parts)];
    }

    /**
     * Stage 2.0 item 62 (provisional): the fitting of one assembly one position at a time — reference, material, place and
     * count large, the board below — the revision's interactive assembly plan with this position's parts marked (Stefan 26.12.),
     * the board's picture only without a plan; «Fitted, next» saves the count of this position only (op fit_one) and opens the
     * next one. The steps are the open positions in the fitting order; the board, left-out and later ones are no step.
     *
     * @param array<int, string>          $labels
     * @param list<array<string, mixed>>  $positions
     * @param list<array<string, mixed>>  $rows
     * @param array<int, list<int>>       $where
     */
    private function fitStep(BuildOrder $order, Assembly $assembly, array $labels, array $positions, array $rows, array $where): string
    {
        $refs  = array_column($positions, 'ref', 'id');
        $steps = array_values(array_filter($this->fittingRows($rows, $positions), static fn (array $row): bool => $row['position'] !== 0 && ! $row['unused'] && ! ($row['later'] ?? false)));
        $done  = $this->url(['tab' => $this->tab(), 'auftrag' => $order->id]);

        if ($steps === []) {
            return '<p>' . esc_html__('Nothing to fit on this board.', 'taxmod-manufacturing') . '</p><p>' . ListPage::button(__('Close', 'taxmod-manufacturing'), $done) . '</p>';
        }

        $asked = isset($_GET['schritt']) ? absint($_GET['schritt']) : null;
        $open  = array_keys(array_filter($steps, static fn (array $row): bool => (float) $row['fitted'] < (float) $row['needed'] - 1e-9));
        $at    = min($asked ?? ($open[0] ?? 0), count($steps) - 1);
        $row   = $steps[$at];
        $step  = fn (int $i): string => $this->url(['tab' => $this->tab(), 'auftrag' => $order->id, self::FIT_STEP => $assembly->id, 'schritt' => $i]) . '#fit-step';
        $form  = 'taxmod-mf-fitone-' . $assembly->id;
        $count = static fn (float $n): string => ListPage::number($n, 2);
        $plan  = $this->service->hasAssemblyPlan($assembly->revision) ? AssemblyPlanEndpoint::url($assembly->revision, (string) ($refs[$row['position']] ?? '')) : '';
        $image = $plan === '' ? $this->service->revisionImage($assembly->revision) : '';
        $board = sprintf(__('Board %s', 'taxmod-manufacturing'), $labels[$assembly->revision] ?? '#' . $assembly->revision);

        return '<div class="taxmod-mf-fitstep">'
            . '<p class="taxmod-mf-fitstep-count">' . esc_html(sprintf(__('Step %1$d of %2$d · %3$d open', 'taxmod-manufacturing'), $at + 1, count($steps), count($open))) . '</p>'
            . '<p class="taxmod-mf-fitstep-ref">' . esc_html((string) ($refs[$row['position']] ?? '')) . '</p>'
            . '<p class="taxmod-mf-fitstep-part">' . $this->part((int) $row['thing'], $labels, $order) . '</p>'
            . '<p>' . esc_html__('Storage place', 'taxmod-manufacturing') . ': ' . (implode(', ', array_map(fn (int $place): string => $this->placeLink($place, $labels[$place] ?? '#' . $place), $where[$row['thing']] ?? [])) ?: '—') . '</p>'
            . '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . $this->hidden(['action' => self::ACTION, 'do' => 'fit_one', 'order' => (string) $order->id, 'assembly' => (string) $assembly->id, 'position' => (string) $row['position'], 'schritt' => (string) min($at + 1, count($steps) - 1), 'tab' => $this->tab()])
            . '<p class="taxmod-mf-fitstep-pieces">' . ListPage::field(InputKind::Number, 'pieces', DecimalText::stored((float) $row['needed']), ['label' => sprintf(__('Fitted (parts), demand %s', 'taxmod-manufacturing'), $count((float) $row['needed'])), 'min' => '0', 'max' => DecimalText::stored((float) $row['needed']), 'step' => 'any'])
            . ' <span class="description">' . esc_html(sprintf(__('so far %s', 'taxmod-manufacturing'), $count((float) $row['fitted']))) . '</span></p>'
            . '<p class="taxmod-mf-fitstep-buttons">' . ListPage::button(__('Fitted, next', 'taxmod-manufacturing'), '', true)
            . ($at > 0 ? ' ' . ListPage::button('← ' . __('Previous', 'taxmod-manufacturing'), $step($at - 1)) : '')
            . ($at < count($steps) - 1 ? ' ' . ListPage::button(__('Skip', 'taxmod-manufacturing') . ' →', $step($at + 1)) : '')
            . ' ' . ListPage::button(__('Close', 'taxmod-manufacturing'), $done) . '</p></form>'
            // Stefan 26.12.: the plan in a sandboxed frame (scripts only, no origin of ours): the fetched page can not reach the admin.
            . ($plan === '' ? '' : '<iframe class="taxmod-mf-fitstep-plan" sandbox="allow-scripts" title="' . esc_attr($board) . '" src="' . esc_url($plan) . '"></iframe>')
            // 2.0 item 62 (provisional): a tap opens the board's picture whole, to zoom in on the place with the fingers.
            . ($image === '' ? '' : '<a class="taxmod-mf-fitstep-zoom" href="' . esc_url($this->service->revisionImage($assembly->revision, 'full')) . '" title="' . esc_attr__('Open the board picture whole to zoom in', 'taxmod-manufacturing') . '">'
                . '<img class="taxmod-mf-fitstep-board" src="' . esc_url($image) . '" alt="' . esc_attr($board) . '"></a>')
            . '</div>';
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
            . ListPage::dialogAction($id . '-dialog', __('Scrap …', 'taxmod-manufacturing'), sprintf(__('Scrap: %s', 'taxmod-manufacturing'), $name),
                $this->scrapBody($id, $outside, $outside > 0.0), 'action', self::BULK_SCRAP, __('Book scrap', 'taxmod-manufacturing'), $id, self::ICON_SCRAP,
                tooltip: __('Scrap: how many and why, with replacement from stock', 'taxmod-manufacturing'))
            . '</form>';
    }

    /** D-1615, Stefan 26.12. «einmal Anzahl, Grund würde reichen»: count and reason once, and the tick for the replacement. */
    private function scrapBody(string $form, ?float $outside, bool $replace): string
    {
        return '<p><label>' . esc_html__('Count', 'taxmod-manufacturing') . ' ' . ListPage::field(InputKind::Number, 'scrap_qty[0]', '', ['form' => $form, 'min' => '0', 'step' => '1', 'size' => 4]) . '</label> '
            . '<label>' . esc_html__('Reason', 'taxmod-manufacturing') . ' ' . ListPage::field(InputKind::Line, 'scrap_reason[0]', '', ['form' => $form, 'size' => 30, 'list' => 'taxmod-mf-scrap-reasons']) . '</label></p>'
            . '<p class="description">' . esc_html__('«Fitted» stays as it is.', 'taxmod-manufacturing') . '</p>'
            . '<p><label>' . ListPage::field(InputKind::Tick, 'replace', '1', ['form' => $form, 'checked' => $replace]) . ' '
            . esc_html($outside === null
                ? __('Transfer replacement from stock into the container', 'taxmod-manufacturing')
                : sprintf(__('Transfer replacement from stock into the container (outside the container: %s)', 'taxmod-manufacturing'), ListPage::number($outside))) . '</label></p>'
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

        return '<datalist id="taxmod-mf-scrap-reasons"><option value="' . esc_attr__('dropped', 'taxmod-manufacturing') . '"><option value="' . esc_attr__('defective', 'taxmod-manufacturing')
            . '"><option value="' . esc_attr__('fitted wrongly', 'taxmod-manufacturing') . '"><option value="' . esc_attr__('desoldered', 'taxmod-manufacturing') . '"></datalist>';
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
        if (! $this->service->canReceive() || $this->service->existingMaterial($assembly->revision, $order->kit, $assembly->variant) !== null) {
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
        $material = $this->service->canReceive() ? $this->service->existingMaterial($assembly->revision, $order->kit, $assembly->variant) : null;
        $sparte   = $material === null ? null : $this->service->sparteOf($material);

        if ($sparte === null) {
            return '';
        }

        $open = $this->service->materialUrl($material);

        return esc_html($sparte) . ($open === null ? '' : ' · ' . self::linkTo($open, __('Open material', 'taxmod-manufacturing')));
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
            ? '<div class="taxmod-mf-field"><label>' . esc_html__('Production time of all pieces', 'taxmod-manufacturing') . ' '
                . ListPage::field(InputKind::Line, 'minutes', $this->service->canTime() ? TimeText::clock($this->service->recordedMinutes($order)) : '', ['size' => 8, 'placeholder' => '0:00:00']) . '</label></div>'
                . '<input type="hidden" name="time_for" value="all">'
            : '';
        $body = '<div>' . esc_html(sprintf(_n('%d open piece is fully fitted and completed.', '%d open pieces are fully fitted and completed.', $open, 'taxmod-manufacturing'), $open)) . '</div>'
            . $minutes
            . ($categories === '' ? '' : '<div class="taxmod-mf-field">' . esc_html__('Material category', 'taxmod-manufacturing') . ' ' . $categories . '</div>')
            // Nacht-Review 12.12., A7 (D-1701): the way back of a booking is its own step, not the change number.
            . '<div class="description">' . esc_html__('Books the consumption from the container and puts the pieces untested on «Test». If something is missing in the container, nothing happens and the reason is named. Back via «← Back to build» while no piece is tested.', 'taxmod-manufacturing') . '</div>';

        return '<form method="post" id="' . esc_attr(self::finishFormId($order)) . '" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-mf-inline" ' . self::leaves() . '>' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . $this->hidden(['action' => self::ACTION, 'order' => (string) $order->id, 'tab' => $this->tab(), 'view' => ''])
            . ListPage::dialogAction('taxmod-mf-fitfinish-' . $order->id, __('In test', 'taxmod-manufacturing') . ' →', sprintf(__('%1$s: %2$s', 'taxmod-manufacturing'), __('Fit everything and to test', 'taxmod-manufacturing'), $order->label),
                $body, 'do', 'fit_finish', __('Fit and complete', 'taxmod-manufacturing'), '', self::ICON_FORWARD,
                tooltip: __('In test: fully fit all pieces, complete them and put them on «Test».', 'taxmod-manufacturing'), primary: true)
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
            ? '<div class="taxmod-mf-field"><label>' . esc_html__('Production time per piece', 'taxmod-manufacturing') . ' '
                // Live-Check 81: not «required» — the field hangs on the list form while its dialog is shut, and a required hidden
                // field stops «Anwenden» before the dialog opens. The server refuses an empty time instead.
                . ListPage::field(InputKind::Line, 'minutes', '', ['size' => 8, 'form' => self::FORM, 'placeholder' => '0:07:30']) . '</label></div>'
            : '';
        $body = $minutes . '<div class="description">' . esc_html__('Every marked order is fully fitted, the consumption booked from its container and its pieces put untested on «Test». If one lacks something, needs the category for a new material, or is a kit, it stays in build and is named. Back via «← Back to build» while no piece is tested.', 'taxmod-manufacturing') . '</div>';
        $label = __('In test', 'taxmod-manufacturing') . ' →';

        return [$switch => [$label, ListPage::dialogAction($switch, $label, __('Fit everything and to test: marked orders', 'taxmod-manufacturing'),
            $body, 'action', self::BULK_FIT_FINISH, __('Fit and complete', 'taxmod-manufacturing'), self::FORM)]];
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
            ? '<div class="taxmod-mf-field"><label>' . esc_html__('Test time per piece', 'taxmod-manufacturing') . ' '
                . ListPage::field(InputKind::Line, 'test_minutes', '', ['size' => 8, 'form' => self::FORM, 'placeholder' => '0:05:00']) . '</label></div>'
            : '';
        $body  = $minutes . '<div class="description">' . esc_html__('Every open piece of the marked orders (board or kit) has passed the test and goes into «Production goods in». If an order still has positions «later», it stays in test and is named. Back via «← Back to test».', 'taxmod-manufacturing') . '</div>';
        $label = __('Finish', 'taxmod-manufacturing') . ' →';

        return [$switch => [$label, ListPage::dialogAction($switch, $label, __('Finish: marked orders', 'taxmod-manufacturing'),
            $body, 'action', self::BULK_FINISH_ALL, __('All passed', 'taxmod-manufacturing'), self::FORM)]];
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
        $label = ($order->kit ? __('Complete kits', 'taxmod-manufacturing') : __('Complete manufacturing', 'taxmod-manufacturing')) . ' →';

        if ($max < 1) {
            // Nacht-Review 12.12. (D-1683): in the page's bar, so not filled blue.
            return ListPage::button($label, '', false, attributes: ['type' => 'button', 'disabled' => 'disabled', 'title' => __('Only once a piece is fully fitted.', 'taxmod-manufacturing')]);
        }

        return $this->finishForm($order, $labels, $max, $done, $label);
    }

    /** @param array<int, string> $labels */
    private function finishForm(BuildOrder $order, array $labels, int $max, int $done, string $label): string
    {
        $categories = array_filter($order->assemblies, fn (Assembly $assembly): bool => $this->categoryChooser($order, $assembly) !== '');

        $body = $order->kit ? $this->kitBody($order, $max, $done, $categories, $labels) : '<div>' . esc_html(sprintf(__('Fully fitted and open: %1$d. Completed: %2$d of %3$d.', 'taxmod-manufacturing'), $max, $done, $order->count)) . '</div>'
            . '<div class="taxmod-mf-field"><label>' . esc_html__('Complete pieces', 'taxmod-manufacturing') . ' ' . ListPage::field(InputKind::Number, 'boards', (string) $max, ['min' => 1, 'max' => $max, 'required' => true]) . '</label></div>'
            . $this->minutesField($order)
            . ($categories === [] ? '' : '<div>' . esc_html__('The piece\'s material category is still missing: choose it above in the master data and 💾.', 'taxmod-manufacturing') . '</div>')
            . $this->systemsLines($categories, $labels)
            . '<div class="description">' . esc_html__('Books the consumption of their parts from the container and puts the pieces untested on the place «Test». Fewer than all: the rest stays in build, container and reservations stay. All: the order goes into «Test». Back via «← Back to build» while no piece is tested.', 'taxmod-manufacturing') . '</div>';

        return '<form method="post" id="' . esc_attr(self::finishFormId($order)) . '" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-mf-inline" ' . self::leaves() . '>' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . $this->hidden(['action' => self::ACTION, 'order' => (string) $order->id, 'tab' => $this->tab(), 'view' => 'detail'])
            . ListPage::dialogAction('taxmod-mf-finish-' . $order->id, $label, sprintf(__('%1$s: %2$s', 'taxmod-manufacturing'), $order->kit ? __('Complete kits', 'taxmod-manufacturing') : __('Complete manufacturing', 'taxmod-manufacturing'), $order->label), $body, 'do', 'finish', __('Complete', 'taxmod-manufacturing'),
                tooltip: __('Book consumption and put the fully fitted pieces on «Test».', 'taxmod-manufacturing'))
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
                ? __('Systems: none in the build plan', 'taxmod-manufacturing')
                : sprintf(__('Systems from the build plan: %s — taken over once into the new material; change them in the material.', 'taxmod-manufacturing'), implode(', ', $names)))) . '</div>';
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
        return '<div>' . esc_html(sprintf(__('Open: %1$d. Completed: %2$d of %3$d kits.', 'taxmod-manufacturing'), $max, $done, $order->count)) . '</div>'
            . '<div class="taxmod-mf-field"><label>' . esc_html__('Complete kits', 'taxmod-manufacturing') . ' ' . ListPage::field(InputKind::Number, 'boards', (string) $max, ['min' => 1, 'max' => $max, 'required' => true]) . '</label></div>'
            . $this->minutesField($order)
            . ($categories !== [] ? '<div>' . esc_html__('The kit\'s material category is still missing: choose it above in the master data and 💾.', 'taxmod-manufacturing') . '</div>' : '')
            // D-1460 for kits too (his word 19.11. 07:01).
            . $this->systemsLines($categories, $labels)
            . '<div class="description">' . esc_html__('Books the consumption of board and parts from the container and puts the kits unchecked on the place «Test» (completeness check). Fewer than all: the rest stays in build. All: the order goes into «Test». Back via «← Back to build» while no kit is checked.', 'taxmod-manufacturing') . '</div>';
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
            $forAll     => $order->kit ? __('Packing time of all kits', 'taxmod-manufacturing') : __('Production time of all pieces', 'taxmod-manufacturing'),
            $order->kit => __('Packing time per kit', 'taxmod-manufacturing'),
            default     => __('Production time per piece', 'taxmod-manufacturing'),
        };
        // Stefan 01.12. 18:04: «alle Stücke» is the preset; with recorded time the time is that of all boards of this completion, no choice.
        $scope    = ! $timed ? '' : ($forAll
            ? '<input type="hidden" name="time_for" value="all"><div>' . esc_html(sprintf(__('From the time entries: %s, split over the completed pieces and charged with the completion.', 'taxmod-manufacturing'), TimeText::clock($recorded))) . '</div>'
            : '<div class="taxmod-mf-field"><label>' . esc_html__('Time applies to', 'taxmod-manufacturing') . ' ' . SelectMarkup::of('time_for', [
                'all' => $order->kit ? __('all kits of this completion (is split)', 'taxmod-manufacturing') : __('all pieces of this completion (is split)', 'taxmod-manufacturing'),
                'one' => $order->kit ? __('one kit', 'taxmod-manufacturing') : __('one piece', 'taxmod-manufacturing'),
            ], 'all', false) . '</label></div>');

        return '<div class="taxmod-mf-field"><label>' . esc_html($label) . ' ' . ListPage::field(InputKind::Line, 'minutes', $value === null ? '' : TimeText::clock($value), ['size' => 8, 'placeholder' => '0:00:00']) . '</label></div>'
            . $scope
            /* translators: 1: wage per hour, 2: set-up hours per order */
            . '<div class="description">' . esc_html(sprintf($order->kit
                /* translators: 1: wage per hour, 2: staging hours recorded */
                // Nacht-Review 12.12. (fertigung-a 25/28): the money format brings its «€»; «Einstandspreise», no «Kauf».
                ? __('Price per kit = board and parts (cost prices of the consumed lots) + staging (%2$s h recorded, spread) + packing time × %1$s per hour. Adjustable under Production.', 'taxmod-manufacturing')
                : __('Price per piece = parts (cost prices of the consumed lots) + staging (%2$s h recorded, spread) + time × %1$s per hour. Adjustable under Production.', 'taxmod-manufacturing'), $money($settings->wage), ListPage::number($this->service->stagingHours($order->id), 2))) . '</div>';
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
        $parts = $this->projectParts($orders, $boxes);
        $rows  = '';

        foreach ($parts['rows'] as $project => $row) {
            $rows .= ListPage::row('taxmod-mf-projects', (string) $project, [self::linkTo(ProjectPages::projectUrl($project), $row['label']), ...array_values($row['cells'])],
                ListPage::openButton(ProjectPages::projectUrl($project)) . ' ' . $row['actions'], '');
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="7">' . esc_html__('No projects.', 'taxmod-manufacturing') . '</td></tr>';
        }

        return self::latestSwitch(! self::allRevisions()) . Table::list([[__('Project', 'taxmod-manufacturing')], ...array_map(static fn (array $c): array => [$c['label'], $c['width']], $parts['columns'])], $rows);
    }

    /**
     * Nacht-Review 12.12. (fertigung-a 6): the step the boards give, so an order's link names the menu point of its step.
     *
     * @return list<BuildOrder>
     */
    private function openOf(int $project): array
    {
        return array_values(array_filter($this->service->derived($this->service->orders()), static fn (BuildOrder $o): bool => $o->project === $project && ! $o->isClosed()));
    }

    /** @param list<BuildOrder> $open */
    private function ordersHtml(array $open): string
    {
        return $open === [] ? '<p>—</p>' : '<ul>' . implode('', array_map(fn (BuildOrder $o): string => '<li>' . self::linkTo($this->orderUrl($o), $o->label) . '</li>', $open)) . '</ul>';
    }

    private function openOrders(int $project): string
    {
        return $this->ordersHtml($this->openOf($project));
    }

    /**
     * {@see ProjectPages::PROJECTS_PARTS_FILTER}: what «Projekte» shows of the given projects (all without ids), for the project list
     * and the project page of the module «Entwicklung»; null when the orders cannot be read.
     *
     * @param list<int> $projects
     * @return array{columns: list<array{key: string, label: string, width: string, number: bool}>, rows: array<int, array{label: string, cells: array<string, string>, texts: array<string, string>, actions: string, build?: string}>, create: string}|null
     *         only for given ids: `build` «Fertigen» (the dialog of a new order), `jumps` the post and link buttons, `sections`
     *         revisions, open orders and project boxes — what the manufacturing's own project page showed
     */
    public function projectPartsOf(array $projects = []): ?array
    {
        if ($this->service->structure()->missing() !== []) {
            return null;
        }

        try {
            $parts = $this->projectParts($this->service->orders(), $this->service->projectBoxes(), $projects);
        } catch (ManufacturingError) {
            return null;
        }

        if ($projects !== []) {
            // Stefan 28.12.2026 («im Projekt selbst sagen, das möchte ich jetzt fertigen»): on a project's page «Fertigen» in its bar —
            // the same dialog, the revision chosen in it; without a build plan none.
            foreach ($parts['rows'] as $project => $row) {
                $parts['rows'][$project]['build'] = isset($this->boards[$project]) ? $this->createAction($project, 0, false, __('Manufacture', 'taxmod-manufacturing')) : '';
                // One project page (Stefan 28.12.2026): what the manufacturing's own project page showed goes with it.
                $parts['rows'][$project]['jumps']    = $this->pages()->jumpsOf($project);
                $parts['rows'][$project]['sections'] = $this->pages()->sectionsOf($project, $row['label'], $this->revisionList($project), $this->openOrders($project));
            }
        }

        return $parts;
    }

    /**
     * What this list shows of each project beside its name — its boxes, their content, the revisions, the open orders and the row's
     * «Neuer Auftrag» («Öffnen» is the list's own) — and the bar's «Neuer Auftrag»; for this list and for the module «Entwicklung»
     * ({@see self::projectPartsOf()}), so nothing of it is lost there. `texts` are the cells as plain text for search,
     * filter and order.
     *
     * @param list<BuildOrder> $orders
     * @param array<int, array{project: int, label: string, pieces: ?float}> $boxes
     * @param list<int> $only these projects alone, or all
     * @return array{columns: list<array{key: string, label: string, width: string, number: bool}>, rows: array<int, array{label: string, cells: array<string, string>, texts: array<string, string>, actions: string}>, create: string}
     */
    private function projectParts(array $orders, array $boxes, array $only = []): array
    {
        $this->projects ??= $this->service->projects();
        $this->boards   ??= $this->service->boardsOfProjects(array_keys($this->projects));
        $revisions = $this->service->revisionsOfProjects($only === [] ? array_keys($this->projects) : array_values(array_intersect($only, array_keys($this->projects))));
        $rows      = [];
        // Stefan 01.01.2027 «Nur neueste Revision» also in the column: per plan the newest and, while not released, the newest
        // released one; «+N ältere» says what the switch hides.
        $latest    = ! self::allRevisions();
        $released  = $latest ? array_flip($this->service->releasedOnly(array_map(static fn (array $r): int => (int) $r['revision'], array_merge([], ...array_values($revisions))))) : [];

        foreach (ProjectOverview::rows($this->projects, $boxes) as $row) {
            $project = $row['project'];

            if ($only !== [] && ! in_array($project, $only, true)) {
                continue;
            }

            $open    = array_values(array_filter($orders, static fn (BuildOrder $o): bool => $o->project === $project && ! $o->isClosed()));
            $revs    = $revisions[$project] ?? [];
            $older   = 0;

            if ($latest) {
                $all   = count($revs);
                $revs  = LatestRevisions::keep($revs, array_map(static fn (array $r): bool => isset($released[(int) $r['revision']]), array_column($revs, null, 'revision')));
                $older = $all - count($revs);
            }

            $names   = array_column($revs, 'name');
            // Stefan 01.12.: one entry per line, and a revision opens in the module's own «Revisionen», not in the model.
            // Nacht-Review 12.12. (fertigung-a 6/12): an order opens under the menu point of its step; links through the renderer.
            $orderLinks    = implode('<br>', array_map(fn (BuildOrder $o): string => self::linkTo($this->orderUrl($o), $o->label), $open));
            $revisionLinks = implode('<br>', array_map(fn (array $r, string $n): string => self::linkTo($this->url(['tab' => 'revisions', 'revision' => $r['revision']]), $n), $revs, $names));
            $rows[$project] = [
                'label'   => $row['label'],
                'cells'   => [
                    'boxes'     => $row['boxes'] === [] ? '—' : esc_html(implode(', ', $row['boxes'])),
                    'pieces'    => esc_html($row['pieces'] === null ? '—' : ListPage::number($row['pieces'], 2)),
                    'revisions' => ($revisionLinks === '' ? '—' : $revisionLinks) . ($older > 0 ? '<br><span class="description">' . esc_html(sprintf(/* translators: %d: older revisions hidden */ _n('+%d older', '+%d older', $older, 'taxmod-manufacturing'), $older)) . '</span>' : ''),
                    'orders'    => $orderLinks === '' ? '—' : $orderLinks,
                ],
                'texts'   => [
                    'boxes'     => implode(', ', $row['boxes']),
                    'pieces'    => $row['pieces'] === null ? '' : (string) $row['pieces'],
                    'revisions' => implode(', ', $names),
                    'orders'    => implode(', ', array_map(static fn (BuildOrder $o): string => $o->label, $open)),
                ],
                'actions' => (isset($this->boards[$project])
                    ? $this->createAction($project, ProjectOverview::onlyBox($row), true)
                    : ListPage::iconButton(self::ICON_CREATE, self::createWord(), disabled: self::noPlanWord(), primary: true)),
            ];
        }

        return [
            'columns' => [
                ['key' => 'boxes', 'label' => __('Container', 'taxmod-manufacturing'), 'width' => '', 'number' => false],
                ['key' => 'pieces', 'label' => __('Content (pieces)', 'taxmod-manufacturing'), 'width' => '8em', 'number' => true],
                ['key' => 'revisions', 'label' => __('Revisions', 'taxmod-manufacturing'), 'width' => '', 'number' => false],
                ['key' => 'orders', 'label' => __('Open orders', 'taxmod-manufacturing'), 'width' => '', 'number' => false],
            ],
            'rows'    => $rows,
            'create'  => $only === [] ? self::latestSwitch($latest) . $this->createAction() : '',
        ];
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
        // Stefan 01.01.2027 («in die Bereitstellung schieben»): each row, and the ticked rows, go into manufacturing from here.
        $staging   = new RevisionStaging($this->service, array_keys($revisions), array_map(static fn (array $r): int => (int) $r['revision'], array_merge([], ...array_values($revisions))));
        // Stefan 01.01.2027 («Schalter nur neueste Revision anzeigen … soll aktiv sein»): per plan its newest revision and, while
        // that is not released, the newest released one; the switch shows all again, the count says how many are hidden.
        $latest    = ! self::allRevisions();
        $hidden    = 0;

        foreach ($revisions as $project => $list) {
            if ($latest) {
                $all    = count($list);
                $list   = LatestRevisions::keep($list, array_map(static fn (array $r): bool => $staging->isReleased((int) $r['revision']), array_column($list, null, 'revision')));
                $hidden += $all - count($list);
            }

            foreach ($list as $r) {
                $made  = $bare[$r['revision']] ?? 0;
                $page  = ProjectPages::revisionUrl($r['revision']);
                ++$count;
                // Stefan 01.12. «Projektverwaltung im Logistik-Modul»: project and revision open here, never in the model.
                // Stefan 07.12.: the revision leads as the link; on a project's page its own project is no column.
                $cells = [self::linkTo($page, $r['name'])];

                if ($onlyProject === 0) {
                    $cells[] = self::linkTo(ProjectPages::projectUrl($project), $this->projects[$project] ?? '#' . $project);
                }

                $rows .= ListPage::row('taxmod-mf-revisions', (string) $r['revision'], [
                    ...$cells,
                    esc_html($r['board_label']),
                    // Stefan 29.11.: a material opens in the Lager module, never in the model; Stefan 01.01.2027: its number
                    // «M-<id>» instead of «ja», so the board made from the revision is seen and opened from here.
                    $made === 0 ? esc_html__('no', 'taxmod-manufacturing') : BareBoardPage::numberLink($this->service, $made),
                ], trim($staging->rowAction((int) $r['revision'], (int) $project) . ' ' . ListPage::openButton($page) . ($made === 0 && $canMake ? ' ' . ListPage::button(__('Create board material', 'taxmod-manufacturing'), BareBoardPage::pageUrl($r['revision']), attributes: BareBoardPage::NEW_TAB) : '')), '');
            }
        }

        if ($rows === '') {
            $rows = '<tr class="no-items"><td class="colspanchange" colspan="' . ($onlyProject === 0 ? 6 : 5) . '">' . esc_html__('No revisions. A revision is created at a project\'s build plan.', 'taxmod-manufacturing') . '</td></tr>';
        }

        $counted = sprintf(_n('%d revision', '%d revisions', $count, 'taxmod-manufacturing'), $count);
        $counted = $hidden > 0 ? sprintf(/* translators: 1: «3 revisions», 2: number hidden */ __('%1$s (%2$d older hidden)', 'taxmod-manufacturing'), $counted, $hidden) : $counted;

        // Stefan 01.01.2027 («bei den Positionen fehlt die Mehrfachaktion»): the ticks serve «Platinenmaterial erzeugen» for many.
        // Stefan 01.01.2027: and «In Bereitstellung» for many, one order per revision (RevisionStaging).
        return BareBoardPage::bulkNotice($this->service) . RevisionStaging::notice($this->service)
            . self::latestSwitch($latest)
            . Bar::bulk('taxmod-mf-revisions', BareBoardPage::BULK, $canMake ? BareBoardPage::bulkActions() : [], $counted, '', false, RevisionStaging::bulkAsk('taxmod-mf-revisions'), route: BareBoardPage::BULK)
            . Table::list(array_values(array_filter([
            [__('Revision', 'taxmod-manufacturing')],
            $onlyProject === 0 ? [__('Project', 'taxmod-manufacturing')] : null,
            [__('Build plan', 'taxmod-manufacturing')],
            [__('Board', 'taxmod-manufacturing'), '6em'],
        ])), $rows);
    }

    /** Stefan 01.01.2027: «nur neueste Revision» is on unless this address asks for all revisions. */
    private static function allRevisions(): bool
    {
        return isset($_GET[self::ALL_REVISIONS]) && sanitize_key(wp_unslash((string) $_GET[self::ALL_REVISIONS])) === '1';
    }

    /**
     * The switch «Nur neueste Revision» above a revision list: a GET form that reloads the page it stands on — Fertigung's
     * «Revisionen», its project page or the project page of «Entwicklung» — with or without the older revisions.
     */
    private static function latestSwitch(bool $latest): string
    {
        // On the project page of «Entwicklung» this page's render() does not run: the switch brings its own script and style.
        $base = dirname(__DIR__, 3) . '/wp_tax_manufacturing.php';
        wp_enqueue_style('taxmod-mf-page', plugins_url('assets/manufacturing.css', $base), [], (string) TAXMOD_MANUFACTURING_VERSION);
        wp_enqueue_script('taxmod-mf-page', plugins_url('assets/manufacturing.js', $base), [], (string) TAXMOD_MANUFACTURING_VERSION, true);
        $keep = '';

        foreach ((array) wp_unslash($_GET) as $key => $value) {
            $key = sanitize_key((string) $key);

            if ($key === self::ALL_REVISIONS || ! is_scalar($value)) {
                continue;
            }

            $keep .= '<input type="hidden" name="' . esc_attr($key) . '" value="' . esc_attr(sanitize_text_field((string) $value)) . '">';
        }

        // Any change reloads, so the form carries the state it switches to: while on, «alle=1»; while off, nothing (= on again).
        return '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="taxmod-mf-inline taxmod-mf-latest">' . $keep
            . ($latest ? '<input type="hidden" name="' . esc_attr(self::ALL_REVISIONS) . '" value="1">' : '')
            . '<label class="taxmod-toggle">'
            . '<input type="checkbox" class="taxmod-toggle-input"' . ($latest ? ' checked' : '') . '>'
            . \Taxmod\WordPress\Draw\ToggleMarkup::track($latest) . '</label> '
            . '<span>' . esc_html__('Only the newest revision', 'taxmod-manufacturing') . '</span>'
            . '</form>';
    }

    private function pages(): ProjectPages
    {
        return new ProjectPages($this->service, $this);
    }

    /**
     * «Neuer Auftrag» for one project, its box filled in when it has exactly one (D-1325); greyed with its reason for a project without a plan.
     * Stefan 02.01.2027 («den Fehler würde ich erwarten, bevor ich diesen Button drücke … und er landet danach in der Übersichtsliste»): on a
     * revision's page the dialog comes with that revision chosen and a refusal leads back there; a revision not released greys the button
     * with its reason instead of refusing after the dialog.
     */
    private function createFor(int $project, int $revision = 0): string
    {
        if ($project <= 0) {
            return '';
        }

        $this->boards ??= $this->service->boardsOfProjects(array_keys($this->projects ??= $this->service->projects()));

        if (! isset($this->boards[$project])) {
            return ListPage::button(self::createWord(), attributes: ['type' => 'button', 'disabled' => '', 'title' => self::noPlanWord()], icon: self::ICON_CREATE);
        }

        if ($revision > 0 && $this->service->releasedOnly([$revision]) === []) {
            return ListPage::button(self::createWord(), attributes: ['type' => 'button', 'disabled' => '', 'title' => $this->message(ManufacturingError::notReleased($revision))], icon: self::ICON_CREATE);
        }

        $boxes = $this->service->boxesOf($project);

        return $this->createAction($project, count($boxes) === 1 ? (int) array_key_first($boxes) : 0, revision: $revision);
    }

    /** Stefan 05.12.: one word for the action everywhere, in the bar, on a page and on a row. */
    private static function createWord(): string
    {
        return __('New order', 'taxmod-manufacturing');
    }

    /** Stefan 05.12. «Warum fehlt denn da überall neuer Auftrag?»: the button stays, greyed, and says why and where to go. */
    private static function noPlanWord(): string
    {
        return __('No build plan with a revision – first create one under «Revisions», then New order.', 'taxmod-manufacturing');
    }

    /**
     * «Neuer Auftrag»; from a project (D-1325) with its project and its only box filled in. On a project row it is the row's
     * main function: a round blue icon with its word as tooltip (D-1683), its dialog named by the project so rows don't share one.
     */
    private function createAction(int $project = 0, int $box = 0, bool $row = false, string $opener = '', int $revision = 0): string
    {
        $this->projects ??= $this->service->projects();
        $this->boards   ??= $this->service->boardsOfProjects(array_keys($this->projects));
        $projects       = $project > 0 ? array_intersect_key($this->projects, [$project => true]) : $this->projects;

        $suffix = ($project > 0 ? '-p' . $project : '') . ($box > 0 ? '-' . $box : '') . ($revision > 0 ? '-r' . $revision : '');
        $formId = 'taxmod-mf-new-form' . $suffix;
        // Stefan 26.12.2026: «wir produzieren kein Projekt, sondern eine Revision» — the dialog chooses one revision in the standard
        // chooser (D-1488), grouped by project and plan; the project follows from it and is only shown. On a project's row its
        // only plan comes with its newest revision chosen.
        $tree    = $this->service->revisionTree(array_keys(array_intersect_key($projects, $this->boards)));
        $only    = $project > 0 && count($this->boards[$project] ?? []) === 1 ? self::offeredRevision($tree, (int) array_key_first($this->boards[$project])) : null;
        // #447: from a revision's page that revision — but only when the dialog offers it (released); otherwise no «#<id>» (Stefan 02.01.2027).
        $only    = $revision > 0 ? (self::offeredRevision($tree, $revision) === $revision ? $revision : null) : $only;
        // Stefan 02.01.2027: the chosen revision stands as its link with the bin (RecordPick::field href, D-1422 gate).
        $revPick = $only !== null && self::linkedPick()
            ? RecordPick::field('revision', $tree, $only, $formId, false, __('Revision', 'taxmod-manufacturing'), ProjectPages::revisionUrl($only))
            : RecordPick::field('revision', $tree, $only, $formId, false, __('Revision', 'taxmod-manufacturing'));
        $body    = '<div class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Revision', 'taxmod-manufacturing') . '<br>' . $revPick . '</div>'
            . '<label class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Number of pieces', 'taxmod-manufacturing') . '<br>' . ListPage::field(InputKind::Number, 'count', '1', ['min' => 1, 'step' => 1, 'required' => true]) . '</label>';

        // D-1428: «Bestücken» by default; «Kit» packs board and parts for sale.
        if ($this->service->canKit()) {
            $body .= '<div class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Kind', 'taxmod-manufacturing') . '<br>'
                . ListPage::field(InputKind::Choice, 'art', 'fitting', ['choices' => ['fitting' => __('Fit', 'taxmod-manufacturing'), 'kit' => __('Kit (board + parts for sale)', 'taxmod-manufacturing')]]) . '</div>';
        }

        // e2e 14.12. (D-1766): with «Planung überspringen» the order starts in «Bereitstellung», where the head is fixed — so the
        // box is chosen here, its project's only box filled in. Stefan 26.12.2026: the chosen revision shows its project and that
        // project's boxes; hidden parts are disabled, so only the chosen revision's box is sent.
        $shown   = array_intersect_key($this->boards, $projects);
        $boxesOf = $this->service->boxesOfProjects(array_keys($shown));
        $revs    = $this->service->revisionsOfProjects(array_keys($shown));

        foreach ($revs as $owner => $list) {
            foreach ($list as $r) {
                $body .= ListPage::shownBy('revision', (string) $r['revision'], '<div class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Project', 'taxmod-manufacturing') . '<br><strong>'
                    // Stefan 02.01.2027: the project follows from the revision and stands as its link — a new tab keeps the dialog.
                    . '<a href="' . esc_url(ProjectPages::projectUrl($owner)) . '" target="_blank" rel="noopener">' . esc_html($this->projects[$owner] ?? '#' . $owner) . '</a></strong></div>' . $this->boxChoice($owner, $boxesOf[$owner] ?? [], $box));
            }
        }

        // D-1598, Stefan 28.12.2026 («müsste beim Projekt, wenn ich das in Planung gebe, … im Dialog abgefragt werden»): a revision
        // with variants asks which one is built; only the chosen revision's choice is sent (hidden parts are disabled).
        $named = $this->service->revisionVariants();
        $own   = array_filter(array_merge([], ...array_values($revs)), static fn (array $r): bool => ($named[$r['revision']]['variants'] ?? []) !== []);
        $names = $own === [] ? [] : $this->service->variantNames(array_merge(...array_map(static fn (array $r): array => $named[$r['revision']]['variants'], array_values($own))));

        foreach ($own as $r) {
            $variants = $named[$r['revision']]['variants'];
            $choices  = [];

            foreach ($variants as $variant) {
                $choices[(string) $variant] = $names[$variant] ?? '#' . $variant;
            }

            $body .= ListPage::shownBy('revision', (string) $r['revision'], '<div class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Variant', 'taxmod-manufacturing') . '<br>'
                . ListPage::field(InputKind::Choice, self::variantField((int) $r['revision']), (string) $variants[0], ['choices' => $choices]) . '</div>');
        }

        // Stefan 20.12.: the desired date comes with the order; afterwards only «Planung» changes it.
        if ($this->service->structure()->hasField('order_due')) {
            $body .= '<label class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Desired date', 'taxmod-manufacturing') . '<br>'
                . ListPage::field(InputKind::Moment, 'due', '', ['note' => 'date']) . '</label>';
        }

        $body .= $this->hidden(['choosing' => '1'] + ($revision > 0 ? ['from_revision' => (string) $revision] : []));

        return '<form method="post" id="' . esc_attr($formId) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . $this->hidden(['action' => self::ACTION, 'tab' => $this->tab()])
            . ListPage::dialogAction('taxmod-mf-new' . $suffix . ($opener === '' ? '' : '-build'), $opener === '' ? self::createWord() : $opener, __('Create: manufacturing order', 'taxmod-manufacturing'), $body, 'do', 'create', __('Create', 'taxmod-manufacturing'),
                // Earth page run 28.12.: «Kit (Platine + Teile zum Verkauf)» wrapped in the narrow column.
                wide: true, icon: $row ? self::ICON_CREATE : '', tooltip: $row ? __('New manufacturing order for this project', 'taxmod-manufacturing') : '', primary: $row)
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

        // Live 20.12. (Auftrag 138338): with «Planung überspringen» the box is needed here — the order starts past planning.
        $skip = SettingsTab::settings()->skipPlanning && $this->service->structure()->hasValue('order_staging');

        return '<label class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Container', 'taxmod-manufacturing') . '<br>'
            . SelectMarkup::of(self::boxField($project), [0 => __('— no container —', 'taxmod-manufacturing')] + $boxes, (string) $chosen, false)
            . ($skip ? '<br><span class="description">' . esc_html__('Needed: «Skip planning» is on.', 'taxmod-manufacturing') . '</span>' : '') . '</label>';
    }

    /** D-1598: the name of a new order's variant field for one revision ({@see createAction()}). */
    public static function variantField(int $revision): string
    {
        return 'variant_' . $revision;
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
            . '<p><strong>' . esc_html(sprintf(__('Which revision of «%s» should be built?', 'taxmod-manufacturing'), $name)) . '</strong></p>'
            . Bar::buttons([
                // Nacht-Review 12.12. (D-1683): in a bar, so not filled blue.
                ListPage::button(__('Create', 'taxmod-manufacturing')),
                ListPage::button(__('Cancel', 'taxmod-manufacturing'), $this->url(['tab' => $this->tab()])),
            ])
            . $boxes
            . $this->boxChoice($project, $this->service->boxesOf($project))
            . '</form></div>';
    }

    /** D-1308: «Speichern» with the diskette, first in the toolbar above its form. */
    private function saveButton(string $form = ''): string
    {
        // A save that stands in a bar outside its form joins it by `form=` (D-1403: one row).
        return ControlMarkup::button(Control::saving('submit', '1', __('Save', 'taxmod-manufacturing'), __('Save', 'taxmod-manufacturing'), form: $form));
    }

    /** @param array<int, string> $boards newest revision id => label; Stefan 26.12.2026: one revision per order, a single one chosen */
    private function boardBoxes(array $boards): string
    {
        return '<p>' . ListPage::field(InputKind::Choice, 'revision', count($boards) === 1 ? (string) array_key_first($boards) : '', ['choices' => array_map('strval', $boards)]) . '</p>';
    }

    /**
     * D-1475: start or stop, and the time recorded. The server counts; the page only lets the shown time run on.
     */
    private function timerControl(BuildOrder $order, string $form): string
    {
        $runs    = Stopwatch::runs($order);
        $minutes = Stopwatch::minutes($order, ManufacturingService::now());
        $button  = ControlMarkup::button($runs
            ? new Control('do', 'timer_stop', __('Stop time', 'taxmod-manufacturing'), __('Stop time', 'taxmod-manufacturing'), true, false, 'controls-pause', $form)
            : new Control('do', 'timer_start', __('Start time', 'taxmod-manufacturing'), __('Start time', 'taxmod-manufacturing'), true, false, 'controls-play', $form));

        return $button . ' <span class="taxmod-mf-timer" data-taxmod-mf-timer="' . esc_attr($runs ? (string) round($minutes * 60) : '') . '" title="' . esc_attr__('Recorded time (hours:minutes)', 'taxmod-manufacturing') . '">'
            . esc_html(Stopwatch::clock($minutes)) . ' h</span>';
    }

    /** D-1464 «Fehlgeschlagen …»: the plan does not work — the whole order, with what was found. */
    private function failDialog(BuildOrder $order): string
    {
        return $this->dialogForm('failed', $order, __('Failed …', 'taxmod-manufacturing'), __('Failed', 'taxmod-manufacturing'),
            '<label>' . esc_html__('Finding', 'taxmod-manufacturing') . '<br>' . ListPage::field(InputKind::Line, 'finding', '', ['required' => true, 'size' => 40]) . '</label></p>'
            . '<p class="description">' . esc_html__('The build plan does not work. The revision then counts as «Not confirmed». A single piece that does not work is scrap: «Scrap» under Positions. «Resume» takes it back.', 'taxmod-manufacturing'), tooltip: __('The build plan does not work; with a finding.', 'taxmod-manufacturing'));
    }

    /** Stefan 05.12.2026: why a later step is not deleted, and the way to it. */
    private function deleteRefusal(): string
    {
        $name = self::viewLabels();

        return sprintf(__('Deleting only works in «%1$s» or «%2$s»: first back to «%2$s».', 'taxmod-manufacturing'), $name['order_planned'], $name['order_staging']);
    }

    /**
     * Nacht-Review 12.12., A5: the dialog is the action and «Abbrechen», the action blue — it had «Zurück» as the blue button
     * first and no «Abbrechen» (Prüftor 21.11., when the action itself was still called «Abbrechen»).
     */
    private function deleteDialog(BuildOrder $order, string $icon = self::ICON_DELETE, bool $listed = false): string
    {
        if (! SettingsTab::settings()->clearOnDelete) {
            return $this->dialogForm('delete', $order, __('Delete', 'taxmod-manufacturing'), __('Delete order', 'taxmod-manufacturing'),
                esc_html__('The order is deleted, its reservations are cancelled. Whatever already lies in the container stays there. The change number brings the order back, without reservations; those must then be set again.', 'taxmod-manufacturing'), $icon,
                __('Delete order', 'taxmod-manufacturing'), tooltip: __('Delete order; reservations are cancelled.', 'taxmod-manufacturing'));
        }

        // Stefan 27.12.2026: with «Return the container on delete» the parts the order moved in go back first; the order's page
        // lists them (the list rows do not read every order's transfers, CD-7).
        $body = esc_html__('The order is deleted, its reservations are cancelled. First the order\'s transfers into the container are cancelled: the parts go back to the places they came from. Other goods in the container stay. The change number brings the order back, without reservations and without the parts.', 'taxmod-manufacturing');

        return $this->dialogForm('delete', $order, __('Delete', 'taxmod-manufacturing'), __('Delete order', 'taxmod-manufacturing'), $body, $icon,
            __('Put back and delete', 'taxmod-manufacturing'), tooltip: __('Delete order; its parts go back to their places, reservations are cancelled.', 'taxmod-manufacturing'),
            fields: $listed ? $this->putBackList($order) : '');
    }

    /** Stefan 27.12.2026: what «Delete» puts back, thing and pieces, before it is confirmed. */
    private function putBackList(BuildOrder $order): string
    {
        $lines = [];

        foreach ($this->service->openPicks($order->id) as $pick) {
            foreach ($pick['lines'] as $thing => $pieces) {
                if ($pieces > 0.0) {
                    $lines[$thing] = ($lines[$thing] ?? 0.0) + $pieces;
                }
            }
        }

        if ($lines === []) {
            return '<p>' . esc_html__('Nothing was moved into the container for this order; nothing goes back.', 'taxmod-manufacturing') . '</p>';
        }

        $labels = $this->service->labelsOf(array_keys($lines));
        $items  = '';

        foreach ($lines as $thing => $pieces) {
            $items .= '<li>' . esc_html(ListPage::number($pieces)) . ' × ' . esc_html($labels[$thing] ?? '#' . $thing) . '</li>';
        }

        return '<p>' . esc_html__('Goes back to its places:', 'taxmod-manufacturing') . '</p><ul class="taxmod-mf-put-back">' . $items . '</ul>';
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

        return $url === null ? '' : ListPage::button($label, $url, attributes: ['title' => __('Opens the container\'s stock in the stock module; transfer each lot to its place there.', 'taxmod-manufacturing')]);
    }

    private function dialogForm(string $do, BuildOrder $order, string $opener, string $title, string $body, string $icon = '', string $submit = '', string $back = '', string $tooltip = '', string $fields = '', bool $primary = false): string
    {
        // Nacht-Review 12.12. (fertigung-a 27): the confirm button says the action, without the opener's arrow or ellipsis.
        $submit = $submit !== '' ? $submit : trim(str_replace(['←', '→', '…'], '', $opener));

        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="taxmod-mf-inline" ' . self::leaves() . '>' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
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
            'created'   => __('Order created.', 'taxmod-manufacturing'),
            'saved'     => __('Assembly saved.', 'taxmod-manufacturing'),
            'saved_booked'   => __('Assembly saved, consumption booked in stock.', 'taxmod-manufacturing'),
            'saved_unbooked' => __('Assembly saved. The consumption is not booked yet: the stock does not offer the booking yet.', 'taxmod-manufacturing'),
            'box'       => __('Container saved.', 'taxmod-manufacturing'),
            'fitted_one' => __('Position saved.', 'taxmod-manufacturing'),
            'fit_one_empty' => __('No count given, nothing saved.', 'taxmod-manufacturing'),
            'head'      => __('Order saved.', 'taxmod-manufacturing'),
            'options'   => __('Build options saved.', 'taxmod-manufacturing'),
            'readded'   => __('Position added again.', 'taxmod-manufacturing'),
            'stepped_back' => __('One step back.', 'taxmod-manufacturing'),
            'released_all' => __('Reservations released (Storno); the stock is free for others again.', 'taxmod-manufacturing'),
            'release_refused' => __('Reservations not released (only in planning or staging), please open one by one:', 'taxmod-manufacturing'),
            'stepped'      => __('The chosen orders are moved forward.', 'taxmod-manufacturing'),
            'stepped_back_fitted' => __('Already fitted, not moved back; first set the fitting to 0:', 'taxmod-manufacturing'),
            'back_refused'  => __('Not moved back, please open one by one, the reason is at the button:', 'taxmod-manufacturing'),
            'fit_finish_refused' => __('Not put into test (missing part in the container, category for a new material missing, or kit), please open one by one:', 'taxmod-manufacturing'),
            'fit_finish_no_time' => __('Nothing put into test: please give the production time per piece.', 'taxmod-manufacturing'),
            'finish_all_refused' => __('Not finished (positions «later» open or no production goods in), please open one by one:', 'taxmod-manufacturing'),
            'finished_all_bulk'  => __('The marked orders are finished: all open pieces passed and in «Production goods in». Back via «← Back to test».', 'taxmod-manufacturing'),
            'fit_finished'  => __('The marked orders are fully fitted and lie untested on «Test». Back via «← Back to build» while no piece is tested.', 'taxmod-manufacturing'),
            'stepped_short' => __('Not gone into build (missing parts or no container), please open one by one:', 'taxmod-manufacturing'),
            'reordered' => __('Missing items created as demand in purchasing.', 'taxmod-manufacturing'),
            'nothing_missing' => __('Nothing is missing that lies nowhere in stock.', 'taxmod-manufacturing'),
            'nothing_to_withdraw' => __('Nothing withdrawn: no ticked material has demand registered or in a supplier draft. A reserved part is freed with «Lift reservation».', 'taxmod-manufacturing'),
            'withdrawn' => __('Demand withdrawn: registered positions and positions in supplier drafts are removed from purchasing. Ordered items stay.', 'taxmod-manufacturing'),
            'picked'    => __('Ticked parts transferred into the container.', 'taxmod-manufacturing'),
            'nothing_picked' => __('Nothing ticked, nothing booked.', 'taxmod-manufacturing'),
            'whole_pieces' => __('Cutting to length only works in whole pieces, nothing booked.', 'taxmod-manufacturing'),
            // Nacht-Review 12.12. (fertigung-b 5): the way back a finished order really has.
            'closed'    => __('Order completed.', 'taxmod-manufacturing') . ' ' . $this->doneWayBack(),
            'cancelled' => __('Cancelled. «Resume» undoes this.', 'taxmod-manufacturing'),
            'deleted'   => __('Order deleted, reservations cancelled. The change number brings the order back, without reservations.', 'taxmod-manufacturing'),
            'delete_refused' => __('Not deleted, please open one by one, the reason is at the button:', 'taxmod-manufacturing'),
            'reopened'  => __('Resumed.', 'taxmod-manufacturing'),
            // Nacht-Review 12.12., A9: «Wieder aufnehmen» is refused for an order that has not ended.
            'reopen_refused' => __('Not resumed: that only works for cancelled or failed orders. These stay as they are:', 'taxmod-manufacturing'),
            'failed'    => __('Entered as failed; the revision counts as «Not confirmed».', 'taxmod-manufacturing'),
            'staging'   => __('In staging.', 'taxmod-manufacturing'),
            'reserved'  => __('Ticked parts reserved for the order.', 'taxmod-manufacturing'),
            'changed'   => __('Reservation changed.', 'taxmod-manufacturing'),
            'released'  => __('Reservation lifted (cancellation in stock).', 'taxmod-manufacturing'),
            'taken'     => __('Stock taken into the position: «Reserve» or «Transfer» there.', 'taxmod-manufacturing'),
            'rounded'   => __('Round-pin strips reserved for the missing positions.', 'taxmod-manufacturing'),
            'no_round'  => __('No round-pin strip of the same kind in enough quantity in stock.', 'taxmod-manufacturing'),
            'cleared'   => __('Container emptied, everything back to its place.', 'taxmod-manufacturing'),
            'building'  => __('In build.', 'taxmod-manufacturing'),
            'kits_finished' => __('Kits completed: consumption of board and parts booked, kits unchecked on «Test». The order is now in test. Back via «← Back to build» while no kit is checked.', 'taxmod-manufacturing'),
            'finished'      => __('Manufacturing completed: consumption booked, pieces untested on «Test». The order is now in test. Back via «← Back to build» while no piece is tested.', 'taxmod-manufacturing'),
            'kits_part'     => __('Kits partly completed: consumption booked, kits unchecked on «Test». The rest stays in build.', 'taxmod-manufacturing'),
            'finished_part' => __('Partly completed: consumption booked, pieces untested on «Test». The rest stays in build.', 'taxmod-manufacturing'),
            'test_passed'   => __('Test passed entered.', 'taxmod-manufacturing'),
            'test_failed'   => __('Rework entered; the piece waits for rework and a new test.', 'taxmod-manufacturing'),
            'scrapped'      => __('Scrapped (defect/scrap in stock). Back via «Cancel» at the piece.', 'taxmod-manufacturing'),
            // Nacht-Review 12.12. (fertigung-a 26): the Storno stands in the head's row «Ausschuss», not under «Gebucht».
            'scrapped_parts'    => __('Scrap booked (defect/scrap from the container). «Cancel» is in the tab «Scrap».', 'taxmod-manufacturing'),
            'scrapped_replaced' => __('Scrap booked and replacement transferred into the container. «Cancel» in the tab «Scrap» undoes both.', 'taxmod-manufacturing'),
            /* translators: %s: pieces for which no replacement was found in stock */
            'scrapped_short'    => sprintf(__('Scrap booked; no replacement found in stock for %s pieces.', 'taxmod-manufacturing'), ListPage::number((float) DecimalText::typed(sanitize_text_field(wp_unslash((string) ($_GET['ohne'] ?? '0')))))),
            'alternative_remembered' => __('Noted as alternative: the positions with this material now allow it. Undo with «No longer keep as alternative».', 'taxmod-manufacturing'),
            'alternative_forgotten'  => __('No longer kept as alternative.', 'taxmod-manufacturing'),
            'scrap_cancelled'   => __('Scrap cancelled, replacement back to its place.', 'taxmod-manufacturing'),
            'deferred'          => __('Fit later noted. «Done» works without these positions.', 'taxmod-manufacturing'),
            'refilled'          => __('Fitted later: consumption booked for the finished pieces, note removed. Back via «Cancel» in the tab «Later fitting».', 'taxmod-manufacturing'),
            'refill_cancelled'  => __('Later fitting cancelled; the positions are «fit later» again.', 'taxmod-manufacturing'),
            'passed_moved'  => __('Passed: done and transferred to «Production goods in». Back via «← Back to test» at the piece.', 'taxmod-manufacturing'),
            'retested'      => __('Rework done: the piece is back in test, untested.', 'taxmod-manufacturing'),
            'unscrapped'    => __('Scrapping cancelled: the piece is back and stands in «Rework».', 'taxmod-manufacturing'),
            'pick_cancelled' => __('Transfer cancelled: the parts are back at their place.', 'taxmod-manufacturing'),
            'emptied_cancelled' => __('Emptying cancelled: the parts are back in the container.', 'taxmod-manufacturing'),
            'cut_cancelled'  => __('Cut cancelled: the strip is back at its place, the pieces are out of the container.', 'taxmod-manufacturing'),
            'price_recalculated'     => __('Price recalculated: parts at today\'s values, times unchanged, nothing booked.', 'taxmod-manufacturing'),
            'price_still_incomplete' => __('Price recalculated, but still incomplete: at least one consumed lot still has no value per piece.', 'taxmod-manufacturing'),
            'finished_all'  => __('Done: all open pieces passed and transferred to «Production goods in». Back via «← Back to test».', 'taxmod-manufacturing'),
            'back_to_test'  => __('Back to test: the finished pieces lie untested on «Test» again.', 'taxmod-manufacturing'),
            'back_to_build' => __('Back to build: the completion is undone, the parts are back in the container.', 'taxmod-manufacturing'),
            'timer_started' => __('Timing is running.', 'taxmod-manufacturing'),
            'timer_stopped' => __('Timing stopped, time added up.', 'taxmod-manufacturing'),
            'fitting_order' => __('Fitting order saved.', 'taxmod-manufacturing'),
        ][$key = sanitize_key((string) ($_GET['msg'] ?? ''))] ?? '';
        $act  = absint($_GET['act'] ?? 0);

        if ($text !== '' && $act > 0) {
            // Nacht-Review 12.12., A7 (D-1701): the stock refuses the undo of an act that holds a booking (its way back is the
            // Storno or the step back, named in the message) — only an act without a booking promises the change number as way back.
            $text .= ' ' . (in_array($key, self::UNDOABLE, true)
                /* translators: %d: the change number of the modeller (D-1410) */
                ? sprintf(__('Change no. %d, undo under Taxonomy Modeller › Changes.', 'taxmod-manufacturing'), $act)
                /* translators: %d: the change number of the modeller (D-1410) */
                : sprintf(__('Change no. %d.', 'taxmod-manufacturing'), $act));
        }

        // D-1460: the new material named with the systems taken over, linked where they are changed.
        $made = absint($_GET['made'] ?? 0);
        $tail = '';

        if ($text !== '' && $made > 0) {
            $names = array_values(array_intersect_key($this->service->systemChoices(), array_flip(array_map('absint', explode(',', (string) ($_GET['systems'] ?? ''))))));
            $url   = $this->service->stockUrl($made);
            $tail  = ' ' . esc_html($names === [] ? __('Systems: none in the build plan.', 'taxmod-manufacturing') : sprintf(__('Systems taken over: %s.', 'taxmod-manufacturing'), implode(', ', $names)))
                . ($url === null ? '' : ' ' . self::linkTo($url, __('Open new material', 'taxmod-manufacturing')));
        }

        // Stefan 26.12.2026: what a change gave free is named, never silently; undoing the change does not bring it back.
        $unfit = absint($_GET['unfit'] ?? 0);

        if ($text !== '' && $unfit > 0) {
            $lines = ReleasedNote::take();
            $tail .= ' ' . esc_html(sprintf(_n('%d reservation no longer fit and was released (Storno, not undone with the change):', '%d reservations no longer fit and were released (Storno, not undone with the change):', $unfit, 'taxmod-manufacturing'), $unfit)
                . ($lines === [] ? '' : ' ' . implode(', ', $lines) . '.'));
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
            'not_configured'           => sprintf(__('The model lacks %s.', 'taxmod-manufacturing'), $error->detail),
            'not_a_revision'           => sprintf(__('#%s is not a revision of a build plan.', 'taxmod-manufacturing'), $error->detail),
            'shortage_without_reason'  => __('Parts are still missing: please give a reason.', 'taxmod-manufacturing'),
            'no_board_chosen'          => __('No build plan chosen.', 'taxmod-manufacturing'),
            'one_revision_per_order'   => __('An order builds exactly one revision: create one order per revision.', 'taxmod-manufacturing'),
            'project_without_boards'   => __('The project has no build plan with a revision.', 'taxmod-manufacturing'),
            'count_not_positive'       => __('The number of pieces must be a whole number from 1.', 'taxmod-manufacturing'),
            /* translators: %s: the parts the box lacks, «2 × name, …» */
            'short_at_finish'          => sprintf(__('The container lacks for «Done»: %s. First transfer or «Choose from stock», then report done.', 'taxmod-manufacturing'), $error->detail),
            'due_not_date'             => __('The desired date is not a valid date.', 'taxmod-manufacturing'),
            'box_needed_to_skip_planning' => __('«Skip planning» is on: choose a container for the order, or the order has no step to get one in.', 'taxmod-manufacturing'),
            'count_below_done'         => __('The number of pieces must not fall below the finished pieces.', 'taxmod-manufacturing'),
            'unknown_order'            => __('This order does not exist.', 'taxmod-manufacturing'),
            'assembly_not_of_order'    => __('This assembly does not belong to the order.', 'taxmod-manufacturing'),
            'boards_out_of_range'      => __('A piece count lies outside 0 to the number of pieces.', 'taxmod-manufacturing'),
            'pieces_out_of_range'      => __('Fitted lies outside 0 to the demand.', 'taxmod-manufacturing'),
            'done_beyond_fitted'       => __('At most as many pieces can be done as are fully fitted.', 'taxmod-manufacturing'),
            'sparte_needed'            => __('For the first finished piece of this revision please choose the material category.', 'taxmod-manufacturing'),
            /* translators: %s: what was typed */
            'not_a_duration'           => sprintf(__('«%s» is not a time the field understands. Examples: 1:30, 90 min, 1,5 h.', 'taxmod-manufacturing'), $error->detail),
            'not_an_amount'            => __('The production time is missing or is not a time from 0 (e.g. 1:30:00, 90 min or 7,5 for minutes).', 'taxmod-manufacturing'),
            /* translators: %s: the test steps that failed */
            'steps_failed'             => sprintf(__('Not passed: %s. Please enter the piece as «Rework …»; nothing booked.', 'taxmod-manufacturing'), $error->detail),
            'text_needed'              => $error->detail === 'reason' ? __('Please give a reason for scrapping; nothing booked.', 'taxmod-manufacturing') : __('Please enter what was noticed in the test; nothing booked.', 'taxmod-manufacturing'),
            /* translators: %s: asked > ready */
            'not_ready_to_finish'      => sprintf(__('Not that many pieces are fully fitted and open (%s).', 'taxmod-manufacturing'), $error->detail),
            'no_act_bracket'           => __('The completion needs a newer Taxonomy Modeller (one transaction for all bookings); nothing booked.', 'taxmod-manufacturing'),
            'boards_tested'            => __('Back to build only works while no piece is tested and all lie on «Test». First «← Back to test».', 'taxmod-manufacturing'),
            'tests_open'               => __('Only once every piece has passed the test or is scrapped.', 'taxmod-manufacturing'),
            'nothing_selected'         => __('No piece of this order ticked.', 'taxmod-manufacturing'),
            'not_deletable'            => __('Deleting only works in planning or staging: first back to staging.', 'taxmod-manufacturing'),
            'bookings_left'            => __('The order still has its own bookings (consumption, receipt or scrap): first cancel, then delete.', 'taxmod-manufacturing'),
            'stock_refused'            => sprintf(__('The stock refused the booking, nothing saved: %s', 'taxmod-manufacturing'), $error->detail),
            'cut_not_reserved'         => sprintf(/* translators: %s: why the stock refused */ __('Cut to length; the pieces lie in the container, the stock refused the reservation for the position: %s', 'taxmod-manufacturing'), $error->detail),
            'assemblies_not_done'      => __('The order can only be completed once all pieces are done.', 'taxmod-manufacturing'),
            'position_not_on_revision' => __('Only optional positions of the parts list can be left out.', 'taxmod-manufacturing'),
            'no_production_inbound'    => __('No place for «Production goods in» is set in the stock. Please choose one under Settings › Processes › Manufacturing; then «Passed» works.', 'taxmod-manufacturing'),
            'boards_fixed'             => __('Build plans can only be changed while the order is in planning.', 'taxmod-manufacturing'),
            'head_fixed'               => __('A completed order keeps its number of pieces.', 'taxmod-manufacturing'),
            'foreign_variant'          => __('This variant does not belong to the board\'s build plan.', 'taxmod-manufacturing'),
            'not_released'             => __('This revision is not released yet – release it under Entwicklung first.', 'taxmod-manufacturing'),
            'readd_after_use'          => __('Something of this assembly is already consumed; the position can only be added by a later booking.', 'taxmod-manufacturing'),
            'no_step_back'             => __('Back only works while nothing is fitted: first undo the fitting per position (mark positions → «Fitted to 0»).', 'taxmod-manufacturing'),
            'later_after_done'         => __('«Fit later» only works while no piece of this assembly is done yet. First undo the completion.', 'taxmod-manufacturing'),
            /* translators: %s: the open positions, «JP1, JP2» */
            'deferred_undecided'       => sprintf(__('For each open position please choose «Fit later now» or «Not included»: %s. Nothing booked.', 'taxmod-manufacturing'), $error->detail),
            'model_refused'            => sprintf(__('The model refused: %s', 'taxmod-manufacturing'), $error->detail),
            'unknown_status'           => __('Not possible in this step.', 'taxmod-manufacturing'),
            default                    => __('Unknown action.', 'taxmod-manufacturing'),
        };
    }

    /** The step, and «Fehlteile» while an order that went into building with parts missing still lacks some (D-1301). */
    private function stepCell(BuildOrder $order, int $missing): string
    {
        $html = esc_html($this->orderStepLabel($order->step));

        if ($order->step === 'order_building' && $order->shortageReason !== '' && $missing > 0) {
            $html .= ' <strong title="' . esc_attr($order->shortageReason) . '">' . esc_html__('Missing parts', 'taxmod-manufacturing') . '</strong>';
        }

        // Stefan 26.12.2026: an order in planning keeps its reservations, which hold stock for it — the list says so.
        if ($order->step === 'order_planned' && ($this->held[$order->id] ?? 0) > 0) {
            $html .= ' <strong title="' . esc_attr__('Held for this order; free for others only after «Release reservations».', 'taxmod-manufacturing') . '">'
                . esc_html(sprintf(_n('%d reserved', '%d reserved', $this->held[$order->id], 'taxmod-manufacturing'), $this->held[$order->id])) . '</strong>';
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
            'order_planned', 'order_staging', 'order_building', 'order_failed' => $order->step === $tab,
            // Stefan 28.12.2026: «Test» and «Nacharbeit» each show only their own orders, «Endkontrolle» both.
            'order_test'         => $order->step === 'order_test' && ! $this->service->inRework($order->id),
            'order_rework'       => $order->step === 'order_test' && $this->service->inRework($order->id),
            'final_check'        => $order->step === 'order_test',
            'ended'              => in_array($order->step, ['order_done', 'order_failed', 'order_cancelled'], true),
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
        return add_query_arg(self::args($args), admin_url('admin.php'));
    }

    /**
     * The query of an address of this page: the module page and the view's menu point (Earth 22.12.: a GET form that sent
     * page=taxmod-fertigung met «nicht berechtigt»). {@see self::url()} and the forms that load this page ask it.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public static function args(array $args): array
    {
        $view = (string) ($args['tab'] ?? '');

        if (isset(self::VIEWS[$view])) {
            $args['module'] = self::VIEWS[$view];
            unset($args['tab']);
        }

        // The arguments win: a view names its own menu point's slug.
        return array_filter($args + ['page' => 'taxmod-lager-modul', 'module' => self::SLUG], static fn ($v): bool => $v !== '' && $v !== 0);
    }
}
