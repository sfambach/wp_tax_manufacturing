<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Rights;
use Taxmod\WordPress\Draw\SelectMarkup;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\WordPress\ManufacturingRights;
use TaxmodManufacturing\WordPress\ManufacturingService;

/**
 * Stefan 01.01.2027 («keine Möglichkeit, das in der Übersicht in die Bereitstellung zu schieben»): from the list of revisions (the
 * page «Revisionen» and a project's revisions) a revision goes into manufacturing — at its row through a small dialog (pieces,
 * container, variant, kind) that sends the «Neuer Auftrag» the orders page already handles, and for the ticked rows through the
 * bulk bar, one order per revision. With «Planung überspringen» (the default) the new order stands in «Bereitstellung» at once.
 */
final class RevisionStaging
{
    /** The bulk choice; its dialog sends it as «bulk» to {@see BareBoardPage::BULK}, the one route of the revisions' bar. */
    public const CHOICE = 'stage';

    public const SWITCH = 'taxmod-mf-revisions-stage';

    public const MADE = 'auftraege';

    public const FAILED = 'auftraege_fehler';

    /**
     * What the rows need, read once for the whole list.
     *
     * @param list<int> $projects
     * @param list<int> $revisions
     */
    public function __construct(private readonly ManufacturingService $service, array $projects, array $revisions)
    {
        $this->boxes    = $this->service->boxesOfProjects($projects);
        $this->variants = $this->service->revisionVariants();
        $this->released = array_flip($this->service->releasedOnly($revisions));
        $own            = array_merge([], ...array_map(fn (int $r): array => $this->variants[$r]['variants'] ?? [], $revisions));
        $this->names    = $own === [] ? [] : $this->service->variantNames($own);
    }

    /** @var array<int, array<int, string>> project → box → name */
    private array $boxes;

    /** @var array<int, array{variants: list<int>, positions: array<int, int>}> */
    private array $variants;

    /** @var array<int, int> released revision → index */
    private array $released;

    /** @var array<int, string> */
    private array $names;

    /** Whether the module «Entwicklung» has released the revision (asked once for the whole list). */
    public function isReleased(int $revision): bool
    {
        return isset($this->released[$revision]);
    }

    /** The word of the act: where the order lands — «In Bereitstellung» with «Planung überspringen», else «Neuer Auftrag». */
    public static function word(): string
    {
        return self::skips() ? __('To staging', 'taxmod-manufacturing') : __('New order', 'taxmod-manufacturing');
    }

    private static function skips(): bool
    {
        return SettingsTab::settings()->skipPlanning;
    }

    public static function may(): bool
    {
        return current_user_can(ManufacturingRights::MANUFACTURE);
    }

