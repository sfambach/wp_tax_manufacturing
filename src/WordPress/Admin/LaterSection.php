<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\Core\Description\InputKind;
use Taxmod\WordPress\Admin\Bar;
use Taxmod\WordPress\Admin\ListPage;
use Taxmod\WordPress\Admin\Table;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\WordPress\ManufacturingService;

/**
 * D-1652 «später bestücken», D-1653 «Nicht im Lieferumfang»: what the order's head and the test's end show and ask of the
 * positions fitted later.
 *
 * ```mermaid
 * flowchart LR
 *   L["später"] -->|Nachbestücken| N["gebucht"]
 *   N -.Stornieren.-> L
 *   L -->|"Fertiggestellt: Nicht im Lieferumfang"| V["Vermerk am Auftrag"]
 *   V -.Zurück in Test.-> L
 * ```
 *
 * @see /mnt/project-files/taxmod-fertigung/spaeter-bestuecken/vorschlag.md
 */
final class LaterSection
{
    /** Refill the ticked open positions — books their parts for the finished boards. */
    public const REFILL = 'taxmod_manufacturing_refill';

    /** Take ticked refills back as a Storno; the positions are «später» again. */
    public const CANCEL_REFILL = 'taxmod_manufacturing_cancel_refill';

    /** Mark the posted positions «später bestücken» (the material rows of «Bereitstellung»). */
    public const DEFER = 'taxmod_manufacturing_defer';

    public const ACTIONS = [self::REFILL, self::CANCEL_REFILL, self::DEFER];

    /** The key of a ticked material row of «Bereitstellung»: `mat:<material>`. */
    public const MATERIAL = 'mat:';

    /** The name of the choice fields at «Fertiggestellt»: `later[assembly:position]` = refill | omit. */
    public const CHOICE = 'later';

    /** @var array<int, list<array{assembly: int, position: int, ref: string, thing: int}>> order → open positions */
    private array $open = [];

    /** @var array<int, array<int, string>> order → material names */
    private array $names = [];

    public function __construct(private readonly ManufacturingService $service, private readonly string $nonce, private readonly string $tab)
    {
    }

    /**
     * «Nachbestückung offen: JP1 · Nicht im Lieferumfang: JP2» — empty when nothing is deferred.
     *
     * @param array<int, list<array<string, mixed>>> $lists revision → positions, from the parts lists
     */
    public static function note(BuildOrder $order, array $lists): string
    {
        [$later, $omitted] = self::refs($order, $lists);
        $parts = [];

        if ($later !== []) {
            /* translators: %s: reference designators */
            $parts[] = sprintf(__('Later fitting open: %s', 'taxmod-manufacturing'), implode(', ', $later));
        }

        if ($omitted !== []) {
            /* translators: %s: reference designators */
            $parts[] = sprintf(__('Not included: %s', 'taxmod-manufacturing'), implode(', ', $omitted));
        }

        return implode(' · ', $parts);
    }

    /**
     * Stefan 26.12. «Ausschuss und Nachbestücken sollten eigene Tabs sein … das sind Positionen»: the tab «Nachbestücken» — each
     * deferred position and each refill as a row of one table, refills with their Storno; ticks and buttons belong to the
     * tab's own form.
     *
     * @param array<int, list<array<string, mixed>>> $lists
     * @param array<int, string> $labels
     * @return array{0: string, 1: int} the tab ('' when nothing is deferred or refilled), and how many rows it counts
     */
    public function tab(BuildOrder $order, array $lists, array $labels): array
    {
        if (! $this->service->canDefer()) {
            return ['', 0];
        }

        $refills = array_values(array_filter($this->service->refillsOf($order), static fn (array $r): bool => ! $r['cancelled']));
        $open    = [];
        $refRows = [];

        foreach ($lists as $rows) {
            foreach ($rows as $row) {
                $refRows[(int) $row['id']] = (string) $row['ref'];
            }
        }

        foreach ($order->assemblies as $part) {
            foreach ($lists[$part->revision] ?? [] as $row) {
                $position = (int) $row['id'];

                if (in_array($position, $part->deferred(), true)) {
                    $open[] = [$part, $position, (string) $row['ref'], (int) $row['thing'], in_array($position, $part->notSupplied, true)];
                }
            }
        }

        if ($open === [] && $refills === []) {
            return ['', 0];
        }

        $form  = 'taxmod-mf-later-' . $order->id;
        $live  = ! in_array($order->step, ['order_cancelled', 'order_failed'], true);
        $names = $labels + $this->service->labelsOf(array_values(array_unique([...array_column($open, 3), ...array_merge([], ...array_map(static fn (array $r): array => array_keys($r['lines']), $refills))])));
        $tick  = static fn (string $name, string $value): string => ListPage::field(InputKind::Tick, $name . '[]', $value, ['form' => $form, 'label' => __('Select', 'taxmod-manufacturing')]);
        // D-1693: the refills are taken back as the ticked ones — a Storno of many, both rights; without them no tick, no button.
        $cancelMany = \TaxmodManufacturing\WordPress\ManufacturingRights::mayCancelMany();
        // Nacht-Review 12.12. (Rückwege, fertigung-a 1; D-1611, D-1693): each refill has its own Storno in its row.
        $cancelOne  = $this->service->canCancelScrap() && current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL);
        $badge      = static fn (string $kind, string $text): string => '<span class="taxmod-mf-status taxmod-mf-status-' . $kind . '">' . esc_html($text) . '</span>';
        $rows       = [];

