<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress;

use TaxmodManufacturing\Core\ProductionSettings;
use TaxmodManufacturing\Core\Structure;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;
use TaxmodManufacturing\WordPress\Admin\SettingsTab;

/**
 * Wires the module into WordPress: its page inside the logistics navigation (area «Fertigung», D-1142), the form handlers,
 * and the structure option.
 */
final class Plugin
{
    /** `apply_filters('taxmod_manufacturing_consumables', null)` → {contents, rate, minimum} of the flat consumables per solder joint. */
    public const CONSUMABLES = 'taxmod_manufacturing_consumables';

    /** The orders page's address, owned here so the boot names it without compiling the page (D-1187). */
    public const ORDERS_PAGE = 'taxmod-fertigung';

    /** D-1703: the letter of a build order's number (`F-<record>`), registered with the modeller's kinds of object number. */
    public const ORDER_KIND = 'F';

    public function boot(): void
    {
        // Checked at runtime rather than with «Requires Plugins», for the same reason as the stock module: the modeller lives in
        // a versioned folder on fambach.net.
        add_action('plugins_loaded', [$this, 'bootWhenModellerIsThere']);
    }

    public const STOCK_VERSION = '1.9.14'; // Logistik 1.9.14: the menu «Entwicklung & Fertigung» (D-1871) needs stock #862. Before: Logistik 1.9.0 (2.0): kit filter and building without a box need stock 1.9.0. Before: Logistik 1.0: manufacturing 1.0 runs with stock 1.0 only. Before: 0.64.120.

    /** R9 2.0: from this modeller on a head fact may stand for a head field (wp-taxonomy-modeler#1003); older ones draw both. */
    public const HEAD_FACT_MODELLER = '1.9.7';

    /** F62 (Stefan 28.12.2026, 147524): from this modeller on a step form marked `data-taxmod-leaves` asks before unsaved changes go (wp-taxonomy-modeler#1021); the Prüftor sets the released version. */
    public const LEAVES_MODELLER = '1.9.11';

    /**
     * The oldest modeller this release stands on (U3, W1-07): the gate asks it and the notice names it, so the two cannot drift.
     * A plain string — read before the modeller is loaded, it must name none of its classes (outage of 26.11.2026).
     */
    public const MIN_MODELLER = '1.9.11'; // a tab's `process` and SettingsScreen::TAB_LINES_FILTER (Einstellungen › Prozesse, D-1861); D-1860: taxmod_picture_also (picture mask, wp-taxonomy-modeler#1015). Before 1.9.0: Logistik 1.9.0 (2.0): every logistics module needs Modeller 1.9.0. Before: ListPage::reportDialog (error log of a bulk action, Modeller #936). Before: Logistik 1.0: every logistics module needs Modeller 1.0. Before: Screen::list sections since 0.2.438 (wp-taxonomy-modeler#892). ListPage::dialogOpener since 0.2.437 (#889). TimeEntries::follow + info per entry since 0.2.414 (#832). ListPage::dialogAction(primary:) since 0.2.348 (#203). D-1675: Logistik-Design Teil 1 (Prozessbalken in der Karte, screen.css) since 0.2.320. R12 (D-1661): every button through ListPage::button/iconButton; R1 (D-1501): DecimalText::typed

    /** D-1463: `apply_filters(REVISION_STATUS_FILTER, [], $revisions)` → revision → ['status' => key, 'label' => words]. */
    public const REVISION_STATUS_FILTER = 'taxmod_manufacturing_revision_status';

    /**
     * Stefan 26.12.2026: `apply_filters(RELEASED_FILTER, null, ['revisions' => [ids]])` → the released revisions, answered by the
     * module «Entwicklung»; null (no module, or its switch still off) means every revision, as before. Asked only where a revision
     * is offered or chosen for a new order — existing orders stay valid.
     */
    public const RELEASED_FILTER = 'taxmod_dev_released_revisions';

    /** D-1653: material → what its boards are delivered without, read by the Verkauf. */
    public const NOT_SUPPLIED_FILTER = 'taxmod_manufacturing_not_supplied';

