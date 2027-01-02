<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\Core\Description\InputKind;
use Taxmod\Core\Renderer\DecimalText;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Draw\SelectMarkup;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\Core\ProductionSettings;

/**
 * The module's tab «Fertigung» (Einstellungen › Prozesse, Stefan 28.12.2026; before «Produktion») on Taxonomy Modeller › Configuration (D-1305, D-945): the deadline of a build for a
 * customer per sales channel. The places WE-PROD and «Test» stay in the stock's settings (D-1342), linked, not doubled.
 *
 * The modeller draws the tab, checks capability and nonce, and calls {@see save()}.
 *
 * @see /mnt/project-files/taxmod-fertigung/spezifikation-fertigungsprozess.md §8b
 */
final class SettingsTab
{
    public const SLUG   = 'production';
    public const OPTION = 'taxmod_manufacturing_production';
    private const ERROR = 'taxmod_manufacturing_settings_error';
    private const SPARE_ROWS = 2;

    /**
     * @param array<string, array<string, mixed>> $tabs
     * @return array<string, array<string, mixed>>
     */
    public static function register(array $tabs): array
    {
        $tab = new self();

        return $tabs + [self::SLUG => [
            // Stefan 28.12.2026: «Fertigung» and not «Produktion»; the page stands under Einstellungen › Prozesse.
            'title'   => __('Manufacturing', 'taxmod-manufacturing'),
            'process' => 'production',
            'render'  => $tab->render(...),
            'save'    => $tab->save(...),
            'version' => defined('TAXMOD_MANUFACTURING_VERSION') ? (string) TAXMOD_MANUFACTURING_VERSION : '',
        ]];
    }

    public static function settings(): ProductionSettings
    {
        $stored = get_option(self::OPTION, []);

        return ProductionSettings::fromArray(is_array($stored) ? $stored : []);
    }

    /**
     * The stock's label templates, «category: name» (D-1397); empty without the stock module.
     *
     * @return array<int, string>
     */
    private static function labelTemplates(): array
    {
        if (! class_exists(\TaxmodStock\WordPress\StockService::class) || ! method_exists(\TaxmodStock\WordPress\StockService::class, 'labelTemplates')) {
            return [];
        }

        $out = [];

        foreach ((new \TaxmodStock\WordPress\StockService())->labelTemplates()->all() as $id => $template) {
            $out[(int) $id] = trim(((string) ($template['category'] ?? '')) . ': ' . ((string) ($template['name'] ?? '#' . $id)), ': ');
        }

        asort($out, SORT_NATURAL);

        return $out;
    }