    /** The row's main function (D-1683): blue icon, its dialog; greyed with the reason while the revision is not released. */
    public function rowAction(int $revision, int $project): string
    {
        if (! self::may()) {
            return '';
        }

        if (! isset($this->released[$revision])) {
            return ListPage::button(self::word(), attributes: ['type' => 'button', 'disabled' => '', 'title' => __('This revision is not released yet – release it under Entwicklung first.', 'taxmod-manufacturing')], icon: 'migrate');
        }

        $form  = 'taxmod-mf-stage-' . $revision;
        $boxes = $this->boxes[$project] ?? [];
        $body  = '<label class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Number of pieces', 'taxmod-manufacturing') . '<br>'
            . ListPage::field(InputKind::Number, 'count', '1', ['min' => 1, 'step' => 1, 'required' => true]) . '</label>'
            . '<label class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Container', 'taxmod-manufacturing') . '<br>'
            . SelectMarkup::of(OrdersPage::boxField($project), [0 => __('— no container —', 'taxmod-manufacturing')] + $boxes, count($boxes) === 1 ? (string) array_key_first($boxes) : '0', false)
            . (self::skips() ? '<br><span class="description">' . esc_html__('Needed: «Skip planning» is on.', 'taxmod-manufacturing') . '</span>' : '') . '</label>';
        $own   = $this->variants[$revision]['variants'] ?? [];

        if ($own !== []) {
            $choices = [];

            foreach ($own as $variant) {
                $choices[(string) $variant] = $this->names[$variant] ?? '#' . $variant;
            }

            $body .= '<div class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Variant', 'taxmod-manufacturing') . '<br>'
                . ListPage::field(InputKind::Choice, OrdersPage::variantField($revision), (string) $own[0], ['choices' => $choices]) . '</div>';
        }

        if ($this->service->canKit()) {
            $body .= '<div class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Kind', 'taxmod-manufacturing') . '<br>'
                . ListPage::field(InputKind::Choice, 'art', 'fitting', ['choices' => ['fitting' => __('Fit', 'taxmod-manufacturing'), 'kit' => __('Kit (board + parts for sale)', 'taxmod-manufacturing')]]) . '</div>';
        }

        $hidden = ['action' => OrdersPage::ACTION, 'tab' => 'open', 'revision' => (string) $revision, 'choosing' => '1'];

        return '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(OrdersPage::NONCE, '_wpnonce', true, false)
            . implode('', array_map(static fn (string $k, string $v): string => '<input type="hidden" name="' . esc_attr($k) . '" value="' . esc_attr($v) . '">', array_keys($hidden), $hidden))
            . ListPage::dialogAction($form . '-open', self::word(), __('Create: manufacturing order', 'taxmod-manufacturing'), $body, 'do', 'create', __('Create', 'taxmod-manufacturing'),
                icon: 'migrate', tooltip: self::word(), primary: true)
            . '</form>';
    }

    /**
     * The bulk dialog: the same pieces for every ticked revision, each its project's only container, its default variant.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function bulkAsk(string $form): array
    {
        if (! self::may()) {
            return [];
        }

        $body = '<label class="taxmod-dialog-field taxmod-mf-field">' . esc_html__('Number of pieces', 'taxmod-manufacturing') . '<br>'
            // Live-Check 81: not «required» on a field of the list form; the server takes 1 for an empty one.
            . ListPage::field(InputKind::Number, 'count', '1', ['min' => 1, 'step' => 1, 'form' => $form]) . '</label>'
            . '<div class="description">' . esc_html__('Each ticked revision gets one order with these pieces, its project\'s only container and its default variant. A revision not released, or whose project has no or several containers while «Skip planning» is on, stays and is named.', 'taxmod-manufacturing') . '</div>';

        return [self::SWITCH => [self::word(), ListPage::dialogAction(self::SWITCH, self::word(), __('Create: manufacturing orders for the ticked revisions', 'taxmod-manufacturing'),
            $body, 'bulk', self::CHOICE, __('Create', 'taxmod-manufacturing'), $form)]];
    }

    /**
     * The bulk act: one order per ticked revision. Returns the query of the way back: the orders made and the revisions left out.
     *
     * @param list<int> $revisions
     * @return array<string, string>
     */
    public static function handleBulk(array $revisions): array
    {
        if (! self::may() || ! current_user_can(Rights::BULK)) {
            throw new \RuntimeException(__('No permission.', 'taxmod-manufacturing'));
        }

        $service = new ManufacturingService();
        $count   = (string) max(1, absint($_POST['count'] ?? 1));
        $made    = [];
        $failed  = [];
        $skips   = self::skips();

        foreach ($revisions as $revision) {
            $project = $service->projectOfRevision($revision);
            $boxes   = $project > 0 ? $service->boxesOf($project) : [];
            $box     = count($boxes) === 1 ? (int) array_key_first($boxes) : null;

            if ($project === 0 || ($skips && $box === null)) {
                $failed[] = $revision;

                continue;
            }

            try {
                $made[] = $service->createForRevision($revision, $count, $box);
            } catch (ManufacturingError) {
                $failed[] = $revision;
            }
        }

        return array_filter([self::MADE => implode(',', $made), self::FAILED => implode(',', $failed)]);
    }

    /** What the bulk act did, above the list it came back to; '' without one. */
    public static function notice(ManufacturingService $service): string
    {
        $ids    = static fn (string $key): array => array_values(array_filter(array_map('absint', explode(',', sanitize_text_field(wp_unslash((string) ($_GET[$key] ?? ''))))))); // phpcs:ignore WordPress.Security.NonceVerification -- read-only message
        $made   = $ids(self::MADE);
        $failed = $ids(self::FAILED);

        if ($made === [] && $failed === []) {
            return '';
        }

        $page  = new OrdersPage();
        $parts = [];

        if ($made !== []) {
            $orders  = array_filter($service->orders(), static fn ($o): bool => in_array($o->id, $made, true));
            $parts[] = esc_html(sprintf(/* translators: %d: number of orders */ _n('%d order created:', '%d orders created:', count($made), 'taxmod-manufacturing'), count($made))) . ' '
                . implode(', ', array_map(static fn ($o): string => OrdersPage::linkTo($page->url(['auftrag' => $o->id, 'tab' => $o->step === 'order_cancelled' ? 'cancelled' : $o->step]), $o->label), $orders)) . '.';
        }

        if ($failed !== []) {
            $names   = $service->labelsOf($failed);
            $parts[] = esc_html__('Left out (not released, or no single container):', 'taxmod-manufacturing') . ' '
                . esc_html(implode(', ', array_map(static fn (int $r): string => (string) ($names[$r] ?? '#' . $r), $failed))) . '.';
        }

        return '<div class="notice ' . ($failed === [] ? 'notice-success' : 'notice-warning') . '"><p>' . implode(' ', $parts) . '</p></div>';
    }
}