    /** Stock questions: `apply_filters(USAGE_FILTER, null, ['things' => [ids]])` → material → where the projects' parts lists use it. */
    /** Stage 1.4: the stock asks a kit material's content — `apply_filters(KIT_FILTER, null, $thing)` → {revision, content} or null. */
    public const KIT_FILTER = 'taxmod_stock_kit';

    public const USAGE_FILTER = 'taxmod_manufacturing_usage_of';

    /** N25: `apply_filters(BOARDS_NAMED_FILTER, null, ['title' => line])` → the bare boards of the revisions an order line names. */
    public const BOARDS_NAMED_FILTER = 'taxmod_mf_boards_named';

    public function bootWhenModellerIsThere(): void
    {
        // The one door into the model (D-1186), its bracket for one act over several bookings (D-1419) and the shared page blocks button/iconButton/money (D-1500, 0.2.172). D-1501: fields through ListPage::field, 0.2.175.
        // Asked by version, not by loading the classes (D-1422).
        if (! class_exists(\Taxmod\WordPress\Plugin::class, false) || version_compare(\Taxmod\WordPress\Plugin::VERSION, self::MIN_MODELLER, '<')) {
            add_action('admin_notices', static function (): void {
                echo '<div class="notice notice-error"><p>' . esc_html(sprintf(/* translators: %s: oldest supported Taxonomy Modeller version */ __('Taxmod Manufacturing needs the active Taxonomy Modeller %s or newer.', 'taxmod-manufacturing'), self::MIN_MODELLER)) . '</p></div>';
            });

            return;
        }

        // D-1632: the right «Fertigung» and its role are this module's, not the modeller's.
        ManufacturingRights::boot();
        // On admin_init and rest_api_init, where settings are saved, not on every page view (D-1187).
        add_action('admin_init', [$this, 'registerSettings']);
        add_action('rest_api_init', [$this, 'registerSettings']);
        // D-1305: the tab «Produktion» on Taxonomy Modeller › Configuration.
        add_filter('taxmod_config_tabs', [SettingsTab::class, 'register']);
        // Prüftor 28.12.2026: the pointer to the place «Test» after the stock's lines (priority 10), so it ends the page.
        add_filter('taxmod_config_tab_lines', [SettingsTab::class, 'testPlaceLine'], 20, 2);
        // Stefan 06.12.2026: what the flat consumables cover, for the offer text of the sale (placeholder {verbrauch_inhalt}).
        add_filter(self::CONSUMABLES, static fn (mixed $given): array => ['contents' => SettingsTab::settings()->consumables, 'rate' => SettingsTab::settings()->jointRate, 'minimum' => SettingsTab::settings()->jointMinimum]);
        // D-1085: a module's page opens inside the logistics frame; the stock module draws the navigation.
        add_filter('taxmod_logistics_pages', static function (mixed $pages): array {
            $pages  = is_array($pages) ? $pages : [];
            // His word 2026-11-14: one menu point per arrow of the process bar, in its order, named like the arrow.
            // Stefan 28.12.2026: «Entwicklung › Projekte, Revisionen» and «Fertigung › Planung … Abgeschlossen»; a group's head
            // (Fertigung, Endkontrolle, Abgeschlossen) opens the list of all its states, the stock draws it as the group's link.
            $labels = OrdersPage::viewLabels();
            $paths  = OrdersPage::menuPaths();
            $fails  = (new ManufacturingService())->canFail();
            // The module «Entwicklung» shows the projects; Fertigung's own list stays only while it does not answer.
            $hidden = self::developmentProjects() !== null;
            $order  = ['boxes' => 15, 'revisions' => 20, 'all' => 30, 'order_planned' => 31, 'order_staging' => 32, 'order_building' => 33, 'final_check' => 34,
                'order_test' => 35, 'order_rework' => 36, 'ended' => 37, 'order_done' => 38, 'order_failed' => 39, 'cancelled' => 40];

            foreach ($order as $view => $position) {
                if ($view === 'order_failed' && ! $fails) {
                    continue;
                }

                // Prozesse bündeln (Lager #859): a start page may be chosen. Stefan 02.01.2027: without one the area opens its
                // overview ({@see Admin\AreaBoard}), no longer «Bereitstellung» — where the modeller has no picture cards yet, it still does.
                $pages[] = ['slug' => OrdersPage::VIEWS[$view], 'label' => $labels[$view], 'area' => 'production', 'path' => $paths[$view], 'position' => $position,
                    'head' => in_array($view, OrdersPage::HEADS, true), 'hidden' => $view === 'boxes' && $hidden,
                    'capability' => \TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE, 'opens_area' => $view === 'order_staging' && ! Admin\AreaBoard::available(), 'render' => static fn (): string => (new OrdersPage())->render()];
            }

            return Admin\FittingSequencePage::logisticsPage(Admin\MadeMaterialPage::logisticsPage(Admin\BareBoardPage::logisticsPage($pages)));
        });

        // Stefan 04.12.2026: a build order's steps over MCP (OrderAbility), the same service as the page's buttons.
        add_action('wp_abilities_api_init', static fn () => (new OrderAbility())->register());
        // Stage 1.4: bought kits marked as art «Kit» (dry run first).
        add_action('wp_abilities_api_init', static fn () => (new KitAbility())->register());

        // Stefan 02.01.2027: the overview of «Entwicklung & Fertigung» — opened last, changed last (Lager AREA_BOARD).
        add_filter('taxmod_logistics_area_board', [Admin\AreaBoard::class, 'forArea'], 10, 2);
        // D-1483, Stefan 21.11. 15:08 «das Auge … sollte zum fachlichen Ziel springen»: a build order's link opens its own page.
        // Stefan 05.12.: before the stock module's catch-all «Datensatz» page (D-1666), so a plan never leaves Fertigung.
        add_filter('taxmod_record_home', [self::class, 'recordHome'], 5, 4);
        // N2 (2.0): the logistics search finds build orders by name or by their number «F-<record>».
        add_filter('taxmod_logistics_search', [self::class, 'searchHits'], 10, 2);
        // Stefan 02.01.2027 «neue Projektbox im Fertigungsauftrag wird nicht gleich dem Gebinde zugeordnet»: the box created from
        // an order's «+» becomes its box at once.
        add_action('taxmod_stock_project_box_created', [self::class, 'takeNewBox'], 10, 3);
        // Stefan 07.12. «beim Wareneingang … direkt in die Projektbox»: the box of a build order, for what was bought for it.
        add_filter('taxmod_stock_reference_box', static fn (mixed $box, mixed $reference): int => (int) $box > 0 ? (int) $box : (new ManufacturingService())->boxOf((int) $reference), 10, 2);
        // D-1703: a build order's number is «F-<record>» on every screen and in the scan; the scan opens the order.
        // D-1705: the list «Nummernkreise» names the module of this letter.
        add_filter('taxmod_label_kind_details', static fn (mixed $details): array => (is_array($details) ? $details : []) + [self::ORDER_KIND => ['module' => __('Manufacturing', 'taxmod-manufacturing'), 'printed' => false]]);
        add_filter('taxmod_label_kinds', static fn (mixed $kinds): array => (is_array($kinds) ? $kinds : []) + [self::ORDER_KIND => __('Manufacturing order', 'taxmod-manufacturing')]);
        add_filter('taxmod_scan_links', static fn (mixed $links, mixed $kind, mixed $record): array => (is_array($links) ? $links : [])
            + ($kind === self::ORDER_KIND && (int) $record > 0 ? [__('Open order', 'taxmod-manufacturing') => (new OrdersPage())->url(['auftrag' => (int) $record])] : []), 10, 3);

        // D-1572, D-1600: the pages behind «Platinenmaterial / Fertigmaterial / Kit-Material erzeugen» on a revision's page.
        Admin\BareBoardPage::boot();
        Admin\MadeMaterialPage::boot();
        // Stefan 26.12.2026: «Nach Bestückung sortieren» — the parts list is the one fitting order.
        Admin\FittingSequencePage::boot();

        // D-1629: the order fields' times move to the modeller's time entries once, on the first admin page after both are there.
        // ⚠️ *Only for somebody who may manufacture (CD-5): an anonymous admin-ajax heartbeat runs admin_init too, and wrote the acts without
        // a user (Prüftor 01.12.).*
        add_action('admin_init', static function (): void {
            if (current_user_can(ManufacturingRights::MANUFACTURE) && get_option(ManufacturingService::TIMES_MOVED_OPTION, '') === '' && class_exists(\Taxmod\WordPress\TimeEntries::class) && \Taxmod\WordPress\TimeEntries::exists()) {
                self::unlessModelNotReady(static fn () => (new ManufacturingService())->moveTimesToEntries());
            }
        });

        // D-1763: the fitted counts stored as boards become parts once, on the first admin page of someone who may manufacture (CD-5).
        add_action('admin_init', static function (): void {
            if (current_user_can(ManufacturingRights::MANUFACTURE) && get_option(ManufacturingService::PIECES_OPTION, '') === '') {
                self::unlessModelNotReady(static fn () => (new ManufacturingService())->migrateFittedToPieces());
            }
        });

        // Stefan 28.12.2026: «Projekte» left Fertigung — old links and bookmarks of the bare page and of its old views lead on.
        add_action('admin_init', [self::class, 'leadOldLinks']);

        // e2e 20.12.: an order's page marks the menu point of its step (his report 16.11.) — also when opened by a link that names
        // another view (an order that skipped planning showed «In Planung» marked). Only a plain GET of an order's page, one read.
        add_action('admin_init', static function (): void {
            if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || ($_GET['page'] ?? '') !== 'taxmod-lager-modul' || absint($_GET['auftrag'] ?? 0) <= 0
                || ! current_user_can(ManufacturingRights::MANUFACTURE)) {
                return;
            }

            $module = sanitize_key((string) ($_GET['module'] ?? ''));

            if (! in_array($module, OrdersPage::VIEWS, true)) {
                return;
            }

            try {
                $service = new ManufacturingService();
                $step    = $service->derived([$service->order(absint($_GET['auftrag']))])[0]->step;
            } catch (\Throwable) {
                return;
            }

            $view = match (true) {
                $step === 'order_cancelled'                                     => 'cancelled',
                // Stefan 28.12.2026: «Nacharbeit» is a menu point of its own under «Endkontrolle».
                in_array($step, ['order_rework', 'order_test'], true) && $service->inRework(absint($_GET['auftrag'])) => 'order_rework',
                $step === 'order_rework'                                        => 'order_test',
                default                                                         => $step,
            };
            $want = OrdersPage::VIEWS[$view] ?? null;

            if ($want !== null && $want !== $module) {
                wp_safe_redirect(add_query_arg('module', $want));
                exit;
            }
        });