    public function render(): string
    {
        $html  = '';
        $error = get_transient(self::ERROR . get_current_user_id());

        if (is_string($error) && $error !== '') {
            delete_transient(self::ERROR . get_current_user_id());
            $html .= '<div class="notice notice-error"><p>' . esc_html($error) . '</p></div>';
        }

        $rows    = [];
        $entries = array_map(null, array_keys(self::settings()->deadlines), array_values(self::settings()->deadlines));
        $entries = array_merge($entries, array_fill(0, self::SPARE_ROWS, [null, null]));

        foreach ($entries as $i => [$channel, $days]) {
            $id     = 'taxmod-production-channel-' . $i;
            $rows[] = [
                'label'   => $channel === null ? __('New channel', 'taxmod-manufacturing') : (string) $channel,
                'for'     => $id,
                'control' => ListPage::field(InputKind::Line, 'taxmod_production_channel[]', (string) $channel, ['id' => $id, 'size' => 30, 'placeholder' => __('Sales channel', 'taxmod-manufacturing')]) . ' '
                    . ListPage::field(InputKind::Number, 'taxmod_production_days[]', (string) $days, ['label' => __('Days', 'taxmod-manufacturing'), 'min' => '0', 'step' => '1']) . ' ' . esc_html__('Days', 'taxmod-manufacturing'),
                'hint'    => __('Deadline of build-to-order: date = sale date + these days. A handling time on the sale itself takes precedence. Clearing the channel deletes the row.', 'taxmod-manufacturing'),
            ];
        }

        $templates = self::labelTemplates();

        if ($templates !== []) {
            $current = self::settings()->label;
            $options = [0 => __('— none —', 'taxmod-manufacturing')] + $templates;

            $rows[] = ['label' => __('Default production label', 'taxmod-manufacturing'), 'for' => 'taxmod-production-label',
                'control' => SelectMarkup::of('taxmod_production_label', $options, (string) $current, false, '', ['id' => 'taxmod-production-label']),
                'hint' => __('Applies to finished pieces when neither material nor division names a label.', 'taxmod-manufacturing')];
        }

        // Nacht-Review 12.12. (fertigung-a 24, D-1715): an amount of money stands with two decimals («38,50», not «38,5»).
        $money  = static fn (float $amount): string => DecimalText::padded(DecimalText::stored($amount, 2), 2);
        // D-1425: the price of a completed board.
        $rows[] = ['label' => __('Hourly wage', 'taxmod-manufacturing'), 'for' => 'taxmod-production-wage',
            'control' => ListPage::field(InputKind::Decimal, 'taxmod_production_wage', $money(self::settings()->wage), ['id' => 'taxmod-production-wage', 'size' => 6]) . ' ' . esc_html__('€ per hour', 'taxmod-manufacturing'),
            'hint' => __('Labour cost for the manufacturing price: production time per piece and staging times this wage. Applies from the next completion; completed pieces keep their price.', 'taxmod-manufacturing')];
        $rows[] = ['label' => __('Staging', 'taxmod-manufacturing'), 'for' => 'taxmod-production-setup',
            'control' => ListPage::field(InputKind::Decimal, 'taxmod_production_setup', (string) round(self::settings()->setupHours, 2), ['id' => 'taxmod-production-setup', 'size' => 6]) . ' ' . esc_html__('Hours per order', 'taxmod-manufacturing'),
            'hint' => __('Spread over the order\'s pieces and shown as its own row in the price.', 'taxmod-manufacturing')];
        // Stefan 02.01.2027 (card): the work of ordering bare boards, once per purchase order, spread over its boards by quantity.
        $rows[] = ['label' => __('Work per board order', 'taxmod-manufacturing'), 'for' => 'taxmod-production-board-order',
            'control' => ListPage::field(InputKind::Decimal, 'taxmod_production_board_order', (string) round(self::settings()->boardOrderHours, 2), ['id' => 'taxmod-production-board-order', 'size' => 6]) . ' ' . esc_html__('Hours per purchase order', 'taxmod-manufacturing'),
            'hint' => __('Times the hourly wage, spread over the bare boards of a purchase order by quantity at the goods receipt; adds to their landed price. 0 switches it off. Applies to orders received from now on.', 'taxmod-manufacturing')];
        // Stefan 06.12.2026: solder, flux, power, tip wear — flat per solder joint, with a minimum per board.
        $rows[] = ['label' => __('Consumables per solder joint', 'taxmod-manufacturing'), 'for' => 'taxmod-production-joint-rate',
            'control' => ListPage::field(InputKind::Decimal, 'taxmod_production_joint_rate', (string) round(self::settings()->jointRate, 4), ['id' => 'taxmod-production-joint-rate', 'size' => 6]) . ' ' . esc_html__('€ per solder joint', 'taxmod-manufacturing'),
            'hint' => __('Solder joints per piece = pins of the parts list positions (otherwise the part\'s pin count, otherwise 2 per part). Kits have no consumables. Applies from the next completion.', 'taxmod-manufacturing')];
        $rows[] = ['label' => __('Minimum consumables', 'taxmod-manufacturing'), 'for' => 'taxmod-production-joint-minimum',
            'control' => ListPage::field(InputKind::Decimal, 'taxmod_production_joint_minimum', $money(self::settings()->jointMinimum), ['id' => 'taxmod-production-joint-minimum', 'size' => 6]) . ' ' . esc_html__('€ per piece', 'taxmod-manufacturing'),
            'hint' => __('Minimum amount per fitted piece when the solder joints give less.', 'taxmod-manufacturing')];
        $rows[] = ['label' => __('Included in consumables', 'taxmod-manufacturing'), 'for' => 'taxmod-production-consumables',
            'control' => ListPage::field(InputKind::Line, 'taxmod_production_consumables', self::settings()->consumables, ['id' => 'taxmod-production-consumables', 'size' => 60]),
            'hint' => __('Appears in the offer text with the consumables (placeholder {verbrauch_inhalt}).', 'taxmod-manufacturing')];

        $rows[] = ['label' => __('Skip planning', 'taxmod-manufacturing'), 'for' => '',
            'control' => ListPage::field(InputKind::Switch, 'taxmod_production_skip_planning', self::settings()->skipPlanning ? '1' : '0'),
            'hint' => __('A new order starts directly in «In staging»; you choose pieces, container and build plans in the dialog «New order». For changes «← In planning» still works.', 'taxmod-manufacturing')];

        // Stefan 27.12.2026: off by default; on, «Delete» lists the parts and books them back before the order goes.
        $rows[] = ['label' => __('Return the container on delete', 'taxmod-manufacturing'), 'for' => '',
            'control' => ListPage::field(InputKind::Switch, 'taxmod_production_clear_on_delete', self::settings()->clearOnDelete ? '1' : '0'),
            'hint' => __('When on, «Delete» first cancels the order\'s transfers into the container: the parts go back to the places they came from. The dialog lists them before. Off: whatever lies in the container stays there.', 'taxmod-manufacturing')];

        // Stefan 28.12.2026: with the stock's process pages the goods-in place stands on this page (a line of the stock) and the
        // test place on Prozesse › Wareneingang ({@see testPlaceLine()}, the last line); an older stock keeps both on its basic settings.
        if (self::processPages()) {
            // D-1521: a settings page in three columns, like the lines the stock adds below (Prüftor 28.12.: one look per page).
            return $html . ListPage::settings($rows);
        }

        $stock = class_exists(\TaxmodStock\WordPress\Admin\SettingsPage::class) && method_exists(\TaxmodStock\WordPress\Admin\SettingsPage::class, 'url')
            // Nacht-Review 12.12. (fertigung-a 12): through the renderer, which decides the tab (D-1680).
            ? ' ' . OrdersPage::linkTo(\TaxmodStock\WordPress\Admin\SettingsPage::url(), __('To the stock\'s basic settings', 'taxmod-manufacturing'))
            : '';

        // G24 (Stefan 21.12.): no own heading — the tab «Fertigung» names it already.
        return $html . ListPage::settings($rows)
            . '<p>' . esc_html__('You set the places «Production goods in» and «Test» in the stock.', 'taxmod-manufacturing') . $stock . '</p>';
    }

