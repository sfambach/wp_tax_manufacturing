<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Screen;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\WordPress\ManufacturingService;

/**
 * D-1600, his choice 30.11. «A: Knopf an der Revision»: two buttons at a board revision — on its page in Fertigung since
 * Stefan 01.12., no longer at the record in the model — «Fertigmaterial erzeugen» and «Kit-Material erzeugen» — a small page that asks for the Sparte once, and the act that makes (or finds) the material
 * and opens it in the stock. Same way as {@see BareBoardPage} (D-1572).
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/fertigung/konzept.md
 */
final class MadeMaterialPage
{
    public const PAGE   = 'taxmod-mf-fertigmaterial';
    public const ACTION = 'taxmod_mf_made_material';
    private const NONCE = 'taxmod_mf_made_material';

    public static function boot(): void
    {
        add_action('admin_menu', [self::class, 'register'], 20);
        add_action('admin_post_' . self::ACTION, [self::class, 'handle']);
    }

    /**
     * The buttons on the revision's page in Fertigung (Stefan 01.12.: process buttons live in the module, not at the record).
     *
     * @return list<array{label: string, url: string, title: string}>
     */
    public static function actions(int $revision): array
    {
        $service = new ManufacturingService();

        if (! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE) || ! $service->canReceive()) {
            return [];
        }

        $actions = [[
            'label' => self::title(false),
            'url'   => self::pageUrl($revision, false),
            'title' => __('Legt die bestückte Platine als Material an, mit Verweis auf diese Revision — ohne Bestand', 'taxmod-manufacturing'),
        ]];

        if ($service->canKit()) {
            $actions[] = [
                'label' => self::title(true),
                'url'   => self::pageUrl($revision, true),
                'title' => __('Legt das Kit als Material an, mit Verweis auf diese Revision — ohne Bestand', 'taxmod-manufacturing'),
            ];
        }