        // D-1629: the modeller's time entries ask the module which kind of time an order takes now, and which rows its block shows.
        add_filter('taxmod_record_status', static fn (mixed $given, mixed $record): mixed => (new ManufacturingService())->recordStatus($given, (int) $record), 10, 2);
        add_filter('taxmod_time_kinds', static fn (mixed $given, mixed $record): mixed => (new ManufacturingService())->timeKinds($given, (int) $record), 10, 2);
        add_filter('taxmod_time_entry_editable', static fn (mixed $given, mixed $record): mixed => (new ManufacturingService())->timeEntryEditable($given, (int) $record), 10, 2);
        add_action('taxmod_time_entry_changed', static fn (mixed $record): mixed => (new ManufacturingService())->repriceFromTimes((int) $record), 10, 1);

        // D-1612: the modeller's ▶/⏸ event asks the module whether its clock may run now.
        add_filter('taxmod_stopwatch_allowed', static fn (mixed $given, mixed $record, mixed $field): mixed => (new ManufacturingService())->stopwatchAllowed($given, (int) $record, (int) $field), 10, 3);

        // Platinen-Regel (Stefan 2026-12-22): a picture of the bare board belongs on the revision and on the bare board material —
        // the Modeller's picture mask offers the other one as a tick (wp-taxonomy-modeler#1015, `taxmod_picture_also`).
        add_filter('taxmod_picture_also', static fn (mixed $also, mixed $record): array => (new ManufacturingService())->pictureAlso(is_array($also) ? $also : [], (int) $record), 10, 2);

