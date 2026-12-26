<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress;

use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\Core\Demand;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\Core\Staging;
use TaxmodManufacturing\WordPress\Admin\OrdersPage;

/**
 * Stefan 04.12.2026 «Fertigungsauftrag anlegen … durchprozessieren»: a build order over MCP — the same steps as the buttons of Logistik › Fertigung, each through the service the page
 * uses, nothing of its own. One call, one step; each step that books stays one act, so its undo or the step back is the
 * page's own (D-1611).
 */
final class OrderAbility
{
    public const NAME = 'taxmod-manufacturing/order';

    /** step → what the call needs besides `order` */
    public const ACTIONS = ['read', 'create', 'set_box', 'staging', 'building', 'back', 'release_all', 'fit_finish', 'finish', 'pass', 'back_to_test', 'back_to_build', 'done', 'delete', 'reopen', 'reserve'];

    public function register(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        $id = ['type' => 'integer', 'minimum' => 1];

        wp_register_ability(self::NAME, [
            'label'               => __('Build order (Fertigung)', 'taxmod-manufacturing'),
            'description'         => __('Runs one step of a build order as the buttons of Logistik › Fertigung do. action: read (order), create (revision — the one revision built, its project follows (Stefan 26.12.2026); or project with its only plan —, count, box — left out: the only box of the project —, title — left out: «Fertigung <plan> · <revision>, <day>» —, kit, due; starts in Bereitstellung while the setting «Planung überspringen» is on, then only with a box), set_box (order, box), staging (order: Planung → Bereitstellung), building (order, reason when parts are missing), back (order: one step back; reservations are kept), release_all (order in Planung/Bereitstellung: all its reservations cancelled by Storno), fit_finish (order: every position fully fitted and boards completed, parts consumed from the box; boards, minutes, categories assembly→Material-Kategorie), finish (order, boards, minutes, categories; kits too go onto Test), pass (order, optional lots, test_minutes: boards passed into Wareneingang Produktion), back_to_test, back_to_build, done, delete (order out of Planung/Bereitstellung or an old Abgebrochen: reservations cancelled by Storno, the order removed; its act brings the order back without reservations), reopen, reserve (order, lines: [{thing, place, quantity, position}] — «Aus Bestand wählen»: reserves a material where it lies, consumed there at «Fertig» (D-1302); position keeps the line for a position whose material differs, D-1387). read lists missing: the positions still short (position, thing, missing). Answers the order as read afterwards, with its act where one was written.', 'taxmod-manufacturing'),
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'       => 'object',
                'properties' => [
                    'action'       => ['type' => 'string', 'enum' => self::ACTIONS],
                    'order'        => $id,
                    'project'      => $id,
                    'count'        => ['type' => 'string', 'description' => 'Boards to build, e.g. "10"'],
                    'box'          => $id,
                    'title'        => ['type' => 'string'],
                    'due'          => ['type' => 'string', 'description' => 'create: desired date YYYY-MM-DD; later changed in Planung only'],
                    'revision'     => array_merge($id, ['description' => 'create: the revision to build; the order\'s project follows from it']),
                    'revisions'    => ['type' => 'array', 'items' => $id, 'maxItems' => 1, 'description' => 'Older form of revision: one revision; default the project\'s only board'],
                    'kit'          => ['type' => 'boolean'],
                    'reason'       => ['type' => 'string', 'description' => 'building: why it starts with parts missing (D-1301)'],
                    'boards'       => ['type' => 'integer', 'minimum' => 1, 'description' => 'fit_finish/finish: boards to complete; default all ready'],
                    'minutes'      => ['type' => 'number', 'minimum' => 0, 'description' => 'Build time per board (D-1425)'],
                    'test_minutes' => ['type' => 'number', 'minimum' => 0],
                    'categories'   => ['type' => 'object', 'additionalProperties' => ['type' => 'integer'], 'description' => 'assembly id → Material-Kategorie of a board material not there yet'],
                    'lots'         => ['type' => 'array', 'items' => $id],
                    'lines'        => ['type' => 'array', 'description' => 'reserve: what to reserve where', 'items' => [
                        'type'                 => 'object',
                        'properties'           => ['thing' => $id, 'place' => $id, 'quantity' => ['type' => 'number', 'exclusiveMinimum' => 0], 'position' => $id],
                        'required'             => ['thing', 'place', 'quantity'],
                        'additionalProperties' => false,
                    ]],
                    'date'         => ['type' => 'string', 'description' => 'YYYY-MM-DD, default today'],
                    'request_key'  => ['type' => 'string', 'description' => 'Optional; a repeat with the same key writes nothing and answers the first answer.'],
                ],
                'required'             => ['action'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => fn (mixed $input = null): mixed => $this->run(is_array($input) ? $input : []),
            // The same rights as the page: «Fertigung», and to delete its own right (D-1632; Stefan 05.12.2026: delete replaces cancel).
            'permission_callback' => static fn (mixed $input = null): bool => current_user_can(ManufacturingRights::MANUFACTURE)
                && (! is_array($input) || ($input['action'] ?? '') !== 'delete' || current_user_can(ManufacturingRights::CANCEL)),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => false]],
        ]);
    }

    /** @param array<string, mixed> $input */
    public function run(array $input): mixed
    {
        $action = (string) ($input['action'] ?? '');

        if ($action === 'read') {
            return $this->guarded(fn (): array => $this->read(absint($input['order'] ?? 0)));
        }

        $work = fn (): mixed => $this->guarded(function () use ($action, $input): array {
            $answer = $this->step($action, $input);
            // Stefan 2026-12-18: a step set here takes the order's running clocks along, as on the page.
            (new ManufacturingService())->followTimes([absint($input['order'] ?? 0)]);

            return $answer;
        });
        $work = static fn (): mixed => class_exists(\TaxmodStock\WordPress\Plugin::class) && method_exists(\TaxmodStock\WordPress\Plugin::class, 'booking')
            ? \TaxmodStock\WordPress\Plugin::booking($work)
            : $work();

        return class_exists(\TaxmodStock\WordPress\Plugin::class) && method_exists(\TaxmodStock\WordPress\Plugin::class, 'once')
            ? \TaxmodStock\WordPress\Plugin::once(self::NAME, $input, $work)
            : $work();
    }

    /** @param callable(): array<string, mixed> $work */
    private function guarded(callable $work): array|\WP_Error
    {
        try {
            return $work();
        } catch (ManufacturingError $error) {
            return new \WP_Error('taxmod_manufacturing_' . $error->reason, (new OrdersPage())->message($error));
        } catch (\InvalidArgumentException | \RuntimeException $error) {
            return new \WP_Error('taxmod_manufacturing_refused', $error->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function step(string $action, array $input): array
    {
        $service = new ManufacturingService();
        $date    = (string) ($input['date'] ?? '');
        $today   = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : current_time('Y-m-d');
        $order   = absint($input['order'] ?? 0);
        $minutes = isset($input['minutes']) && is_numeric($input['minutes']) ? (float) $input['minutes'] : null;
        $tests   = isset($input['test_minutes']) && is_numeric($input['test_minutes']) ? (float) $input['test_minutes'] : null;
        $cats    = [];
        $act     = null;

        foreach ((array) ($input['categories'] ?? []) as $assembly => $category) {
            $cats[(int) $assembly] = absint($category);
        }

        if ($action !== 'create' && $order <= 0) {
            throw new \InvalidArgumentException(__('order missing.', 'taxmod-manufacturing'));
        }

        switch ($action) {
            case 'create':
                // Stefan 26.12.2026: an order builds one revision; the project follows from it.
                $listed   = isset($input['revisions']) ? array_values(array_filter(array_map('absint', (array) $input['revisions']))) : [];
                $revision = absint($input['revision'] ?? 0) ?: (count($listed) === 1 ? $listed[0] : 0);
                $project  = $revision > 0 ? $service->projectOfRevision($revision) : absint($input['project'] ?? 0);
                $box      = absint($input['box'] ?? 0);

                // e2e 14.12. (D-1766): without a box named, the project's only box, as the dialog fills it in.
                if ($box === 0 && ! array_key_exists('box', $input)) {
                    $boxes = $service->boxesOf($project);
                    $box   = count($boxes) === 1 ? (int) array_key_first($boxes) : 0;
                }

                $count = trim((string) ($input['count'] ?? '1'));
                $title = trim((string) ($input['title'] ?? ''));
                $kit   = (bool) ($input['kit'] ?? false);
                $due   = isset($input['due']) ? trim((string) $input['due']) : null;
                $order = $revision > 0
                    ? $service->createForRevision($revision, $count, $box > 0 ? $box : null, $title, $kit, $due)
                    : $service->create($project, $count, $box > 0 ? $box : null, $title, $listed === [] ? null : $listed, $kit, $due);
                break;
            case 'set_box':
                $service->setBox($order, absint($input['box'] ?? 0));
                break;
            case 'staging':
                $service->setStep($order, 'order_staging', $today);
                break;
            case 'building':
                $service->setStep($order, 'order_building', $today, $this->missing($service, $order), trim((string) ($input['reason'] ?? '')));
                break;
            case 'back':
                // Stefan 26.12.2026: back in planning the order keeps its reservations, as the page's «←» does.
                $service->stepBack($order);
                break;
            case 'release_all':
                if (! in_array($service->order($order)->step, ['order_planned', 'order_staging'], true)) {
                    throw ManufacturingError::unknownStatus('release_all');
                }

                $service->release($order, null);
                break;
            case 'fit_finish':
                $built = $service->order($order);
                $act   = $service->fitAllAndFinish($order, absint($input['boards'] ?? 0) ?: $built->count - $built->doneBoards(), $today, $cats, $minutes)['act'];
                break;
            case 'finish':
                $built = $service->order($order);
                $ready = $service->readyToFinish($built);
                $act   = $service->finishBuild($order, absint($input['boards'] ?? 0) ?: (int) min($ready ?: [0]), $today, $cats, $minutes)['act'];
                break;
            case 'pass':
                $lots = array_values(array_filter(array_map('absint', (array) ($input['lots'] ?? []))));
                $act  = $lots === [] ? $service->finishAll($order, $today, $tests) : $service->passBoards($order, $lots, $today, $tests);
                break;
            case 'back_to_test':
                $act = $service->backToTest($order, $today);
                break;
            case 'back_to_build':
                $act = $service->backToBuild($order, $today);
                break;
            case 'done':
                $service->setStep($order, 'order_done', $today);
                break;
            case 'delete':
                return ['action' => $action, 'act' => $service->delete($order), 'deleted' => $order];
            case 'reopen':
                $service->setStep($order, 'reopen', $today);
                break;
            case 'reserve':
                $service->reserve($order, self::reserveLines((array) ($input['lines'] ?? [])), $today);
                break;
            default:
                throw new \InvalidArgumentException(sprintf(/* translators: %s: action */ __('Unknown action %s.', 'taxmod-manufacturing'), $action));
        }

        return ['action' => $action, 'act' => $act ?: null] + $this->read($order);
    }

    /**
     * @param array<mixed> $lines
     * @return list<array{thing: int, from: int, qty: float, position?: int}>
     */
    private static function reserveLines(array $lines): array
    {
        return \TaxmodManufacturing\Core\ReserveLines::of($lines)
            ?? throw new \InvalidArgumentException(__('lines: each line needs thing, place and quantity > 0.', 'taxmod-manufacturing'));
    }

    /** D-1301: the parts still missing, counted as the page counts them before «In Fertigung». */
    private function missing(ManufacturingService $service, int $order): int
    {
        return Demand::missingRows($this->demand($service, $order));
    }

    /** @return array<int, list<array<string, mixed>>> */
    private function demand(ManufacturingService $service, int $order): array
    {
        $page    = new OrdersPage();
        $built   = $service->order($order);
        [$lists] = $page->context([$built]);
        $lists   = $service->assignedLists($built, $lists);
        $share   = $page->boxShare($service->orders(), $built) ?? $service->presentIn($built->box);

        return Demand::of($built->assemblies, $lists, $built->count, Staging::available($share, $service->reservationRows($order), $built->box));
    }

    /** @return array<string, mixed> */
    private function read(int $order): array
    {
        $service = new ManufacturingService();
        $built   = $service->order($order);
        $step    = $service->derived([$built])[0]->step;
        $ready   = in_array($step, ['order_building', 'order_test'], true) ? $service->readyToFinish($built) : [];

        return [
            'order'      => $built->id,
            'label'      => $built->label,
            'step'       => $step,
            'project'    => $built->project,
            'count'      => $built->count,
            'box'        => $built->box,
            'kit'        => $built->kit,
            'assemblies' => array_map(static fn (Assembly $a): array => ['id' => $a->id, 'revision' => $a->revision, 'done' => $a->done, 'tested' => $a->tested, 'ready' => $ready[$a->id] ?? 0, 'board_thing' => $a->boardThing()], $built->assemblies),
            'lots'       => $service->testLots($order),
            'missing'    => in_array($step, ['order_planned', 'order_staging', 'order_building'], true) ? Demand::shortRows($this->demand($service, $order)) : [],
            'url'        => (new OrdersPage())->url(['auftrag' => $built->id]),
        ];
    }
}