    /**
     * Prüftor 28.12.2026: the pointer to the place «Test» stands under every line of the page, also under the lines the stock
     * adds — so it is a line of its own, added last ({@see \Taxmod\WordPress\Admin\SettingsScreen::TAB_LINES_FILTER}).
     * Nothing to save: the place is set on Prozesse › Wareneingang.
     *
     * @param mixed $lines
     * @return array<int, mixed>
     */
    public static function testPlaceLine(mixed $lines, string $tab = ''): array
    {
        $lines = is_array($lines) ? $lines : [];

        if ($tab !== self::SLUG || ! self::processPages()) {
            return $lines;
        }

        $lines[] = ['label' => __('Place «Test»', 'taxmod-manufacturing'),
            'control' => OrdersPage::linkTo(\Taxmod\WordPress\Admin\SettingsScreen::tabUrl('inbound'), __('To goods in', 'taxmod-manufacturing')),
            'hint' => __('The place «Test» is set under Processes › Goods in.', 'taxmod-manufacturing'),
            'save' => static function (array $post): void {
            }];

        return $lines;
    }

    /** Whether the stock draws Einstellungen › Prozesse. */
    private static function processPages(): bool
    {
        return class_exists(\TaxmodStock\WordPress\Admin\ProcessSettings::class) && \TaxmodStock\WordPress\Admin\ProcessSettings::active();
    }

    /** @param array<string, mixed> $post already unslashed by the modeller */
    public function save(array $post): void
    {
        if (! isset($post['taxmod_production_channel'])) {
            return;
        }

        $channels = array_map(static fn ($v): string => sanitize_text_field((string) $v), (array) $post['taxmod_production_channel']);
        $days     = array_map(static fn ($v): string => sanitize_text_field((string) $v), (array) ($post['taxmod_production_days'] ?? []));

        // D-1501: the number format is read at the boundary, in one place; the core gets the stored form. What is no number goes on
        // as typed, so the core names it in its refusal.
        $amount = static function (string $typed): string {
            $typed = sanitize_text_field($typed);

            return DecimalText::typed($typed) ?? $typed;
        };

        try {
            update_option(self::OPTION, ProductionSettings::fromRows(array_values($channels), array_values($days), absint($post['taxmod_production_label'] ?? 0),
                $amount((string) ($post['taxmod_production_wage'] ?? '')), $amount((string) ($post['taxmod_production_setup'] ?? '')),
                $amount((string) ($post['taxmod_production_joint_rate'] ?? '')), $amount((string) ($post['taxmod_production_joint_minimum'] ?? '')),
                isset($post['taxmod_production_consumables']) ? sanitize_text_field((string) $post['taxmod_production_consumables']) : null,
                isset($post['taxmod_production_skip_planning']) ? (string) $post['taxmod_production_skip_planning'] === '1' : self::settings()->skipPlanning,
                isset($post['taxmod_production_clear_on_delete']) ? (string) $post['taxmod_production_clear_on_delete'] === '1' : self::settings()->clearOnDelete,
                $amount((string) ($post['taxmod_production_board_order'] ?? '')))->toArray(), false);
        } catch (ManufacturingError $e) {
            $message = $e->reason === 'not_an_amount'
                /* translators: %s: the setting and the value given */
                ? __('Hourly wage, staging, work per board order and consumables are numbers from 0, e.g. 15, 0,5 or 0,01 (%s).', 'taxmod-manufacturing')
                /* translators: %s: the channel and the value given */
                : __('The deadline must be a whole number of days from 0 (%s).', 'taxmod-manufacturing');
            set_transient(self::ERROR . get_current_user_id(), sprintf($message, $e->detail), 60);
        }
    }
}