        // Stefan 26.12.2026: the module «Entwicklung» shows a project's plans and revisions and links back to the pages here.
        add_filter(Admin\ProjectPages::PROJECTS_PARTS_FILTER, static fn (mixed $given, mixed $projects = []): mixed => is_array($given) || ! current_user_can(ManufacturingRights::MANUFACTURE) ? $given
            : (new Admin\OrdersPage())->projectPartsOf(array_values(array_filter(array_map('absint', (array) $projects)))), 10, 2);
        add_filter(Admin\ProjectPages::PROJECT_PARTS_FILTER, static fn (mixed $given, mixed $project): mixed => is_array($given) ? $given : Admin\ProjectPages::partsOf(new ManufacturingService(), (int) $project), 10, 2);

        // Konzept Entwicklung §Fazit: per board of a revision what the last completion cost and how long it took, for the post's «Fazit».
        // Stefan 2026-12-30: the project's original page and repository among a revision's «Quellen» in the record view (modeller).
        // Stefan 01.01.2027 («Platine bei JLCPCB bestellen»): a bare board's line in a demand or an order offers its Gerber zip.
        add_filter('taxmod_board_order_line', static fn (mixed $parts, mixed $revision): array => [...(is_array($parts) ? $parts : []), ...(new ManufacturingService())->gerberLinks((int) $revision)], 10, 2);
        add_filter('taxmod_record_view_sources', static fn (mixed $rows, mixed $record): array => [...(is_array($rows) ? $rows : []), ...(new ManufacturingService())->projectSourceRows((int) $record)], 10, 2);
        add_filter(Admin\ProjectPages::REVISION_FACTS_FILTER, static fn (mixed $given, mixed $revision): mixed => is_array($given) ? $given : (new ManufacturingService())->revisionFacts((int) $revision), 10, 2);
        add_filter(Admin\ProjectPages::REVISION_NAMES_FILTER, static fn (mixed $given, mixed $revisions = []): mixed => is_array($given) || ! is_array($revisions) ? $given : (new ManufacturingService())->revisionNames(array_values(array_filter(array_map('intval', $revisions)))), 10, 2);

