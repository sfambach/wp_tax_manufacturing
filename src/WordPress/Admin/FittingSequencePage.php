<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Renderer\DecimalText;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\Link;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use Taxmod\WordPress\Admin\Table;
use TaxmodManufacturing\Core\FittingMethod;
use TaxmodManufacturing\Core\FittingSequence;
use TaxmodManufacturing\WordPress\ManufacturingRights;
use TaxmodManufacturing\WordPress\ManufacturingService;

/**
 * Stefan 26.12.2026 (card «Ja, Stückliste = Reihenfolge»): the parts list of a revision is the one fitting order. This page,
 * reached from a button on the revision, numbers its positions — as proposed by «Bestückungsklasse», one run from low to high,
 * or as stored — lets the numbers be corrected and stores the order in one act (undone under Taxonomy Modeller › Changes).
 */
final class FittingSequencePage
{
    public const PAGE   = 'taxmod-mf-bestueckfolge';
    public const ACTION = 'taxmod_mf_fitting_sequence';
    private const NONCE = 'taxmod_mf_fitting_sequence';
    private const FORM  = 'taxmod-mf-fitting-sequence';

    /** `?folge=jetzt` numbers the positions as stored; without it as proposed. */
    private const STORED = 'jetzt';

    public static function boot(): void
    {
        add_action('admin_menu', [self::class, 'register'], 20);
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
    }

    /** @return array{label: string, url: string, title: string} the button on the revision's page */
    public static function action(int $revision): array
    {
        return [
            'label' => __('Sort by fitting', 'taxmod-manufacturing'),
            'url'   => self::pageUrl($revision),
            'title' => __('Puts the parts list into the order the parts are fitted; staging, fitting and step by step follow it', 'taxmod-manufacturing'),
        ];
    }

    public static function pageUrl(int $revision, bool $stored = false): string
    {
        return add_query_arg(array_filter(['page' => 'taxmod-lager-modul', 'module' => self::PAGE, 'revision' => $revision, 'folge' => $stored ? self::STORED : null]), admin_url('admin.php'));
    }

    /** @param array<int, array<string, mixed>> $pages */
    public static function logisticsPage(array $pages): array
    {
        $pages[] = ['slug' => self::PAGE, 'label' => __('Sort by fitting', 'taxmod-manufacturing'), 'area' => 'production', 'capability' => ManufacturingRights::MANUFACTURE, 'hidden' => true, 'render' => static fn (): string => self::render(...self::asked())];

        return $pages;
    }

    /** As {@see BareBoardPage::register()}: a page without a menu entry, reached from the revision's button only. */
    public static function register(): void
    {
        add_submenu_page('taxmod', __('Sort by fitting', 'taxmod-manufacturing'), '', ManufacturingRights::MANUFACTURE, self::PAGE, static function (): void {
            print self::render(...self::asked()); // phpcs:ignore WordPress.Security -- read-only page, escaped in render()
        });
        add_action('admin_head', static fn () => remove_submenu_page('taxmod', self::PAGE));
    }

    /** @return array{0: int, 1: bool} */
    private static function asked(): array
    {
        // phpcs:ignore WordPress.Security.NonceVerification -- read-only page
        return [absint(wp_unslash((string) ($_GET['revision'] ?? '0'))), sanitize_key(wp_unslash((string) ($_GET['folge'] ?? ''))) === self::STORED];
    }