        foreach ($open as [$part, $position, $ref, $thing, $omitted]) {
            $rows[] = [
                $live ? $tick('pick', $part->id . ':' . $position) : '',
                '<strong>' . esc_html($ref === '' ? '#' . $position : $ref) . '</strong>',
                esc_html($names[$thing] ?? '#' . $thing),
                '',
                $omitted ? $badge('info', __('not included', 'taxmod-manufacturing')) : $badge('warn', __('fit later', 'taxmod-manufacturing')),
                '',
            ];
        }

        foreach ($refills as $refill) {
            $first = true;

            foreach ($refill['lines'] as $thing => $qty) {
                $rows[] = [
                    $first && $live && $cancelMany ? $tick('refill_deal', (string) $refill['deal']) : '',
                    $first ? '<strong>' . esc_html(($refRows[$refill['position']] ?? '') ?: '#' . $refill['position']) . '</strong>' : '',
                    esc_html($names[$thing] ?? '#' . $thing) . ' ' . esc_html(ListPage::number(abs((float) $qty))),
                    // Nacht-Review 12.12. (fertigung-a 20): the day as the site writes it.
                    $first ? esc_html(ListPage::date((string) $refill['date']) ?: (string) $refill['date']) : '',
                    $first ? $badge('ok', __('fitted later', 'taxmod-manufacturing')) : '',
                    $first && $live && $cancelOne ? ListPage::iconButton(ListPage::ICON_UNDO, __('Cancel: book the later fitting back, the position is «fit later» again', 'taxmod-manufacturing'), '', 'action', self::CANCEL_REFILL, $form, '',
                        add_query_arg('row', (string) $refill['deal'], admin_url('admin-post.php')),
                        attributes: OrdersPage::asks(__('Cancel the later fitting? The consumption is booked back, the position is «fit later» again.', 'taxmod-manufacturing'))) : '',
                ];
                $first = false;
            }
        }

        // Stage 2.0 item 61 (Nacht-Review 12.12., fertigung-a 17): the actions on the ticked rows stand in one bar, as every list has them.
        $buttons = ! $live ? '' : Bar::buttons([array_values(array_filter([
            $open !== [] ? ListPage::button(__('Fit later now', 'taxmod-manufacturing'), '', false, 'action', self::REFILL, $form, ['title' => __('Fit the ticked open positions now: their consumption for the finished pieces is booked, the note is dropped.', 'taxmod-manufacturing')]) : '',
            $refills !== [] && $cancelMany ? ListPage::button(__('Cancel later fitting', 'taxmod-manufacturing'), '', false, 'action', self::CANCEL_REFILL, $form, ['title' => __('Book the ticked later fittings back; the positions are «fit later» again.', 'taxmod-manufacturing')]) : '',
        ]))]);

        $formHtml = ! $live ? '' : '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field($this->nonce, '_wpnonce', true, false)
            . '<input type="hidden" name="order" value="' . esc_attr((string) $order->id) . '"><input type="hidden" name="tab" value="' . esc_attr($this->tab) . '">'
            . '<input type="hidden" name="ansicht" value="' . esc_attr(OrdersPage::TAB_LATER) . '"></form>';