        // Stefan 2027-01-01: the old hand-kept «Status» of a revision is not drawn in its form; the head shows the derived one.
        add_filter('taxmod_claimed_fields', [Admin\ProjectPages::class, 'claimedFields'], 10, 3);

        // D-1463: a revision's status, derived from its orders when asked — for the post blocks (D-1466) and other modules.
        add_filter(self::REVISION_STATUS_FILTER, static fn (mixed $given, mixed $revisions): array => (new ManufacturingService())->revisionStatuses(array_values(array_filter(array_map('intval', (array) $revisions)))), 10, 2);

        // D-1653: what boards of a material are delivered without, for the Verkauf — `apply_filters(NOT_SUPPLIED_FILTER, null, ['materials' => [ids]])`.
        add_filter(self::NOT_SUPPLIED_FILTER, static fn (mixed $given, mixed $args): mixed => is_array($given) ? $given
            : (new ManufacturingService())->notSuppliedOf(array_values(array_filter(array_map('absint', (array) (is_array($args) ? ($args['materials'] ?? []) : []))))), 10, 2);

        // Stage 1.4, Frage 5 (Stefan 23.12. «… das ist wichtig»): every kit looks alike in the stock — a kit material of a
        // revision answers its content from the revision's parts list and board (L4), for the stock's «Kit» view.
        add_filter(self::KIT_FILTER, static fn (mixed $given, mixed $thing): mixed => is_array($given) ? $given : (new ManufacturingService())->kitContentOf((int) $thing), 10, 2);

        // Stefan 19.12.2026 (stock questions): the stock asks where the projects' parts lists use a material.
        add_filter(self::USAGE_FILTER, static fn (mixed $given, mixed $args): mixed => is_array($given) ? $given
            : (new ManufacturingService())->usageOf(array_values(array_filter(array_map('absint', (array) (is_array($args) ? ($args['things'] ?? []) : []))))), 10, 2);

