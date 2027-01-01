<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;
use TaxmodManufacturing\Core\ProjectLinks;
use TaxmodManufacturing\WordPress\ManufacturingService;

/**
 * Stefan 01.12. «Projektverwaltung im Logistik-Modul»: one project and one revision on Fertigung's own pages — the record kept in
 * the modeller's editor (D-1025), the process buttons in its one toolbar (D-1308), never at the record in the model.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/fertigung/konzept.md
 */
final class ProjectPages
{
    /**
     * `fn (array $actions, int $revision): array` — where another module offers an act on a board revision (JLCPCB «nachbestellen»),
     * each `['label' => string, 'url' => string, 'title' => ?string, 'new_tab' => ?bool]`. Drawn on the revision's page only.
     */
    public const REVISION_ACTIONS_FILTER = 'taxmod_mf_revision_actions';

    /** `apply_filters(REVISION_HEAD_FILTER, [], $revision)` → more facts for the revision's head: list of [label, escaped HTML, relation id]. */
    public const REVISION_HEAD_FILTER = 'taxmod_mf_revision_head';

    public function __construct(private readonly ManufacturingService $service, private readonly OrdersPage $orders)
    {
    }

    public static function revisionUrl(int $revision): string
    {
        return (new OrdersPage())->url(['tab' => 'revisions', 'revision' => $revision]);
    }

    /**
     * Stefan 26.12.2026 (one project page, nothing kept twice): with the module «Entwicklung» active a project opens its page
     * there — `apply_filters(PROJECT_URL_FILTER, null, $project)`; `$own` names Fertigung's page itself (boxes and orders).
     */
    public static function projectUrl(int $project, bool $own = false): string
    {
        $other = $own ? null : apply_filters(self::PROJECT_URL_FILTER, null, $project);

        return is_string($other) && $other !== '' ? $other : (new OrdersPage())->url(['tab' => 'boxes', 'projekt' => $project]);
    }

    /** `apply_filters(PROJECT_URL_FILTER, null, $project)` → the project's page of the module «Entwicklung», or null. */
    public const PROJECT_URL_FILTER = 'taxmod_dev_project_url';

    /**
     * `apply_filters(PROJECT_PARTS_FILTER, null, $project)` → what the manufacturing holds of a project, for the page of the module
     * «Entwicklung»: Fertigung's own project page and each revision with its page (the revision page stays here).
     */
    public const PROJECT_PARTS_FILTER = 'taxmod_mf_project_parts';

    /**
     * `apply_filters(PROJECTS_PARTS_FILTER, null, $projects)` → what «Projekte» shows of each project beside its name — containers,
     * their content, revisions, open orders — and «Neuer Auftrag» per project and for the bar ({@see OrdersPage::projectPartsOf()}),
     * for the project list and page of the module «Entwicklung» (Stefan 28.12.2026: projects belong to «Entwicklung»).
     */
    public const PROJECTS_PARTS_FILTER = 'taxmod_mf_projects_parts';

    /**
     * `apply_filters(REVISION_FACTS_FILTER, null, $revision)` → `['price' => ?float, 'minutes' => ?float]`: per board, the last
     * completion's frozen price and working minutes (D-1425), for the «Fazit» of the module «Entwicklung»; null without a completion.
     */
    public const REVISION_FACTS_FILTER = 'taxmod_mf_revision_facts';

    /**
     * `apply_filters(REVISION_NAMES_FILTER, null, $revisions)` → revision id → its one name with its number ({@see \TaxmodManufacturing\Core\RevisionName},
     * Stefan 01.01.2027), for modules that name revisions (Entwicklung: post, release); null without this module.
     */
    public const REVISION_NAMES_FILTER = 'taxmod_mf_revision_names';

    /** @return array{url: string, revisions: list<array{label: string, url: string}>} */
    public static function partsOf(ManufacturingService $service, int $project): array
    {
        $revisions = [];

        foreach ($service->revisionsOfProjects([$project])[$project] ?? [] as $r) {
            $revisions[] = ['label' => $r['name'], 'url' => self::revisionUrl($r['revision'])];
        }

        return ['url' => self::projectUrl($project, true), 'revisions' => $revisions];
    }

