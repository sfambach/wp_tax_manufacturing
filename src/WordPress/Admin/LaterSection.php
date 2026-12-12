<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\Core\Description\InputKind;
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
            $parts[] = sprintf(__('Nachbestückung offen: %s', 'taxmod-manufacturing'), implode(', ', $later));
        }

        if ($omitted !== []) {
            /* translators: %s: reference designators */
            $parts[] = sprintf(__('Nicht im Lieferumfang: %s', 'taxmod-manufacturing'), implode(', ', $omitted));
        }

        return implode(' · ', $parts);
    }

    /**
     * The head's row «Nachbestückung»: each deferred position with its state, each refill with its Storno; the ticks and
     * buttons belong to a form of their own (forms do not nest).
     *
     * @param array<int, list<array<string, mixed>>> $lists
     * @param array<int, string> $labels
     * @return array{0: ?array{label: string, control: string, hint: string}, 1: string} the row, and the form it sends
     */
    public function headRow(BuildOrder $order, array $lists, array $labels): array
    {
        if (! $this->service->canDefer()) {
            return [null, ''];
        }

        $refills = array_values(array_filter($this->service->refillsOf($order), static fn (array $r): bool => ! $r['cancelled']));
        $open    = [];

        foreach ($order->assemblies as $part) {
            foreach ($lists[$part->revision] ?? [] as $row) {
                $position = (int) $row['id'];

                if (in_array($position, $part->deferred(), true)) {
                    $open[] = [$part, $position, (string) $row['ref'], (int) $row['thing'], in_array($position, $part->notSupplied, true)];
                }
            }
        }

        if ($open === [] && $refills === []) {
            return [null, ''];
        }

        $form  = 'taxmod-mf-later-' . $order->id;
        $live  = ! in_array($order->step, ['order_cancelled', 'order_failed'], true);
        $names = $labels + $this->service->labelsOf(array_values(array_unique([...array_column($open, 3), ...array_merge([], ...array_map(static fn (array $r): array => array_keys($r['lines']), $refills))])));
        $tick  = static fn (string $name, string $value): string => ListPage::field(InputKind::Tick, $name . '[]', $value, ['form' => $form, 'label' => __('Auswählen', 'taxmod-manufacturing')]) . ' ';
        $items = '';
        // D-1693: the refills are taken back as the ticked ones — a Storno of many, both rights; without them no tick, no button.
        $cancelMany = \TaxmodManufacturing\WordPress\ManufacturingRights::mayCancelMany();
        // Nacht-Review 12.12. (Rückwege, fertigung-a 1; D-1611, D-1693): each refill has its own Storno in its row, with the
        // right to cancel alone — as scrap and picks have. It was missing, so the role «Fertigung» had no way back at all.
        $cancelOne  = $this->service->canCancelScrap() && current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL);

        foreach ($open as [$part, $position, $ref, $thing, $omitted]) {
            $items .= '<li>' . ($live ? $tick('pick', $part->id . ':' . $position) : '')
                . '<strong>' . esc_html($ref === '' ? '#' . $position : $ref) . '</strong> ' . esc_html($names[$thing] ?? '#' . $thing) . ' '
                . '<span class="taxmod-mf-status taxmod-mf-status-' . ($omitted ? 'info' : 'warn') . '">' . esc_html($omitted ? __('nicht im Lieferumfang', 'taxmod-manufacturing') : __('später bestücken', 'taxmod-manufacturing')) . '</span></li>';
        }

        $refRows = [];

        foreach ($lists as $rows) {
            foreach ($rows as $row) {
                $refRows[(int) $row['id']] = (string) $row['ref'];
            }
        }

        foreach ($refills as $refill) {
            $parts  = implode(', ', array_map(static fn (int $thing, float $qty): string => ($names[$thing] ?? '#' . $thing) . ' ' . ListPage::number(abs($qty)), array_keys($refill['lines']), $refill['lines']));
            $items .= '<li>' . ($live && $cancelMany ? $tick('refill_deal', (string) $refill['deal']) : '')
                . '<strong>' . esc_html(($refRows[$refill['position']] ?? '') ?: '#' . $refill['position']) . '</strong> '
                // Nacht-Review 12.12. (fertigung-a 20): the day as the site writes it.
                . esc_html(sprintf(__('nachbestückt am %1$s: %2$s', 'taxmod-manufacturing'), ListPage::date((string) $refill['date']) ?: (string) $refill['date'], $parts))
                . ($live && $cancelOne ? ' ' . ListPage::iconButton(ListPage::ICON_UNDO, __('Stornieren: Nachbestückung zurückbuchen, die Position ist wieder «später bestücken»', 'taxmod-manufacturing'), '', 'action', self::CANCEL_REFILL, $form, '',
                    add_query_arg('row', (string) $refill['deal'], admin_url('admin-post.php')),
                    attributes: OrdersPage::asks(__('Nachbestückung stornieren? Der Verbrauch wird zurückgebucht, die Position ist wieder «später bestücken».', 'taxmod-manufacturing'))) : '')
                . '</li>';
        }

        $buttons = ! $live ? '' : '<p>'
            . ($open !== [] ? ListPage::button(__('Nachbestücken', 'taxmod-manufacturing'), '', false, 'action', self::REFILL, $form, ['title' => __('Die angehakten offenen Positionen jetzt bestücken: ihr Verbrauch für die fertigen Stücke wird gebucht, der Vermerk fällt weg.', 'taxmod-manufacturing')]) . ' ' : '')
            . ($refills !== [] && $cancelMany ? ListPage::button(__('Nachbestückung stornieren', 'taxmod-manufacturing'), '', false, 'action', self::CANCEL_REFILL, $form, ['title' => __('Die angehakten Nachbestückungen zurückbuchen; die Positionen sind wieder «später bestücken».', 'taxmod-manufacturing')]) : '')
            . '</p>';

        $formHtml = ! $live ? '' : '<form method="post" id="' . esc_attr($form) . '" action="' . esc_url(admin_url('admin-post.php')) . '">' . wp_nonce_field($this->nonce, '_wpnonce', true, false)
            . '<input type="hidden" name="order" value="' . esc_attr((string) $order->id) . '"><input type="hidden" name="tab" value="' . esc_attr($this->tab) . '"></form>';

        return [['label' => __('Nachbestückung', 'taxmod-manufacturing'), 'control' => '<ul class="taxmod-mf-booked">' . $items . '</ul>' . $buttons,
            'hint' => __('«Später bestücken» blockiert Fertig und Test nicht. Beim Fertigstellen wird jede offene Position nachbestückt oder als «nicht im Lieferumfang» vermerkt.', 'taxmod-manufacturing')], $formHtml];
    }

    /**
     * D-1653: the question of «Fertiggestellt» — for each position still «später», «Nachbestücken» or «Nicht im Lieferumfang».
     * Empty when nothing is open. `$required` stays off in a form several actions share: an unanswered required radio there
     * would block all of them without a word (his report 17.11. 21:56); the service refuses an unanswered one instead.
     */
    public function choices(BuildOrder $order, string $form, bool $required = true): string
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
                ListPage::field(InputKind::Choice, $name, '', ['form' => $form, 'required' => $required, 'choices' => [
                    'refill' => __('Nachbestücken', 'taxmod-manufacturing'),
                    'omit'   => __('Nicht im Lieferumfang', 'taxmod-manufacturing'),
                ]])];
        }

        return '<p><strong>' . esc_html__('Offene Positionen', 'taxmod-manufacturing') . '</strong></p>' . Table::plain([], $rows, '', 'taxmod-mf-later-choices')
            . '<p class="description">' . esc_html__('«Nachbestücken» bucht das Teil für die fertigen Stücke. «Nicht im Lieferumfang» kommt als Vermerk an den Auftrag und in den Verkaufstext; «← Zurück in Test» nimmt ihn zurück.', 'taxmod-manufacturing') . '</p>';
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