        // N25 (2.0, assumption): the stock proposes the bare board of the revision a JLCPCB line names — proposal only.
        add_filter(self::BOARDS_NAMED_FILTER, static fn (mixed $given, mixed $args): mixed => is_array($given) ? $given
            : (new ManufacturingService())->boardsNamed((string) (is_array($args) ? ($args['title'] ?? '') : '')), 10, 2);

        // ⚠️ *Only where admin-post.php answers: `OrdersPage::ACTIONS` alone compiled the orders page on every page view (D-1187).*
        if (self::handlesAdminActions()) {
            // Stefan 26.12.: the step-by-step fitting's assembly plan, a document of its own — read only, no booking.
            add_action('admin_post_' . Admin\AssemblyPlanEndpoint::ACTION, static fn () => Admin\AssemblyPlanEndpoint::serve());

            foreach (OrdersPage::ACTIONS as $action) {
                // D-1147: a manufacturing step books through the stock, so it waits for the stock's other bookings like they wait for each other.
                add_action('admin_post_' . $action, static fn () => class_exists(\TaxmodStock\WordPress\Plugin::class) && method_exists(\TaxmodStock\WordPress\Plugin::class, 'serially')
                    ? \TaxmodStock\WordPress\Plugin::serially(static fn () => (new OrdersPage())->handle($action))
                    : (new OrdersPage())->handle($action));
            }
        }