    /**
     * The revision's head, its process buttons and its record — with the parts list — in the modeller's editor, as the parts of the
     * modeller's record page (D-1665, D-1675).
     *
     * @return array<string, mixed>
     */
    public function revision(int $revision, string $createAction): array
    {
        $board   = $this->service->boardsOfRevisions([$revision])[$revision] ?? 0;
        $project = $this->service->projectOfBoard($board);
        $name    = $this->service->revisionName($revision);
        $back    = $project > 0 ? self::projectUrl($project) : $this->orders->url(['tab' => 'revisions']);
        $made    = $this->service->bareBoards()[$revision] ?? 0;
        $open    = $made > 0 ? $this->service->materialUrl($made) : null;

        $material = [];

        if ($open !== null) {
            $material[] = ListPage::button(__('Open board material', 'taxmod-manufacturing'), $open);
        } elseif ($made === 0 && $this->service->canMakeBareBoard()) {
            $material[] = self::button(BareBoardPage::action($revision));
        }

        foreach (MadeMaterialPage::actions($revision) as $action) {
            $material[] = self::button($action);
        }

        // Stefan 26.12.2026 (card «Ja, Stückliste = Reihenfolge»): the parts list is the one fitting order; this puts it in order.
        $material[] = self::button(FittingSequencePage::action($revision));

        $others = array_map(self::button(...), array_filter((array) apply_filters(self::REVISION_ACTIONS_FILTER, [], $revision), 'is_array'));
        $groups = [$material, array_values(array_filter($others)), [$createAction]];
        $form   = (string) apply_filters('taxmod_record_editor', '', $revision, self::revisionUrl($revision), $groups);

        return [
            'kind'      => __('Revision', 'taxmod-manufacturing'),
            'name'      => $name,
            'back'      => $back,
            'backLabel' => $project > 0 ? __('To the project', 'taxmod-manufacturing') : __('To the revisions', 'taxmod-manufacturing'),
            // Stefan 2026-12-28 «Kopf fehlt»: the head every record page has (2026-12-18) — without pictures of its own, the board's
            // and then the project's stand in (his choice: the pictures of what it refers to).
            // Stefan 2027-01-01 («es soll sich in den gesamten Kopf integrieren … Bild … Beschreibung»): status, release and the
            // description stand in the head, once — the form no longer repeats status and release (claimed with 'head').
            'head'      => ['record' => $revision, 'pictures' => array_values(array_filter([$board, $project])), 'facts' => $this->headFacts($revision), 'text' => $this->headText($revision)],
            'bar'       => $form === '' ? Bar::buttons($groups) : '',
            'details'   => $form === '' ? self::editorMissing() : $form,
        ];
    }

    /**
     * The revision's facts for its head: what other modules add — «Entwicklung» its release with the button — then the status
     * derived from its orders (D-1463) (`apply_filters(REVISION_HEAD_FILTER, [], $revision)` → list of [label, escaped HTML, relation id]).
     *
     * @return list<array{0: string, 1: string, 2?: int}>
     */
    private function headFacts(int $revision): array
    {
        // D-1935: only a modeller that leaves claims with 'head' out of the form; an older one shows them there, so the head stays as it was.
        if (! self::headClaims()) {
            return [];
        }

        $s      = $this->service->structure();
        $status = (string) ($this->service->revisionStatuses([$revision])[$revision]['label'] ?? '');
        $facts  = [];

        foreach ((array) apply_filters(self::REVISION_HEAD_FILTER, [], $revision) as $fact) {
            if (is_array($fact) && is_string($fact[0] ?? null) && is_string($fact[1] ?? null)) {
                $facts[] = [$fact[0], $fact[1], (int) ($fact[2] ?? 0)];
            }
        }

        // Stefan 2027-01-01: the status under «Freigegeben».
        if ($status !== '') {
            $facts[] = [__('Status', 'taxmod-manufacturing'), esc_html($status), $s->hasField('revision_status') ? $s->field('revision_status') : 0];
        }

        return $facts;
    }

    /** The modeller that knows claims shown in the head (D-1935, 1.9.46); asked by version, not by loading classes (D-1422). */
    public const MIN_MODELLER_HEAD_CLAIMS = '1.9.46';

    public static function headClaims(): bool
    {
        return class_exists(\Taxmod\WordPress\Plugin::class, false) && version_compare(\Taxmod\WordPress\Plugin::VERSION, self::MIN_MODELLER_HEAD_CLAIMS, '>=');
    }

    /** The revision's description under its facts, as written (line breaks kept); '' without one. */
    private function headText(int $revision): string
    {
        $s = $this->service->structure();

        if (! $s->hasField('description')) {
            return '';
        }

        $field = $s->field('description');
        $text  = trim((string) (\Taxmod\WordPress\ModelDoor::shared()->firstValuesOf([$revision], [$field])[$revision][$field] ?? ''));

        return $text === '' ? '' : '<p class="taxmod-record-head-description">' . nl2br(esc_html($text)) . '</p>';
    }

    /** Fertigung keeps the old hand-kept «Status» of a revision out of its form: the head shows the derived one (D-1463, Stefan 2027-01-01). */
    public static function claimedFields(mixed $claims, int $recordId = 0, int $nodeId = 0): array
    {
        $claims = is_array($claims) ? $claims : [];
        $s      = (new ManufacturingService())->structure();

        if ($recordId <= 0 || ! $s->hasField('revision_status') || $nodeId !== $s->node('board_revision')) {
            return $claims;
        }

        // Only hidden, never cleared: 17 revisions still hold an old value there (read 2027-01-01).
        return $claims + [$s->field('revision_status') => ['label' => __('Status', 'taxmod-manufacturing'), 'url' => '', 'head' => true]];
    }