    private static function render(int $revision, bool $stored): string
    {
        if (! current_user_can(ManufacturingRights::MANUFACTURE)) {
            return '';
        }

        $service   = new ManufacturingService();
        $positions = $service->fittingSequence($revision);
        $name      = $service->labelsOf([$revision])[$revision] ?? '#' . $revision;

        if ($positions === []) {
            return self::framed($revision, $name, '<p>' . esc_html__('This revision has no parts list.', 'taxmod-manufacturing') . '</p>');
        }

        $order   = $stored ? array_column($positions, 'id') : FittingSequence::proposal($positions);
        $rank    = array_flip($order);
        $byId    = array_column($positions, null, 'id');
        $labels  = $service->labelsOf(array_values(array_unique(array_filter(array_column($positions, 'thing')))));
        $methods = [FittingMethod::HAND => __('by hand', 'taxmod-manufacturing'), FittingMethod::REFLOW => __('reflow', 'taxmod-manufacturing'), FittingMethod::NONE => __('not fitted', 'taxmod-manufacturing')];
        $rows    = '';

        foreach ($order as $id) {
            $p     = $byId[$id];
            $url   = $p['thing'] > 0 ? $service->materialUrl($p['thing']) : null;
            $thing = $p['thing'] > 0 ? ($labels[$p['thing']] ?? '#' . $p['thing']) : __('no material', 'taxmod-manufacturing');
            $rows .= '<tr><td>' . ListPage::field(InputKind::Number, 'nr[' . $id . ']', (string) ($rank[$id] + 1), ['form' => self::FORM, 'min' => '0', 'step' => 'any', 'label' => __('No.', 'taxmod-manufacturing')]) . '</td>'
                . '<td>' . esc_html($p['ref'] === '' ? '#' . $id : $p['ref']) . '</td>'
                . '<td>' . ($url === null ? esc_html($thing) : Link::to($url, $thing)) . '</td>'
                . '<td>' . esc_html($methods[$p['method']] ?? '') . '</td>'
                . '<td>' . esc_html($p['class'] === null ? '' : (string) $p['class']) . '</td>'
                . '<td></td></tr>';
        }

        return self::framed($revision, $name,
            '<form method="post" id="' . esc_attr(self::FORM) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="revision" value="' . esc_attr((string) $revision) . '"></form>'
            . Bar::list(sprintf(_n('%d position', '%d positions', count($order), 'taxmod-manufacturing'), count($order)), '', '', false, implode(' ', [
                // A proposal is taken as it stands, so its button is awake at once; the stored order saves only once a number changed (D-1671).
                $stored
                    ? \Taxmod\Core\Renderer\ControlMarkup::button(\Taxmod\Core\Renderer\Control::saving('save', '1', __('Save order', 'taxmod-manufacturing'), __('Store the positions in the order of the numbers', 'taxmod-manufacturing'), true, self::FORM))
                    : ListPage::button(__('Take over proposal', 'taxmod-manufacturing'), '', false, '', '', self::FORM, ['title' => __('Store the positions in the order of the numbers', 'taxmod-manufacturing')]),
                $stored ? ListPage::button(__('Show proposal', 'taxmod-manufacturing'), self::pageUrl($revision)) : ListPage::button(__('Show stored order', 'taxmod-manufacturing'), self::pageUrl($revision, true)),
                ListPage::button(__('Cancel', 'taxmod-manufacturing'), ProjectPages::revisionUrl($revision)),
            ]))
            . '<p class="description">' . esc_html($stored
                ? __('The parts list as stored. Change the numbers to move positions; «Save order» stores them in that order.', 'taxmod-manufacturing')
                : __('Proposal by fitting class, from low to high (SMD or THT class by the fitting); within a class the parts list\'s order stays, without a class last. Correct the numbers, then «Take over proposal». Undo under Taxonomy Modeller › Changes.', 'taxmod-manufacturing')) . '</p>'
            . Table::list([
                [__('No.', 'taxmod-manufacturing'), '7em'],
                [__('Designators', 'taxmod-manufacturing'), ListPage::FIT],
                [__('Material', 'taxmod-manufacturing')],
                [__('Fitting', 'taxmod-manufacturing'), ListPage::FIT],
                [__('Fitting class', 'taxmod-manufacturing'), ListPage::FIT],
            ], $rows, '', true, '', false));
    }

    /** CD-5: capability, nonce, validate, act — then back to the revision. */
    public static function handle(): void
    {
        $revision = absint(wp_unslash((string) ($_POST['revision'] ?? '0')));
        $back     = self::pageUrl($revision);

        if (! current_user_can(ManufacturingRights::MANUFACTURE) || ! wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST['_wpnonce'] ?? ''))), self::NONCE)) {
            ListPage::fail(__('No permission or the page has expired, please reload.', 'taxmod-manufacturing'), $back);
        }

        $numbers = [];

        foreach ((array) wp_unslash($_POST['nr'] ?? []) as $position => $typed) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- each read through DecimalText::typed
            $number = DecimalText::typed(sanitize_text_field((string) $typed));
            $numbers[absint($position)] = $number === null ? null : (float) $number;
        }

        $service = new ManufacturingService();

        ListPage::act(static function () use ($service, $revision, $numbers): string {
            $act = $service->reorderPositions($revision, FittingSequence::fromNumbers($service->positionsOf($revision), $numbers));

            // Earth 01.01.2027: the save came back without a word — the revision page names it, with the change number.
            return add_query_arg(array_filter(['msg' => 'fitting_order', 'act' => $act]), ProjectPages::revisionUrl($revision));
        }, $back);
    }

    private static function framed(int $revision, string $name, string $body): string
    {
        return Screen::record(__('Sort by fitting', 'taxmod-manufacturing'), [
            'kind'      => __('Revision', 'taxmod-manufacturing'),
            'name'      => $name,
            'back'      => ProjectPages::revisionUrl($revision),
            'backLabel' => __('Back to the revision', 'taxmod-manufacturing'),
            'head'      => ['record' => $revision],
            'details'   => $body,
        ], (string) TAXMOD_MANUFACTURING_VERSION, __('Logistics', 'taxmod-manufacturing'));
    }
}