        // D-1433, the gate 18.11.: one way only — the boards' statuses need the stock's whole-lot moves (Lager 0.64.120).
        if (! defined('TAXMOD_STOCK_VERSION') || version_compare((string) TAXMOD_STOCK_VERSION, self::STOCK_VERSION, '<')) {
            add_action('admin_notices', static function (): void {
                /* translators: %s: the stock module's least version */
                echo '<div class="notice notice-error"><p>' . esc_html(sprintf(__('Taxmod Manufacturing needs the active Taxmod Stock %s or newer.', 'taxmod-manufacturing'), self::STOCK_VERSION)) . '</p></div>';
            });
        }
    }

    /**
     * Earth-e2e 18.12. (update to Modeller 0.2.414): while the model answered «not ready», a migration on `admin_init` threw and every
     * admin page was a fatal error. Now a refusal of the model is a notice; the migration has written nothing and runs again on the next
     * admin page, once the model is ready.
     *
     * @param callable(): mixed $migration
     */
    private static function unlessModelNotReady(callable $migration): void
    {
        try {
            $migration();
        } catch (\TaxmodManufacturing\Core\ManufacturingError $refused) {
            add_action('admin_notices', static function () use ($refused): void {
                /* translators: %s: the model's answer */
                echo '<div class="notice notice-warning"><p>' . esc_html(sprintf(__('Taxmod Manufacturing: the model is not ready, the update of the orders waits until it is. %s', 'taxmod-manufacturing'), $refused->getMessage())) . '</p></div>';
            });
        }
    }

    /** The modeller's answer whether admin-post.php or admin-ajax.php serve this request; an older modeller wires always (D-1187). */
    private static function handlesAdminActions(): bool
    {
        return ! method_exists(\Taxmod\WordPress\Plugin::class, 'handlesAdminActions') || \Taxmod\WordPress\Plugin::handlesAdminActions();
    }

    /** The structure ids, settable over REST (/wp/v2/settings) right after the model change is applied. */
    public function registerSettings(): void
    {
        $group = static fn (): array => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']];

        register_setting('taxmod_manufacturing', ManufacturingService::STRUCTURE, [
            'type'              => 'object',
            'default'           => [],
            'sanitize_callback' => static fn ($value): array => Structure::fromArray(is_array($value) ? $value : [])->toArray(),
            'show_in_rest'      => ['schema' => ['type' => 'object', 'properties' => ['nodes' => $group(), 'fields' => $group(), 'values' => $group()]]],
        ]);

        // D-1305/D-1397: the tab «Produktion», settable over REST like the structure, so the upload can set it.
        register_setting('taxmod_manufacturing', SettingsTab::OPTION, [
            'type'              => 'object',
            'default'           => [],
            'sanitize_callback' => static fn ($value): array => ProductionSettings::fromArray(is_array($value) ? $value : [])->toArray(),
            'show_in_rest'      => ['schema' => ['type' => 'object', 'properties' => [
                'deadlines' => ['type' => 'object', 'additionalProperties' => ['type' => 'integer']],
                'label'     => ['type' => 'integer'],
                'wage'      => ['type' => 'number'],
                'setup'     => ['type' => 'number'],
                'joint_rate'    => ['type' => 'number'],
                'joint_minimum' => ['type' => 'number'],
                'consumables'   => ['type' => 'string'],
            ]]],
        ]);
    }

    /** @var array{project: array<int, true>, board: array<int, true>, board_revision: array<int, true>}|null the records Fertigung owns, read once per request (CD-7) */
    private static ?array $owned = null;

    /**
     * D-1483: `(?string $url, int $record, int $node, int $own)` — a build order, a project, a plan and a revision open on
     * Fertigung's own pages; another module's answer stays.
     *
     * Stefan 05.12. «Absprung … nach Revision geht in den Taxonomie»: `$node` is the node a field points to, which need not be the
     * record's own (a revision under «Platinen», a project in a sub-node); so the record's own node counts too, and failing both,
     * whether Fertigung holds the record at all.
     */
    public static function recordHome(mixed $url, mixed $record, mixed $node, mixed $own = 0): mixed
    {
        // mixed: a WordPress filter passes whatever the previous callback returned.
        if (is_string($url) && $url !== '' || (int) $record <= 0) {
            return $url;
        }

        $service   = new ManufacturingService();
        $structure = $service->structure();
        $record    = (int) $record;
        $is        = static fn (string $key): bool => $structure->hasNode($key) && in_array($structure->node($key), [(int) $node, (int) $own], true);
        $kind      = match (true) {
            $is('order')          => 'order',
            $is('project')        => 'project',
            $is('board')          => 'board',
            $is('board_revision') => 'board_revision',
            default               => self::ownedKind($service, $record),
        };

        // Stefan 01.12. «Projektverwaltung im Logistik-Modul»: a project and a revision open on Fertigung's own pages.
        // Stefan 05.12. «Absprungpunkt … geht in die Taxonomie»: a plan (Bauplan) opens its project, where its revisions are listed.
        return match ($kind) {
            'order'          => (new OrdersPage())->url(['auftrag' => $record]),
            'project'        => Admin\ProjectPages::projectUrl($record),
            'board'          => self::boardHome($service->projectOfBoard($record)),
            'board_revision' => Admin\ProjectPages::revisionUrl($record),
            default          => $url,
        };
    }

    /** A plan's page is its project's; a plan no project lists opens the list of all revisions. */
    private static function boardHome(int $project): string
    {
        return $project > 0 ? Admin\ProjectPages::projectUrl($project) : (new OrdersPage())->url(['tab' => 'revisions']);
    }

    /** Which of Fertigung's kinds a record is, from its own tables; '' for a record Fertigung does not hold. */
    private static function ownedKind(ManufacturingService $service, int $record): string
    {
        if (self::$owned === null) {
            $s      = $service->structure();
            $owned  = ['project' => [], 'board' => [], 'board_revision' => []];

            if ($s->missing() === []) {
                $owned['project'] = array_fill_keys($service->table('project')->ids(), true);
                $boards           = $service->table('board');

                foreach ($boards->ids() as $board) {
                    $owned['board'][$board] = true;

                    foreach ($boards->all($board, $s->field('board_revisions')) as $revision) {
                        $owned['board_revision'][(int) $revision] = true;
                    }
                }
            }

            self::$owned = $owned;
        }

        foreach (self::$owned as $kind => $ids) {
            if (isset($ids[$record])) {
                return $kind;
            }
        }

        return '';
    }
    /**
     * N2 (2.0): build orders whose name holds every word of the search, or whose number is «F-<record>»; each opens its page.
     *
     * @return list<array{group: string, label: string, url: string}>
     */
    public static function searchHits(mixed $hits, mixed $term): array
    {
        $hits = is_array($hits) ? $hits : [];
        $term = mb_strtolower(trim((string) $term));

        if ($term === '' || ! class_exists(\TaxmodStock\WordPress\Admin\RecordPage::class) || ! current_user_can(ManufacturingRights::MANUFACTURE)) {
            return $hits;
        }

        try {
            $service = new ManufacturingService();
            $labels  = $service->labelsOf($service->table('order')->ids());
        } catch (\Throwable) {
            return $hits;
        }

        $number = preg_match('/^' . self::ORDER_KIND . '-?([1-9][0-9]*)$/i', $term, $m) === 1 ? (int) $m[1] : 0;
        $words  = array_values(array_filter(preg_split('/\s+/', $term) ?: []));
        $found  = 0;

        foreach ($labels as $order => $label) {
            $text = mb_strtolower($label);

            if ($order === $number || array_filter($words, static fn (string $word): bool => ! str_contains($text, $word)) === []) {
                $hits[] = ['group' => __('Manufacturing orders', 'taxmod-manufacturing'), 'label' => self::ORDER_KIND . '-' . $order . ' ' . $label, 'url' => \TaxmodStock\WordPress\Admin\RecordPage::url((int) $order)];

                if (++$found >= 30) {
                    break;
                }
            }
        }

        return $hits;
    }

    /**
     * The list of projects of the module «Entwicklung», or null while it does not answer (not installed, model missing, no right).
     */
    public static function developmentProjects(int $project = 0): ?string
    {
        $url = apply_filters(Admin\ProjectPages::PROJECT_URL_FILTER, null, $project);

        if (! is_string($url) || $url === '') {
            return null;
        }

        return $project > 0 ? $url : remove_query_arg('projekt', $url);
    }

    /**
     * Stefan 28.12.2026: the bare page `module=taxmod-fertigung` was «Projekte»; it now leads to the projects of «Entwicklung», and an
     * old view named by `tab` (`all`, `done`, `open` …) to its own menu point. An order's page stays (its step marks the point).
     */
    public static function leadOldLinks(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET' || ($_GET['page'] ?? '') !== 'taxmod-lager-modul' || absint($_GET['auftrag'] ?? 0) > 0
            || sanitize_key((string) ($_GET['module'] ?? '')) !== OrdersPage::SLUG || ! current_user_can(ManufacturingRights::MANUFACTURE)) {
            return;
        }

        $tab  = sanitize_key((string) ($_GET['tab'] ?? ''));
        $view = match ($tab) {
            'open'  => 'all',
            'done'  => 'order_done',
            default => $tab,
        };

        if ($view !== '' && $view !== 'boxes') {
            if (isset(OrdersPage::VIEWS[$view])) {
                wp_safe_redirect(add_query_arg('module', OrdersPage::VIEWS[$view], remove_query_arg('tab')));
                exit;
            }

            return;
        }

        $target = self::developmentProjects(absint($_GET['projekt'] ?? 0));

        if ($target !== null) {
            wp_safe_redirect($target);
            exit;
        }
    }

    /**
     * Stefan 02.01.2027: the stock created «Neue Projektbox» opened in an order (context «order:<id>»); while the order may
     * still choose its box (planning, or «Bereitstellung» without one) and the box belongs to its project, it becomes its box.
     */
    public static function takeNewBox(mixed $place, mixed $project, mixed $context): void
    {
        if (! is_string($context) || preg_match('/^order:(\d+)$/', $context, $m) !== 1 || (int) $place <= 0
            || ! current_user_can(ManufacturingRights::MANUFACTURE)) {
            return;
        }

        $service = new ManufacturingService();

        try {
            $order = $service->order((int) $m[1]);
        } catch (\TaxmodManufacturing\Core\ManufacturingError) {
            return;
        }

        $open = $order->step === 'order_planned' || ($order->step === 'order_staging' && $order->box === null);

        if ($open && $order->project === (int) $project) {
            $service->setBox($order->id, (int) $place);
        }
    }

}