    /** The project's head, «Neuer Auftrag», its record in the modeller's editor, and below it its revisions and open orders. */
    /** @return array<string, mixed> the parts of the modeller's record page (D-1665, D-1675) */
    public function project(int $project, string $createAction, string $revisions, string $orders): array
    {
        $name  = $this->service->labelsOf([$project])[$project] ?? '#' . $project;
        $jumps = $this->jumpsOf($project);
        $form  = (string) apply_filters('taxmod_record_editor', '', $project, self::projectUrl($project, true), array_values(array_filter([[$createAction], $jumps])));

        return [
            'kind'      => __('Project', 'taxmod-manufacturing'),
            'name'      => $name,
            'back'      => $this->orders->url(['tab' => 'boxes']),
            'backLabel' => __('To the projects', 'taxmod-manufacturing'),
            // Stefan 2026-12-28 «Kopf fehlt»: the project's head; without pictures of its own, its revisions' stand in.
            'head'      => ['record' => $project, 'pictures' => array_values(array_unique(array_column($this->service->revisionsOfProjects([$project])[$project] ?? [], 'revision')))],
            'bar'       => $form === '' ? Bar::buttons(array_values(array_filter([[$createAction], $jumps]))) : '',
            'details'   => $form === '' ? self::editorMissing() : $form,
            'sections'  => $this->sectionsOf($project, $name, $revisions, $orders),
        ];
    }

    /** Stefan 06.12.: the project's post and links (GitHub …) as buttons beside «Neuer Auftrag», each in a new tab (D-1682). @return list<string> */
    public function jumpsOf(int $project): array
    {
        return array_map(static fn (array $l): string => self::button(['label' => $l['kind'] === ProjectLinks::POST ? __('Post', 'taxmod-manufacturing') . ': ' . $l['label'] : $l['label'],
            'url' => $l['url'], 'title' => $l['url'], 'new_tab' => true]), $this->service->projectLinks([$project])[$project] ?? []);
    }

    /**
     * The project's revisions, open orders and boxes with «+ Neue Projektbox» — on this page and on the project page of the module
     * «Entwicklung» (Stefan 28.12.2026: one project page).
     *
     * @return list<array{title: string, html: string}>
     */
    public function sectionsOf(int $project, string $name, string $revisions, string $orders): array
    {
        return [
            ['title' => __('Revisions', 'taxmod-manufacturing'), 'html' => $revisions],
            ['title' => __('Open orders', 'taxmod-manufacturing'), 'html' => $orders],
            ['title' => __('Project boxes', 'taxmod-manufacturing'), 'html' => $this->boxes($project, $name)],
        ];
    }

    /**
     * F49 (Stefan 19.12. «bei Projekten … Button neue Projektbox anlegen»): the project's boxes, each to its place in the stock,
     * and «+ Neue Projektbox» — the stock's own dialog, which comes back to this page.
     */
    private function boxes(int $project, string $name): string
    {
        $items = [];

        foreach ($this->service->boxesOf($project) as $box => $label) {
            $url     = $this->service->placeUrl($box);
            $items[] = '<li>' . ($url === null ? esc_html($label) : \Taxmod\WordPress\Admin\Link::to($url, $label)) . '</li>';
        }

        $dialog = (string) apply_filters('taxmod_stock_project_box_dialog', '', ['project' => $project, 'name' => $name, 'origin' => self::projectUrl($project, true)]);

        return ($items === [] ? '<p class="description">' . esc_html__('No project box yet.', 'taxmod-manufacturing') . '</p>' : '<ul class="taxmod-flush">' . implode('', $items) . '</ul>')
            . ($dialog === '' ? '' : '<div class="taxmod-space-above-half">' . $dialog . '</div>');
    }

    /** @param array<string, mixed> $action */
    private static function button(array $action): string
    {
        if (! is_string($action['label'] ?? null) || ! is_string($action['url'] ?? null) || $action['url'] === '') {
            return '';
        }

        $attributes = is_string($action['title'] ?? null) ? ['title' => $action['title']] : [];

        // Nacht-Review 12.12. (fertigung-a 19): the renderer decides the tab of a link that leaves and draws its ↗ (D-1680) — a
        // target set by hand made it skip both. Only an address it keeps in the tab (a post on this site) is still opened apart.
        if (($action['new_tab'] ?? false) === true && \Taxmod\WordPress\Admin\Link::leaving($action['url']) === []) {
            $attributes += ['target' => '_blank', 'rel' => 'noopener'];
        }

        return ListPage::button($action['label'], $action['url'], false, '', '', '', $attributes);
    }

    private static function editorMissing(): string
    {
        return '<div class="notice notice-warning inline"><p>' . esc_html__('Editing needs the right to write data and the record editor of the Taxonomy Modeller.', 'taxmod-manufacturing') . '</p></div>';
    }
}