        return $actions;
    }

    public static function pageUrl(int $revision, bool $kit): string
    {
        return add_query_arg(['page' => 'taxmod-lager-modul', 'module' => self::PAGE, 'revision' => $revision, 'kit' => $kit ? 1 : 0], admin_url('admin.php'));
    }

    /**
     * Design-Crawl 09.12.: the page opens inside Logistik › Fertigung, never as a modeller page.
     *
     * @param array<int, array<string, mixed>> $pages
     */
    public static function logisticsPage(array $pages): array
    {
        $pages[] = ['slug' => self::PAGE, 'label' => self::title(false), 'area' => 'production', 'capability' => \TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE, 'hidden' => true, 'render' => static fn (): string => self::render(absint(wp_unslash((string) ($_GET['revision'] ?? '0'))), ! empty($_GET['kit']))]; // phpcs:ignore WordPress.Security -- read-only page, escaped in render()

        return $pages;
    }

    /** A page without a menu entry: it is reached from the revision page's buttons only. */
    public static function register(): void
    {
        add_submenu_page('taxmod', self::title(false), '', \TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE, self::PAGE, static function (): void {
            print self::render(absint(wp_unslash((string) ($_GET['revision'] ?? '0'))), ! empty($_GET['kit'])); // phpcs:ignore WordPress.Security -- read-only page, escaped in render()
        });
        // Removed only when the menu is drawn: WordPress checks access to a page against the submenu (Prüftor live check 21.11.).
        add_action('admin_head', static fn () => remove_submenu_page('taxmod', self::PAGE));
    }

    private static function render(int $revision, bool $kit): string
    {
        if (! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE)) {
            return '';
        }

        $service = new ManufacturingService();
        $name    = $service->labelsOf([$revision])[$revision] ?? '#' . $revision;
        $back    = ProjectPages::revisionUrl($revision);
        $failed  = sanitize_text_field(wp_unslash((string) ($_GET['fehler'] ?? '')));
        $html    = '';

        if ($failed !== '') {
            $html .= '<div class="notice notice-error inline"><p>' . esc_html($failed) . '</p></div>';
        }

        $have = $service->existingMaterial($revision, $kit);

        if ($have !== null) {
            $open = $service->materialUrl($have);

            return self::framed($kit, $name, $back, $html . '<p>' . esc_html($kit ? __('Zu dieser Revision gibt es schon ein Kit-Material.', 'taxmod-manufacturing') : __('Zu dieser Revision gibt es schon ein Fertigmaterial.', 'taxmod-manufacturing')) . '</p>'
                . ($open === null ? '' : Bar::buttons([ListPage::button(__('Material öffnen', 'taxmod-manufacturing'), $open, true)])));
        }

        $form    = 'taxmod-mf-made-material';
        $chooser = apply_filters(\Taxmod\WordPress\Plugin::NODE_CHOOSER_FILTER, '', [
            'name'        => 'sparte',
            'root'        => $service->structure()->node('hardware'),
            'preselected' => $service->suggestedSparte($revision) ?? 0,
            'form'        => $form,
        ]);

        return self::framed($kit, $name, $back, $html
            . '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="revision" value="' . esc_attr((string) $revision) . '">'
            . '<input type="hidden" name="kit" value="' . ($kit ? '1' : '0') . '">'
            . '<p>' . esc_html($kit
                ? sprintf(__('Legt das Material «%s, Kit» an, mit Verweis auf diese Revision, ohne Bestand. Rückgängig über Undo.', 'taxmod-manufacturing'), $name)
                : sprintf(__('Legt das Material «%s, bestückt» an, mit Verweis auf diese Revision, ohne Bestand. Rückgängig über Undo.', 'taxmod-manufacturing'), $name)) . '</p>'
            . '</form>'
            . '<p>' . esc_html__('Material-Kategorie:', 'taxmod-manufacturing') . ' ' . (is_string($chooser) ? $chooser : '') . '</p>'
            . Bar::buttons([
                ListPage::button(self::title($kit), '', true, form: $form),
                ListPage::button(__('Abbrechen', 'taxmod-manufacturing'), $back),
            ]));
    }

    /** CD-5: capability, nonce, validate, act — then the material opens in the stock, or the page says why not. */
    public static function handle(): void
    {
        $revision = absint(wp_unslash((string) ($_POST['revision'] ?? '0')));
        $kit      = ! empty($_POST['kit']);

        // D-1254: a refusal is said on the page, never as a bare error page.
        if (! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE) || ! wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST['_wpnonce'] ?? ''))), self::NONCE)) {
            self::back($revision, $kit, __('Keine Berechtigung oder die Seite ist abgelaufen, bitte neu laden.', 'taxmod-manufacturing'));
        }

        $sparte  = absint(wp_unslash((string) ($_POST['sparte'] ?? '0')));
        $service = new ManufacturingService();

        try {
            $material = $service->makeMadeMaterial($revision, $sparte > 0 ? $sparte : null, $kit);
        } catch (ManufacturingError $error) {
            self::back($revision, $kit, (new OrdersPage())->message($error));
        }

        wp_safe_redirect($service->materialUrl($material) ?? self::pageUrl($revision, $kit));
        exit;
    }

    private static function back(int $revision, bool $kit, string $why): never
    {
        wp_safe_redirect(add_query_arg(['fehler' => rawurlencode($why)], self::pageUrl($revision, $kit)));
        exit;
    }

    private static function title(bool $kit): string
    {
        return $kit ? __('Kit-Material erzeugen', 'taxmod-manufacturing') : __('Fertigmaterial erzeugen', 'taxmod-manufacturing');
    }

    /** D-1665/D-1675: the modeller's record page of the revision, «← Zurück zur Revision» first in its bar. */
    private static function framed(bool $kit, string $name, string $back, string $body): string
    {
        return Screen::record(self::title($kit), [
            'kind'      => __('Revision', 'taxmod-manufacturing'),
            'name'      => $name,
            'back'      => $back,
            'backLabel' => __('Zurück zur Revision', 'taxmod-manufacturing'),
            'details'   => $body,
        ], (string) TAXMOD_MANUFACTURING_VERSION, __('Logistik', 'taxmod-manufacturing'));
    }
}
