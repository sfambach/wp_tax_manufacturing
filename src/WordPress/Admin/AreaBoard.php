<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\Core\Tile\Tile;
use Taxmod\Core\Tile\TileLane;
use Taxmod\WordPress\Admin\Tiles;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\WordPress\ManufacturingService;

/**
 * Stefan 02.01.2027 («bei Entwicklung und Fertigung machen wir doch eine Übersichtsseite … die zuletzt geöffneten Pläne, Projekte.
 * Und von Fertigung die zuletzt geänderten Pläne, Bereitstellung, Bau»; design B chosen 13:42 UTC): what a click on the area
 * «Entwicklung & Fertigung» shows — a row of picture cards of the projects and revisions opened last, then a column per stage with
 * its count and the orders changed last. Drawn with the modeller's shared cards and lanes, so other areas can have the same.
 */
final class AreaBoard
{
    /** The area of the logistics menu this overview belongs to. */
    public const AREA = 'production';

    /** So many projects and revisions the row shows. */
    private const OPENED = 8;

    /** So many orders a stage column shows. */
    private const PER_LANE = 4;

    /** The stages as columns: the view (menu point) → the steps it holds and the colour of its stripe. */
    private const LANES = [
        'order_planned'  => [['order_planned'], 'grey'],
        'order_staging'  => [['order_staging'], 'amber'],
        'order_building' => [['order_building'], 'blue'],
        'final_check'    => [['order_test'], 'violet'],
    ];

    public function __construct(private readonly ManufacturingService $service = new ManufacturingService(), private readonly OrdersPage $page = new OrdersPage())
    {
    }

    /**
     * Whether the modeller draws picture cards and stage lanes. Prüftor: replace by the modeller's minimum version once it is set (D-1422).
     */
    public static function available(): bool
    {
        return class_exists(TileLane::class) && method_exists(Tiles::class, 'lanes');
    }

    /** The filter `taxmod_logistics_area_board` of the stock: this overview for the area, anything else passes. */
    public static function forArea(mixed $html, mixed $area): string
    {
        if ($area !== self::AREA || ! self::available() || ! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE)) {
            return (string) $html;
        }

        try {
            return (new self())->render();
        } catch (ManufacturingError) {
            // The area's usual overview stays when the model cannot answer; the order pages say why.
            return (string) $html;
        }
    }

    public function render(): string
    {
        $labels = OrdersPage::viewLabels();

        return Tiles::pictures($this->openedCards(), __('Development · opened last', 'taxmod-manufacturing'), __('All projects', 'taxmod-manufacturing'),
            \TaxmodManufacturing\WordPress\Plugin::developmentProjects() ?? $this->page->url(['tab' => 'boxes']), __('No project or revision opened yet.', 'taxmod-manufacturing'))
            . Tiles::lanes($this->lanes($labels), __('Manufacturing · changed last', 'taxmod-manufacturing'), __('All orders', 'taxmod-manufacturing'), $this->page->url(['tab' => 'all']));
    }

    /** @return list<Tile> */
    private function openedCards(): array
    {
        $opened = $this->service->recentlyOpenedPlans(self::OPENED);

        if ($opened === []) {
            return [];
        }

        $revisions = array_values(array_map(static fn (array $o): int => $o['record'], array_filter($opened, static fn (array $o): bool => $o['kind'] === 'revision')));
        $projects  = array_values(array_map(static fn (array $o): int => $o['record'], array_filter($opened, static fn (array $o): bool => $o['kind'] === 'project')));
        $names     = $this->service->revisionNames($revisions) + $this->service->labelsOf($projects);
        $projectOf = [];

        foreach ($revisions as $revision) {
            $projectOf[$revision] = $this->service->projectOfRevision($revision);
        }

        $pictures = $this->service->picturesOf([...$revisions, ...$projects, ...array_values($projectOf)]);
        $cards    = [];

        foreach ($opened as $o) {
            $revision = $o['kind'] === 'revision';
            $cards[]  = new Tile(
                (string) ($names[$o['record']] ?? '#' . $o['record']),
                $revision ? ProjectPages::revisionUrl($o['record']) : ProjectPages::projectUrl($o['record']),
                picture: $pictures[$o['record']] ?? ($revision ? ($pictures[$projectOf[$o['record']] ?? 0] ?? '') : ''),
                kind: $revision ? __('Revision', 'taxmod-manufacturing') : __('Project', 'taxmod-manufacturing'),
                when: Tiles::when($o['at']),
            );
        }

        return $cards;
    }

    /**
     * @param array<string, string> $labels view → name
     * @return list<TileLane>
     */
    private function lanes(array $labels): array
    {
        $orders = array_values(array_filter($this->service->orders(), static function (BuildOrder $o): bool {
            foreach (self::LANES as [$steps]) {
                if (in_array($o->step, $steps, true)) {
                    return true;
                }
            }

            return false;
        }));
        $changed = $this->service->lastChangedOf($orders);
        // The newest change first; an order the changelog does not name sorts by its number, the newest first too.
        usort($orders, static fn (BuildOrder $a, BuildOrder $b): int => [($changed[$b->id] ?? ''), $b->id] <=> [($changed[$a->id] ?? ''), $a->id]);

        $shown = [];

        foreach (self::LANES as [$steps]) {
            $shown = [...$shown, ...array_slice(array_values(array_filter($orders, static fn (BuildOrder $o): bool => in_array($o->step, $steps, true))), 0, self::PER_LANE)];
        }

        $revisionOf = [];

        foreach ($shown as $order) {
            $revisionOf[$order->id] = (int) ($order->assemblies[0]->revision ?? 0);
        }

        $names     = $this->service->revisionNames(array_values(array_unique(array_filter($revisionOf))));
        $projects  = array_values(array_unique(array_map(static fn (BuildOrder $o): int => $o->project, $shown)));
        $pictures  = $this->service->picturesOf([...array_values($revisionOf), ...$projects]);
        $lanes     = [];

        foreach (self::LANES as $view => [$steps, $colour]) {
            $in    = array_values(array_filter($orders, static fn (BuildOrder $o): bool => in_array($o->step, $steps, true)));
            $tiles = [];

            foreach (array_slice($in, 0, self::PER_LANE) as $order) {
                $revision = $revisionOf[$order->id] ?? 0;
                $tiles[]  = new Tile(
                    $revision > 0 && isset($names[$revision]) ? $names[$revision] : $order->label,
                    $this->page->url(['auftrag' => $order->id, 'tab' => $order->step]),
                    picture: $pictures[$revision] ?? ($pictures[$order->project] ?? ''),
                    /* translators: 1: order number, 2: boards to build */
                    kind: sprintf(__('#%1$d · %2$d pcs.', 'taxmod-manufacturing'), $order->id, $order->count),
                    when: isset($changed[$order->id]) ? Tiles::when($changed[$order->id]) : '',
                );
            }

            $lanes[] = new TileLane($labels[$view] ?? $view, $this->page->url(['tab' => $view]), count($in), $tiles, $colour, __('No order.', 'taxmod-manufacturing'));
        }

        return $lanes;
    }
}