        return [$formHtml
            . '<p class="description">' . esc_html__('«Fit later» does not block Done and Test. On finishing, every open position is fitted later or noted as «not included».', 'taxmod-manufacturing') . '</p>'
            . $buttons
            . Table::plain([[__('Select all', 'taxmod-manufacturing')], [__('Reference', 'taxmod-manufacturing')], [__('Material', 'taxmod-manufacturing')], [__('Date', 'taxmod-manufacturing')], [__('Status', 'taxmod-manufacturing')], [__('Functions', 'taxmod-manufacturing')]],
                $rows, '', 'taxmod-mf-ledger' . ($live ? ' taxmod-mf-ticks' : '')),
            count($open) + count($refills)];
    }

    /**
     * D-1653: the question of «Fertiggestellt» — for each position still «später», «Nachbestücken» or «Nicht im Lieferumfang».
     * Empty when nothing is open. Never `required`: an unanswered required radio in a dialog blocks the submit without a word
     * (his report 17.11. 21:56, E23 at «Bestanden» of a row); the service refuses an unanswered one and names its positions.
     */
    public function choices(BuildOrder $order, string $form): string
    {
        // One read per order, however many dialogs ask (CD-7: the test list draws one per board).
        $this->open[$order->id] ??= $this->service->openLater($order);
        $open = $this->open[$order->id];

        if ($open === []) {
            return '';
        }

        $names = $this->names[$order->id] ??= $this->service->labelsOf(array_values(array_unique(array_column($open, 'thing'))));
        $rows  = [];

        foreach ($open as $o) {
            $name  = self::CHOICE . '[' . $o['assembly'] . ':' . $o['position'] . ']';
            // Inside the dialog's own form no `form` attribute: an empty one would tie the radio to no form at all (the drawer
            // leaves an empty attribute out).
            $rows[] = ['<strong>' . esc_html($o['ref'] === '' ? '#' . $o['position'] : $o['ref']) . '</strong> ' . esc_html($names[$o['thing']] ?? '#' . $o['thing']),
                ListPage::field(InputKind::Choice, $name, '', ['form' => $form, 'choices' => [
                    'refill' => __('Fit later now', 'taxmod-manufacturing'),
                    'omit'   => __('Not included', 'taxmod-manufacturing'),
                ]])];
        }

        return '<p><strong>' . esc_html__('Open positions', 'taxmod-manufacturing') . '</strong></p>' . Table::plain([], $rows, '', 'taxmod-mf-later-choices')
            . '<p class="description">' . esc_html__('«Fit later now» books the part for the finished pieces. «Not included» goes as a note onto the order and into the sales text; «← Back to test» takes it back.', 'taxmod-manufacturing') . '</p>';
    }

    /**
     * The answers sent with «Fertiggestellt», sanitized.
     *
     * @return array<string, string> "assembly:position" → refill | omit
     */
    public static function chosen(): array
    {
        $out = [];

        foreach ((array) wp_unslash($_POST[self::CHOICE] ?? []) as $key => $value) {
            $parts = array_map('absint', explode(':', (string) $key));
            $value = sanitize_key((string) $value);

            if (count($parts) === 2 && $parts[0] > 0 && $parts[1] > 0 && in_array($value, ['refill', 'omit'], true)) {
                $out[$parts[0] . ':' . $parts[1]] = $value;
            }
        }

        return $out;
    }

    /**
     * The ticked open positions, sanitized: a row's own `pick[]`, else the positions of the ticked material rows of
     * «Bereitstellung» (`defer` for «Später bestücken», `undefer` for «Doch jetzt bestücken»).
     *
     * @return list<array{0: int, 1: int}> assembly, position
     */
    public static function picked(string $map = ''): array
    {
        $out    = [];
        $values = (array) wp_unslash($_POST['pick'] ?? []);

        if ($values === [] && $map !== '') {
            $rows = (array) wp_unslash($_POST[$map] ?? []);

            foreach ((array) wp_unslash($_POST['selected'] ?? []) as $key) {
                $key = (string) $key;

                if (str_starts_with($key, self::MATERIAL)) {
                    array_push($values, ...array_values((array) ($rows[absint(substr($key, strlen(self::MATERIAL)))] ?? [])));
                }
            }
        }

        foreach ($values as $value) {
            $parts = array_map('absint', explode(':', (string) $value));

            if (count($parts) === 2 && $parts[0] > 0 && $parts[1] > 0) {
                $out[] = [$parts[0], $parts[1]];
            }
        }

        return $out;
    }

    /**
     * @param array<int, list<array<string, mixed>>> $lists
     * @return array{0: list<string>, 1: list<string>} refs fitted later, refs not supplied
     */
    private static function refs(BuildOrder $order, array $lists): array
    {
        $later   = [];
        $omitted = [];

        foreach ($order->assemblies as $part) {
            if ($part->deferred() === []) {
                continue;
            }

            foreach ($lists[$part->revision] ?? [] as $row) {
                $position = (int) ($row['id'] ?? 0);
                $ref      = (string) ($row['ref'] ?? '') ?: '#' . $position;

                if (in_array($position, $part->later, true)) {
                    $later[] = $ref;
                } elseif (in_array($position, $part->notSupplied, true)) {
                    $omitted[] = $ref;
                }
            }
        }

        return [$later, $omitted];
    }
}
