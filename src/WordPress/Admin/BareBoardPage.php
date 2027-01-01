<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\WordPress\ManufacturingService;

/**
 * D-1572, his word 21.11. 19:25 «aus einer Revision dann ein Platinenmaterial generieren»: a button at a board revision's
 * record, a small page that asks once, and the act that makes (or finds) the bare board material and opens it.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/fertigung/konzept.md
 */
final class BareBoardPage
{
    public const PAGE   = 'taxmod-mf-platine';
    public const ACTION = 'taxmod_mf_bare_board';
    private const NONCE = 'taxmod_mf_bare_board';

    /** Stefan 01.01.2027: «Platinenmaterial erzeugen» opens apart, the list or revision it was pressed on stays in its tab. */
    public const NEW_TAB = ['target' => '_blank', 'rel' => 'noopener'];

    public static function boot(): void
    {
        add_action('admin_menu', [self::class, 'register'], 20);
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
    }

    /**
     * The button on the revision's page in Fertigung (Stefan 01.12.: process buttons live in the module, not at the record).
     *
     * @return array{label: string, url: string, title: string}
     */
    public static function action(int $revision): array
    {
        return [
            'label' => __('Create board material', 'taxmod-manufacturing'),
            'url'   => self::pageUrl($revision),
            'title' => __('Creates the bare board as material, referring to this revision', 'taxmod-manufacturing'),
            // Stefan 01.01.2027 «ab Platinenmaterial erzeugen eine neue Tab … dann die andere Tab zurückkehren»: the project stays open.
            'new_tab' => true,
        ];
    }

    /** The page that asks once before the board material of a revision is made. */
    public static function pageUrl(int $revision): string
    {
        return add_query_arg(['revision' => $revision], self::moduleUrl());
    }

    /** Design-Crawl 09.12.: the page opens inside Logistik › Fertigung (page=taxmod-lager-modul), never as a modeller page. */
    private static function moduleUrl(): string
    {
        return add_query_arg(['page' => 'taxmod-lager-modul', 'module' => self::PAGE], admin_url('admin.php'));
    }

    /** @param array<int, array<string, mixed>> $pages */
    public static function logisticsPage(array $pages): array
    {
        $pages[] = ['slug' => self::PAGE, 'label' => __('Create board material', 'taxmod-manufacturing'), 'area' => 'production', 'capability' => \TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE, 'hidden' => true, 'render' => static fn (): string => self::render(absint(wp_unslash((string) ($_GET['revision'] ?? '0'))))]; // phpcs:ignore WordPress.Security -- read-only page, escaped in render()

        return $pages;
    }

    /** A page without a menu entry: it is reached from the buttons only (Fertigung › «Revisionen» and a revision's page). */
    public static function register(): void
    {
        add_submenu_page('taxmod', __('Create board material', 'taxmod-manufacturing'), '', \TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE, self::PAGE, static function (): void {
            print self::render(absint(wp_unslash((string) ($_GET['revision'] ?? '0')))); // phpcs:ignore WordPress.Security -- read-only page, escaped in render()
        });
        // Removed only when the menu is drawn: WordPress checks access to a page against the submenu, so removing the entry
        // here locked the page («nicht berechtigt», Prüftor live check 21.11.).
        add_action('admin_head', static fn () => remove_submenu_page('taxmod', self::PAGE));
    }

    private static function render(int $revision): string
    {
        if (! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE)) {
            return '';
        }

        $service = new ManufacturingService();
        $name    = $service->labelsOf([$revision])[$revision] ?? '#' . $revision;
        // Nacht-Review 12.12. (fertigung-a 18): a refusal comes through the message field of the page (ListPage::fail), no longer
        // as a box whose text any link could set by `fehler=` in the address.
        $html    = '';

        $have = $service->bareBoards()[$revision] ?? 0;

        if ($have > 0) {
            return self::framed($revision, $name, ProjectPages::revisionUrl($revision), $html . '<p>' . esc_html__('There already is a board for this revision.', 'taxmod-manufacturing') . '</p>'
                . Bar::buttons([ListPage::button(__('Open board', 'taxmod-manufacturing'), $service->materialUrl($have) ?? self::recordUrl($service->structure()->node('bare_board'), $have))]));
        }

        return self::framed($revision, $name, ProjectPages::revisionUrl($revision), $html
            . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="revision" value="' . esc_attr((string) $revision) . '">'
            . '<p>' . esc_html__('Creates a material under «Boards»: same name, the revision\'s images, «for revision» points here. Undo under Taxonomy Modeller › Changes.', 'taxmod-manufacturing') . '</p>'
            . Bar::buttons([
                // Nacht-Review 12.12. (D-1683): in a bar, so not filled blue.
                ListPage::button(__('Create board material', 'taxmod-manufacturing')),
                ListPage::button(__('Cancel', 'taxmod-manufacturing'), ProjectPages::revisionUrl($revision)),
            ])
            . '</form>');
    }

    /** CD-5: capability, nonce, validate, act — then the new board opens, or the page says why not. */
    public static function handle(): void
    {
        $revision = absint(wp_unslash((string) ($_POST['revision'] ?? '0')));

        // D-1254: a refusal is said on the page, never as a bare error page.
        if (! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE) || ! wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST['_wpnonce'] ?? ''))), self::NONCE)) {
            self::back($revision, __('No permission or the page has expired, please reload.', 'taxmod-manufacturing'));
        }

        $service = new ManufacturingService();

        // Nacht-Review 12.12. (fertigung-a 18): through ListPage::act, so any other error is said on the page too, not a blank page.
        ListPage::act(static function () use ($service, $revision): string {
            try {
                $board = $service->makeBareBoard($revision);
            } catch (ManufacturingError $error) {
                self::back($revision, (new OrdersPage())->message($error));
            }

            // Stefan 29.11.: a material opens in the Lager module, never in the model.
            return $service->materialUrl($board) ?? self::recordUrl($service->structure()->node('bare_board'), $board);
        }, self::pageUrl($revision));
    }

    /** The refusal goes back to the page and shows in its message field. */
    private static function back(int $revision, string $why): never
    {
        ListPage::fail($why, self::pageUrl($revision));
    }

    /**
     * Where a revision or a board is kept (Stefan 26.11. «A»: «dort wird gepflegt»): the module that owns it, else the record's
     * Logistik page «Datensatz» with «Bearbeiten» (D-1666) — never the modeller's page (Design-Crawl 09.12.).
     */
    public static function recordUrl(int $node, int $record): string
    {
        $home = apply_filters('taxmod_record_home', null, $record, $node, $node);

        return is_string($home) && $home !== ''
            ? $home
            : add_query_arg(['page' => 'taxmod-lager-datensatz', 'taxmod_open_record' => (string) $record], admin_url('admin.php'));
    }

    /** D-1665/D-1675: the modeller's record page of the revision, «← Zurück zur Revision» first in its bar. */
    private static function framed(int $revision, string $name, string $back, string $body): string
    {
        return Screen::record(__('Create board material', 'taxmod-manufacturing'), [
            'kind'      => __('Revision', 'taxmod-manufacturing'),
            'name'      => $name,
            'back'      => $back,
            'backLabel' => __('Back to the revision', 'taxmod-manufacturing'),
            // Stefan 2026-12-18: the head every record page has — here the revision's: number, path, its fields and pictures.
            'head'      => ['record' => $revision],
            'details'   => $body,
        ], (string) TAXMOD_MANUFACTURING_VERSION, __('Logistics', 'taxmod-manufacturing'));
    }
}
