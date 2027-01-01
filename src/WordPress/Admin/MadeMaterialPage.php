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
        $create  = current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE) && $service->canReceive();
        $actions = [];
        // Stefan 01.01.2027: a revision with assembly variants has one finished material per variant.
        $variants = $service->canVariantMaterial() ? ($service->revisionVariants()[$revision]['variants'] ?? []) : [];
        $names    = $service->variantNames($variants);

        // Stefan 28.12. «wenn es noch kein Material gibt, Erzeugen, sonst Öffnen» — one button per kind, as with the board material.
        foreach ([false, true] as $kit) {
            if ($kit && ! $service->canKit()) {
                continue;
            }

            foreach ($variants === [] ? [0] : $variants as $variant) {
                $have = $service->existingMaterial($revision, $kit, $variant);
                $open = $have === null ? null : $service->materialUrl($have);
                $of   = $variant > 0 ? ' · ' . ($names[$variant] ?? '#' . $variant) : '';

                if ($open !== null) {
                    $actions[] = ['label' => ($kit ? __('Open kit material', 'taxmod-manufacturing') : __('Open finished material', 'taxmod-manufacturing')) . $of, 'url' => $open];
                } elseif ($have === null && $create) {
                    $actions[] = [
                        'label' => self::title($kit) . $of,
                        'url'   => self::pageUrl($revision, $kit, $variant),
                        'title' => $kit ? __('Creates the kit as material, referring to this revision — without stock', 'taxmod-manufacturing')
                            : __('Creates the fitted board as material, referring to this revision — without stock', 'taxmod-manufacturing'),
                        // Stefan 01.01.2027: as «Platinenmaterial erzeugen», in a new tab, so the revision's tab stays where it was.
                        'new_tab' => true,
                    ];
                }
            }
        }

        return $actions;
    }

    public static function pageUrl(int $revision, bool $kit, int $variant = 0): string
    {
        return add_query_arg(['page' => 'taxmod-lager-modul', 'module' => self::PAGE, 'revision' => $revision, 'kit' => $kit ? 1 : 0]
            + ($variant > 0 ? ['variant' => $variant] : []), admin_url('admin.php'));
    }

    /** The variant the page is for, from its address or its form; 0 for a revision without variants. */
    private static function variantOf(array $source): int
    {
        return absint(wp_unslash((string) ($source['variant'] ?? '0')));
    }

    /**
     * Design-Crawl 09.12.: the page opens inside Logistik › Fertigung, never as a modeller page.
     *
     * @param array<int, array<string, mixed>> $pages
     */
    public static function logisticsPage(array $pages): array
    {
        $pages[] = ['slug' => self::PAGE, 'label' => self::title(false), 'area' => 'production', 'capability' => \TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE, 'hidden' => true, 'render' => static fn (): string => self::render(absint(wp_unslash((string) ($_GET['revision'] ?? '0'))), ! empty($_GET['kit']), self::variantOf($_GET))]; // phpcs:ignore WordPress.Security -- read-only page, escaped in render()

        return $pages;
    }

    /** A page without a menu entry: it is reached from the revision page's buttons only. */
    public static function register(): void
    {
        add_submenu_page('taxmod', self::title(false), '', \TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE, self::PAGE, static function (): void {
            print self::render(absint(wp_unslash((string) ($_GET['revision'] ?? '0'))), ! empty($_GET['kit']), self::variantOf($_GET)); // phpcs:ignore WordPress.Security -- read-only page, escaped in render()
        });
        // Removed only when the menu is drawn: WordPress checks access to a page against the submenu (Prüftor live check 21.11.).
        add_action('admin_head', static fn () => remove_submenu_page('taxmod', self::PAGE));
    }

    private static function render(int $revision, bool $kit, int $variant = 0): string
    {
        if (! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE)) {
            return '';
        }

        $service = new ManufacturingService();
        $name    = $service->labelsOf([$revision])[$revision] ?? '#' . $revision;
        $of      = $variant > 0 ? ' · ' . ($service->variantNames([$variant])[$variant] ?? '#' . $variant) : '';
        $back    = ProjectPages::revisionUrl($revision);
        // Nacht-Review 12.12. (fertigung-a 18): a refusal comes through the message field of the page (ListPage::fail), no longer
        // as a box whose text any link could set by `fehler=` in the address.
        $html    = '';

        $have = $service->existingMaterial($revision, $kit, $variant);

        if ($have !== null) {
            $open = $service->materialUrl($have);

            // Nacht-Review 12.12. (D-1683): in the bar, so not filled blue.
            return self::framed($kit, $revision, $name, $back, $html . '<p>' . esc_html($kit ? __('There already is a kit material for this revision.', 'taxmod-manufacturing') : __('There already is a finished material for this revision.', 'taxmod-manufacturing')) . '</p>',
                $open === null ? '' : Bar::buttons([ListPage::button(__('Open material', 'taxmod-manufacturing'), $open)]));
        }

        $form    = 'taxmod-mf-made-material';
        $chooser = apply_filters(\Taxmod\WordPress\Plugin::NODE_CHOOSER_FILTER, '', [
            'name'        => 'sparte',
            'root'        => $service->structure()->node('hardware'),
            'preselected' => $service->suggestedSparte($revision) ?? 0,
            'form'        => $form,
        ]);

        return self::framed($kit, $revision, $name, $back, $html
            . '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field(self::NONCE, '_wpnonce', true, false)
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '"><input type="hidden" name="revision" value="' . esc_attr((string) $revision) . '">'
            . '<input type="hidden" name="kit" value="' . ($kit ? '1' : '0') . '"><input type="hidden" name="variant" value="' . esc_attr((string) $variant) . '">'
            . '<p>' . esc_html($kit
                // Nacht-Review 12.12. (Abschnitt 3, englische Texte): «Undo» said in German, with where it is found. Nothing is booked.
                ? sprintf(__('Creates the material «%s, kit», referring to this revision, without stock. Undo under Taxonomy Modeller › Changes.', 'taxmod-manufacturing'), $name . $of)
                : sprintf(__('Creates the material «%s, fitted», referring to this revision, without stock. Undo under Taxonomy Modeller › Changes.', 'taxmod-manufacturing'), $name . $of)) . '</p>'
            . '</form>'
            // Stefan 28.12. «kann nichts auswählen»: the chooser carries its dialog and tree as <div>s — inside a <p> the browser closed
            // the paragraph there, so the tree fell out of its dialog onto the page and no pick reached the field.
            . '<div>' . esc_html__('Material category:', 'taxmod-manufacturing') . ' ' . (is_string($chooser) ? $chooser : '') . '</div>',
            // One act only; «← Zurück zur Revision» before it is the way out (Stefan 28.12. «es gibt ja nur Fertigmaterial erzeugen»).
            Bar::buttons([ListPage::button(self::title($kit), form: $form)]));
    }

    /** CD-5: capability, nonce, validate, act — then the material opens in the stock, or the page says why not. */
    public static function handle(): void
    {
        $revision = absint(wp_unslash((string) ($_POST['revision'] ?? '0')));
        $kit      = ! empty($_POST['kit']);
        $variant  = self::variantOf($_POST);

        // D-1254: a refusal is said on the page, never as a bare error page.
        if (! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE) || ! wp_verify_nonce(sanitize_text_field(wp_unslash((string) ($_POST['_wpnonce'] ?? ''))), self::NONCE)) {
            self::back($revision, $kit, $variant, __('No permission or the page has expired, please reload.', 'taxmod-manufacturing'));
        }

        $sparte  = absint(wp_unslash((string) ($_POST['sparte'] ?? '0')));
        $service = new ManufacturingService();

        // Nacht-Review 12.12. (fertigung-a 18): through ListPage::act, so any other error is said on the page too, not a blank page.
        ListPage::act(static function () use ($service, $revision, $sparte, $kit, $variant): string {
            try {
                $material = $service->makeMadeMaterial($revision, $sparte > 0 ? $sparte : null, $kit, $variant);
            } catch (ManufacturingError $error) {
                self::back($revision, $kit, $variant, (new OrdersPage())->message($error));
            }

            return $service->materialUrl($material) ?? self::pageUrl($revision, $kit, $variant);
        }, self::pageUrl($revision, $kit, $variant));
    }

    /** The refusal goes back to the page and shows in its message field. */
    private static function back(int $revision, bool $kit, int $variant, string $why): never
    {
        ListPage::fail($why, self::pageUrl($revision, $kit, $variant));
    }

    private static function title(bool $kit): string
    {
        return $kit ? __('Create kit material', 'taxmod-manufacturing') : __('Create finished material', 'taxmod-manufacturing');
    }

    /** D-1665/D-1675: the modeller's record page of the revision, «← Zurück zur Revision» first in its bar. */
    private static function framed(bool $kit, int $revision, string $name, string $back, string $body, string $bar = ''): string
    {
        return Screen::record(self::title($kit), [
            'kind'      => __('Revision', 'taxmod-manufacturing'),
            'name'      => $name,
            'back'      => $back,
            'backLabel' => __('Back to the revision', 'taxmod-manufacturing'),
            // Stefan 2026-12-18: the head every record page has — here the revision's: number, path, its fields and pictures.
            'head'      => ['record' => $revision],
            // Stefan 28.12. «die Buttons müssten oben sein»: the page's acts in its one bar, after «← Zurück zur Revision».
            'bar'       => $bar,
            'details'   => $body,
        ], (string) TAXMOD_MANUFACTURING_VERSION, __('Logistics', 'taxmod-manufacturing'));
    }
}
