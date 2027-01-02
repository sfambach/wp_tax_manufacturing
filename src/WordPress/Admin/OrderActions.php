<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\Core\Renderer\DecimalText;
use Taxmod\WordPress\Admin\ListPage;
use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\Core\Demand;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\Core\Positions;
use TaxmodManufacturing\Core\Staging;
use TaxmodManufacturing\Core\Stopwatch;
use TaxmodManufacturing\Core\TestReport;
use TaxmodManufacturing\WordPress\ManufacturingService;

/**
 * The acts of the orders page (admin-post): capability → nonce → validate → sanitize → act → back (CD-5, D-1254). Split
 * from the page at the architecture's word 16.11.: the page draws, this class acts.
 *
 * @see /mnt/project-files/taxmod-fertigung/spezifikation-fertigungsprozess.md
 */
final class OrderActions
{
    /** D-1612: the name ▶/⏸ of a duration field send in the head's form — start, stop, test_start, test_stop. */
    public const STOPWATCH = 'stopwatch';

    public function __construct(private readonly OrdersPage $page, private readonly ManufacturingService $service)
    {
    }

    /**
     * admin-post do=assign (D-1387): the material search's choice for one position becomes a reservation for it.
     *
     * @param array<string, string|int> $back
     */
    private function assign(int $order, string $today, array &$back): string
    {
        $chosen          = (array) ($_POST['assign'] ?? []);
        $thing           = absint($chosen['thing'] ?? 0);
        $place           = absint($chosen['place'] ?? 0);
        $qty             = (float) DecimalText::typed(sanitize_text_field(wp_unslash((string) ($chosen['quantity'] ?? '0'))));
        $position        = absint($_POST['position'] ?? 0);
        $back['auftrag'] = $order;

        if ($thing === 0) {
            return 'nothing_picked';
        }

        // Stefan 30.11. 19:34: the chosen stock (material and place) only joins the position as one more row, as if it had been
        // found; «Reservieren» or «Umbuchen» follow on that row like on any other. Nothing is booked here.
        $back['take'] = $position . ':' . $thing . ':' . $place . ':' . ($qty > 0.0 ? (string) $qty : '0');

        return 'taken';
    }

    /**
     * admin-post: capability → nonce → validate → sanitize → act → back to the page (CD-5). As an act (D-1254): an error the
     * page does not name itself becomes a message in the message field with the way back, never an empty page.
     */
    public function handle(string $action): void
    {
        $back = $this->page->url(['tab' => sanitize_key((string) ($_POST['tab'] ?? ''))]);

        ListPage::act(function () use ($action): string {
            $this->act($action);

            return '';
        }, $back);
    }

    private function act(string $action): void
    {
        if (! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::MANUFACTURE)) {
            $this->page->refuse(__('No permission.', 'taxmod-manufacturing'));
        }

        ListPage::nonce(OrdersPage::NONCE);

        $today = current_time('Y-m-d');
        $tab   = sanitize_key((string) ($_POST['tab'] ?? ''));
        $back  = ['tab' => $tab];

        try {
            if ($action === OrdersPage::BULK_DELETE) {
                if (! \TaxmodManufacturing\WordPress\ManufacturingRights::mayCancelMany()) {
                    $this->page->refuse(__('No permission.', 'taxmod-manufacturing'));
                }

                $back['msg'] = $this->deleteBulk(array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))), $back);
            } elseif ($action === OrdersPage::BULK_REOPEN) {
                // Nacht-Review 12.12., A9: only an ended order is taken up again; the others stay and are named.
                $refused = [];

                foreach (array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))) as $order) {
                    try {
                        $this->service->setStep($order, 'reopen', $today);
                    } catch (ManufacturingError $error) {
                        $refused[$order] = $this->page->message($error);
                    }
                }

                if ($refused !== []) {
                    $back['short'] = implode(',', array_keys($refused));
                    BulkReport::remember(__('Resume: not everything was taken up again', 'taxmod-manufacturing'), $refused);
                }

                $back['msg'] = $refused === [] ? 'reopened' : 'reopen_refused';
            } elseif ($action === OrdersPage::BULK_RELEASE) {
                $back['msg'] = $this->releaseBulk(array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))), $back);
            } elseif ($action === OrdersPage::BULK_BACK_TEST || $action === OrdersPage::BULK_BACK_BUILD) {
                $back['msg'] = $this->backBulk($action, array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))), $today, $back);
            } elseif ($action === OrdersPage::BULK_FINISH_ALL) {
                $back['msg'] = $this->finishAllBulk(array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))), $today, $back);
            } elseif ($action === OrdersPage::BULK_FIT_FINISH) {
                $back['msg'] = $this->fitFinishBulk(array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))), $today, $back);
            } elseif (in_array($action, OrdersPage::STEPPING, true)) {
                $back['msg'] = $this->stepBulk($action, array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? [])))), $today, $back);
            } elseif ($action === OrdersPage::BULK_PICK || $action === OrdersPage::BULK_RESERVE) {
                $back['msg'] = $this->pick(absint($_POST['order'] ?? 0), $today, $back, $action === OrdersPage::BULK_RESERVE);
            } elseif (in_array($action, OrdersPage::FITTING, true)) {
                $back['msg'] = $this->fitBulk(absint($_POST['order'] ?? 0), $action, $today, $back);
            } elseif ($action === OrdersPage::BULK_SCRAP) {
                $back['msg'] = $this->scrap(absint($_POST['order'] ?? 0), $today, $back);
            } elseif ($action === OrdersPage::CANCEL_SCRAP) {
                // D-1693: the row's own Storno asks the right to cancel; the ticked ones at once the right to change many too.
                if (! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL) || (absint($_GET['row'] ?? 0) === 0 && ! \TaxmodManufacturing\WordPress\ManufacturingRights::mayCancelMany())) {
                    $this->page->refuse(__('No permission.', 'taxmod-manufacturing'));
                }

                $back['msg'] = $this->cancelScrap(absint($_POST['order'] ?? 0), $back);
            } elseif ($action === StagingSection::CANCEL_PICK) {
                // D-1611, D-1693: a pick's Storno asks the right to cancel; the ticked ones at once the right to change many too.
                if (! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL) || (absint($_GET['row'] ?? 0) === 0 && ! \TaxmodManufacturing\WordPress\ManufacturingRights::mayCancelMany())) {
                    $this->page->refuse(__('No permission.', 'taxmod-manufacturing'));
                }

                $back['msg'] = $this->cancelPicks(absint($_POST['order'] ?? 0), $back);
            } elseif ($action === OrdersPage::CANCEL_CUT) {
                // Stefan 19.12.: one cut back as one Storno; the row's button asks the right to cancel.
                if (! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL)) {
                    $this->page->refuse(__('No permission.', 'taxmod-manufacturing'));
                }

                $back['auftrag'] = absint($_POST['order'] ?? 0);
                $back['act']     = $this->service->cancelCut($back['auftrag'], absint($_GET['row'] ?? 0));
                $back['msg']     = 'cut_cancelled';
            } elseif (in_array($action, LaterSection::ACTIONS, true)) {
                $back['msg'] = $this->later(absint($_POST['order'] ?? 0), $action, $today, $back);
            } elseif (in_array($action, TestSection::ACTIONS, true)) {
                $back['msg'] = $this->test(absint($_POST['order'] ?? 0), $action, $today, $back);
            } elseif ($action === StagingSection::REMEMBER || $action === StagingSection::FORGET) {
                // D-1737: a row button names «parts list material:alternative»; the ticked rows carry it as altof[key]. The parts
                // lists of the order's revisions change, nothing is booked.
                $back['auftrag'] = absint($_POST['order'] ?? 0);

                foreach (\TaxmodManufacturing\Core\Staging::alternativePairs(sanitize_text_field(wp_unslash((string) ($_GET['row'] ?? ''))), (array) ($_POST['selected'] ?? []), (array) ($_POST['altof'] ?? [])) as [$thing, $other]) {
                    $this->service->rememberAlternative($back['auftrag'], $thing, $other, $action === StagingSection::FORGET);
                }
                $back['msg'] = $action === StagingSection::FORGET ? 'alternative_forgotten' : 'alternative_remembered';
            } elseif ($action === StagingSection::WITHDRAW) {
                // Stefan 10.12.: the way back of «Bedarf anmelden», per row and ticked; nothing is booked.
                $back['auftrag'] = absint($_POST['order'] ?? 0);
                $things          = StagingSection::withdrawThings(sanitize_text_field(wp_unslash((string) ($_GET['row'] ?? ''))), (array) wp_unslash($_POST['selected'] ?? []));

                // F56, Stefan 19.12. «das Lager hat die Buchung abgelehnt»: a ticked material without registered demand is no refusal.
                $supply = $this->service->supplyOf($back['auftrag']);
                $things = array_values(array_filter($things, static fn (int $thing): bool => ($supply[$thing]['announced'] ?? 0.0) + ($supply[$thing]['drafted'] ?? 0.0) > 1e-9));

                if ($things === []) {
                    $back['msg'] = 'nothing_to_withdraw';
                } else {
                    $this->service->withdraw($back['auftrag'], $things);
                    $back['msg'] = 'withdrawn';
                }
            } elseif ($action === StagingSection::CHANGE || $action === StagingSection::RELEASE) {
                $back['msg'] = $this->changeReservations(absint($_POST['order'] ?? 0), $today, $back, $action === StagingSection::RELEASE);
            } else {
                $do    = sanitize_key((string) ($_POST['do'] ?? (isset($_POST['readd']) ? 'readd' : '')));
                $order = absint($_POST['order'] ?? 0);

                $back['msg'] = match ($do) {
                    'create'   => $this->create($back),
                    'box'      => $this->box($order, $back),
                    'fit_one'  => $this->fitOne($order, $today, $back),
                    'head'     => $this->head($order, $today, $back),
                    'readd'    => $this->readd($order, $today, $back),
                    'back'     => $this->stepBack($order, $back),
                    'release_all' => $this->releaseAll($order, $back),
                    'assign'   => $this->assign($order, $today, $back),
                    'add_stock' => $this->addStock($order, $today, $back),
                    'reorder'  => $this->reorder($order, $back),
                    'round'    => $this->round($order, $today, $back),
                    'staging'  => $this->step($order, 'order_staging', $today, $back),
                    'clear'    => $this->clear($order, $today, $back),
                    'building' => $this->toBuilding($order, $today, $back),
                    'finish'   => $this->finish($order, $today, $back),
                    'fit_finish' => $this->finish($order, $today, $back, true),
                    'done'     => $this->step($order, 'order_done', $today, $back),
                    'finish_all' => $this->positions($order, $back, fn (): int => $this->service->finishAll($order, $today, $this->testMinutes(count($this->service->unfinishedLots($order))), LaterSection::chosen()), 'finished_all'),
                    'back_test'  => $this->positions($order, $back, fn (): int => $this->service->backToTest($order, $today), 'back_to_test'),
                    'back_build' => $this->positions($order, $back, fn (): int => $this->service->backToBuild($order, $today), 'back_to_build'),
                    'failed'   => $this->markFailed($order, $back),
                    'timer_start' => $this->timer($order, true, $back),
                    'timer_stop'  => $this->timer($order, false, $back),
                    'test_timer_start' => $this->timer($order, true, $back, true),
                    'test_timer_stop'  => $this->timer($order, false, $back, true),
                    'delete'   => $this->delete($order, $back),
                    'reopen'   => $this->step($order, 'reopen', $today, $back),
                    default    => throw ManufacturingError::unknownStatus($do),
                };
            }
        } catch (ManufacturingError $error) {
            $back['err'] = rawurlencode($this->page->message($error));
            unset($back['msg']);
        }

        // Stefan 19.12. «automatisch»: a fitting stand-in that lies free in the order's own box is reserved for its position
        // after every act in «Bereitstellung», without a click (D-1302: the box comes first).
        if (isset($back['auftrag']) && ! isset($back['err'])) {
            try {
                $this->reserveStandIns((int) $back['auftrag'], $today);
            } catch (ManufacturingError $refused) {
                $back['err'] = rawurlencode($this->page->message($refused));
            }
        }

        // Stefan 2026-12-18 «Zeit je Prozessschritt»: an act may have moved the order into another step (set, built, tested) — its
        // running clocks go on in the step it stands in now.
        try {
            $this->service->followTimes(array_map('absint', [$_POST['order'] ?? 0, $back['auftrag'] ?? 0, ...array_values((array) ($_POST['selected'] ?? []))]));
        } catch (\Taxmod\Core\Exception\DomainError $refused) {
            $back['err'] = rawurlencode($refused->getMessage());
        }

        // Stefan 19.12.: back on the order's page, the tab it was sent from stays open (Lager-Umbuchungen after a Storno …).
        $view = sanitize_key((string) ($_POST['ansicht'] ?? ''));

        if ($view !== '' && isset($back['auftrag'])) {
            $back['ansicht'] = $view;
        }

        // An order's page marks the menu point of its step, not of the list it was opened from (his report 16.11.).
        if (isset($back['auftrag'])) {
            try {
                $step         = $this->service->derived([$this->service->order((int) $back['auftrag'])])[0]->step;
                $back['tab']  = $step === 'order_cancelled' ? 'cancelled' : $step;
            } catch (ManufacturingError) {
                // The order is gone; the list it came from stays.
            }
        }

        // A step moved: the new step opens with its own work list, not the tab of the old one.
        if (isset($back['ansicht']) && ($back['tab'] ?? '') !== $tab) {
            unset($back['ansicht']);
        }

        // Stefan 13.12. «nach jeder Position nach oben scrollen und speichern»: the fitting in «Bau» saves itself — the renderer's
        // autosave (D-854/D-1089) sends the head form in the background and the page stays; it goes elsewhere only when the step moved.
        if (! empty($_POST['taxmod_quiet']) && ($_POST['do'] ?? '') === 'head') {
            $failed = isset($back['err']);

            wp_send_json([
                'ok'      => ! $failed,
                'message' => $failed ? rawurldecode((string) $back['err']) : __('Saved.', 'taxmod-manufacturing'),
                'goto'    => ! $failed && ($back['tab'] ?? '') === 'order_building' ? null : $this->page->url($back),
            ]);
        }

        wp_safe_redirect($this->page->url($back));
        exit;
    }

    /**
     * The moved lines whose material is not the parts list's material of the position they were taken for, as lines to
     * reserve in the box for that position.
     *
     * @param list<array{thing: int, from: int, qty: float}> $lines
     * @param array<string, mixed>                          $positions key «thing:place» → position, as the form sent it
     * @return list<array{thing: int, from: int, qty: float, position: int}>
     */
    private function standInsMoved(int $order, array $lines, array $positions): array
    {
        $built   = $this->service->order($order);
        [$plain] = $this->page->context([$built]);
        $base    = [];

        foreach ($plain as $list) {
            foreach ($list as $position) {
                $base[(int) $position['id']] = (int) $position['thing'];
            }
        }

        $out = [];

        foreach ($lines as $line) {
            $position = absint($positions[$line['thing'] . ':' . $line['from']] ?? 0);

            if ($position > 0 && isset($base[$position]) && $base[$position] !== $line['thing'] && ! isset($line['cuts'])) {
                $out[] = ['thing' => $line['thing'], 'from' => (int) $built->box, 'qty' => $line['qty'], 'position' => $position];
            }
        }

        return $out;
    }

    /**
     * Stefan 19.12.: the stand-ins of the box the page offers as «Als Ersatz zuweisen» — the named alternatives and those
     * without a deviation — are reserved for the first missing position of their material. A near stand-in (D-1619 F2) stays
     * the user's choice.
     */
    private function reserveStandIns(int $order, string $today): void
    {
        if (! $this->service->canReserve()) {
            return;
        }

        $built = $this->service->order($order);

        if ($built->box === null || $this->service->derived([$built])[0]->step !== 'order_staging') {
            return;
        }

        [$plain] = $this->page->context([$built]);
        $lists   = $this->service->assignedLists($built, $plain, $this->service->assignments([$built->id])[$built->id] ?? []);
        $share   = $this->page->boxShare($this->service->orders(), $built) ?? $this->service->presentIn($built->box);
        $held    = $this->service->reservationRows($built->id);
        $demand  = Demand::of($built->assemblies, $lists, $built->count, Staging::available($share, $held, $built->box));
        $short   = Demand::shortRows($demand);
        $needed  = array_values(array_unique(array_map('intval', array_merge([], ...array_map(static fn (array $rows): array => array_column($rows, 'thing'), $demand)))));
        $missing = [];
        $first   = [];

        foreach ($short as $row) {
            $missing[$row['thing']] = ($missing[$row['thing']] ?? 0.0) + $row['missing'];
            $first[$row['thing']] ??= $row['position'];
        }

        if ($missing === []) {
            return;
        }

        $allowed = Staging::allowed($plain);
        $lines   = [];
        $used    = [];

        // Only the order's share of the box, less what it already holds there for a position.
        foreach ($held as $reservation) {
            $used[$reservation['thing']] = ($used[$reservation['thing']] ?? 0.0) + (float) ($reservation['places'][(int) $built->box] ?? 0.0);
        }

        foreach ($this->service->substitutesInBox($missing, $needed, $built->box, $allowed) as $thing => $others) {
            $left = $missing[$thing];

            foreach ($others as $other => $there) {
                $deviation = $this->service->deviationOf($thing, $other);

                if ($left <= 1e-9 || (! in_array($other, $allowed[$thing] ?? [], true) && $deviation !== null && $deviation['have'] !== '')) {
                    continue;
                }

                $qty = min($left, min($there, $share[$other] ?? 0.0) - ($used[$other] ?? 0.0));

                if ($qty > 1e-9) {
                    $lines[]      = ['thing' => (int) $other, 'from' => (int) $built->box, 'qty' => $qty] + ($first[$thing] > 0 ? ['position' => (int) $first[$thing]] : []);
                    $used[$other] = ($used[$other] ?? 0.0) + $qty;
                    $left        -= $qty;
                }
            }
        }

        if ($lines !== []) {
            $this->service->reserve($order, $lines, $today);
        }
    }

    /** @param array<string, string|int> $back */
    private function create(array &$back): string
    {
        // Stefan 26.12.2026: the dialog chooses the revision; its project follows and is only shown.
        $revision = absint($_POST['revision'] ?? 0);
        $project  = $revision > 0 ? $this->service->projectOfRevision($revision) : absint($_POST['project'] ?? 0);

        if ($project === 0) {
            throw ManufacturingError::projectWithoutBoards(0);
        }

        $count = sanitize_text_field(wp_unslash((string) ($_POST['count'] ?? '1')));

        if ($revision === 0 && ! isset($_POST['choosing'])) {
            $back['neu']   = $project;
            $back['count'] = $count;

            return '';
        }

        if ($revision === 0) {
            // Older forms ticked plans: one tick is one revision, more are refused by the one-revision rule.
            $chosen   = array_values(array_unique(array_filter(array_map('absint', (array) wp_unslash($_POST['boards'] ?? [])))));
            $revision = count($chosen) === 1 ? $chosen[0] : 0;

            if (count($chosen) > 1) {
                throw ManufacturingError::oneRevisionPerOrder($project);
            }

            if ($revision === 0) {
                throw ManufacturingError::noBoardChosen($project);
            }

            if ($this->service->projectOfRevision($revision) !== $project) {
                throw ManufacturingError::noBoardChosen($project);
            }
        }

        // e2e 14.12. (D-1766): the dialog names the box per project; «box» stays for older forms. Stefan 02.01.2027: per revision.
        $raw    = sanitize_key(wp_unslash((string) ($_POST[OrdersPage::boxField($project, $revision)] ?? $_POST[OrdersPage::boxField($project)] ?? $_POST['box'] ?? '0')));
        $box    = absint($raw);
        $kit    = sanitize_key(wp_unslash((string) ($_POST['art'] ?? ''))) === 'kit';
        $due    = sanitize_text_field(wp_unslash((string) ($_POST['due'] ?? '')));
        $newBox = $raw === OrdersPage::NEW_BOX ? $this->newBox($project, $revision) : ['changes' => [], 'print' => false];
        $id     = $this->service->createForRevision($revision, $count, $box > 0 && isset($this->service->boxesOf($project)[$box]) ? $box : null, '', $kit, $due === '' ? null : $due, $newBox['changes']);

        // The new box's label, as its print button prints it; a failure is said, box and order stand.
        if ($newBox['print'] && ($made = $this->service->madeBox()) > 0) {
            $printed = apply_filters('taxmod_stock_print_place_label', null, $made);

            if (is_array($printed) && ($printed[0] ?? '') !== 'success') {
                $back['err'] = rawurlencode(__('Order and project box created.', 'taxmod-manufacturing') . ' ' . (string) ($printed[1] ?? ''));
            }
        }

        // D-1598, Stefan 28.12.2026: the variant asked in the dialog; the revision's first (default) stores nothing.
        $variant = absint($_POST[OrdersPage::variantField($revision)] ?? 0);
        $part    = $variant > 0 ? ($this->service->order($id)->assemblies[0] ?? null) : null;

        if ($part !== null) {
            $this->service->setVariant($id, $part->id, $variant);
        }

        $back['auftrag'] = $id;
        $back['tab']     = 'open';

        return 'created';
    }

    /**
     * Stefan 02.01.2027: the stock's changes of the new project box asked in the dialog, and whether to print its label.
     *
     * @return array{changes: list<array<string, mixed>>, print: bool}
     */
    private function newBox(int $project, int $revision): array
    {
        $answer = apply_filters('taxmod_stock_new_box_changes', null, ['project' => $project, 'prefix' => OrdersPage::newBoxPrefix($project, $revision)]);

        if ($answer instanceof \WP_Error) {
            throw ManufacturingError::newBoxRefused($answer->get_error_message());
        }

        if (! is_array($answer) || ! is_array($answer['changes'] ?? null) || $answer['changes'] === []) {
            throw ManufacturingError::newBoxRefused(__('the stock module offers no new project box.', 'taxmod-manufacturing'));
        }

        return ['changes' => array_values($answer['changes']), 'print' => ! empty($answer['print'])];
    }

    /**
     * The fitting of every board of the order, sent with the master data by its one 💾 (his report 17.11. «button chaos»: one
     * save). Fields are named per assembly: `fitted[assembly][position]`, `unused[assembly][]`, `note[assembly]`. Scrap is a
     * dialog of its own per position (D-1615).
     */
    private function saveFittings(int $order, string $today): void
    {
        // Nacht-Review 12.12., A10: a field the browser sent empty or with no number leaves its position as stored — it is not a
        // guessed 0, which took the fitting back without a word.
        $decimal = static fn (mixed $v): ?string => DecimalText::typed(sanitize_text_field(wp_unslash((string) $v)));
        $sent    = (array) ($_POST['fitted'] ?? []);
        $notes   = (array) ($_POST['note'] ?? []);

        foreach (array_unique([...array_keys($sent), ...array_keys($notes)]) as $assembly) {
            $assembly = absint($assembly);
            $fitted   = [];

            foreach ((array) ($sent[$assembly] ?? []) as $position => $pieces) {
                $typed = $decimal($pieces);

                if ($typed !== null) {
                    $fitted[absint($position)] = max(0.0, (float) $typed);
                }
            }

            $unused = array_values(array_filter(array_map('absint', (array) ($_POST['unused'][$assembly] ?? []))));
            $note   = isset($notes[$assembly]) ? sanitize_text_field(wp_unslash((string) $notes[$assembly])) : null;

            $this->service->updateAssembly($order, $assembly, $fitted, $unused, null, null, $note, $today);
        }
    }

    /**
     * Stage 2.0 item 62: the step-by-step fitting saves one position's count; the others and what is left out stay as stored.
     * Back to the next step.
     *
     * @param array<string, string|int> $back
     */
    private function fitOne(int $order, string $today, array &$back): string
    {
        $assembly = absint($_POST['assembly'] ?? 0);
        $position = absint($_POST['position'] ?? 0);
        $typed    = DecimalText::typed(sanitize_text_field(wp_unslash((string) ($_POST['pieces'] ?? ''))));

        $back['auftrag']           = $order;
        $back[OrdersPage::FIT_STEP] = $assembly;
        $back['schritt']           = absint($_POST['schritt'] ?? 0);

        if ($typed === null || $position === 0) {
            return 'fit_one_empty';
        }

        $part = $this->service->order($order)->assembly($assembly) ?? throw ManufacturingError::assemblyNotOfOrder($assembly, $order);
        $this->service->updateAssembly($order, $assembly, [$position => max(0.0, (float) $typed)], $part->unused, null, null, null, $today);

        return 'fitted_one';
    }

    /**
     * D-1615: the dialog «Ausschuss» of one position (or of the ticked positions of a board): per line pieces and reason,
     * `scrap_qty[]` / `scrap_reason[]`, and `replace` for the replacement from stock. One act; its number comes back.
     *
     * @param array<string, string|int> $back
     */
    private function scrap(int $order, string $today, array &$back): string
    {
        $back['auftrag'] = $order;
        $decimal         = static fn (mixed $v): float => max(0.0, (float) DecimalText::typed(sanitize_text_field(wp_unslash((string) $v))));
        $reasons         = [];
        $texts           = (array) ($_POST['scrap_reason'] ?? []);

        foreach ((array) ($_POST['scrap_qty'] ?? []) as $i => $pieces) {
            $reasons[] = [$decimal($pieces), sanitize_text_field(wp_unslash((string) ($texts[$i] ?? '')))];
        }

        $row       = sanitize_text_field(wp_unslash((string) ($_GET['row'] ?? '')));
        $positions = $row !== '' ? [absint($row)] : array_values(array_unique(array_map('absint', (array) ($_POST['selected'] ?? []))));
        $short     = 0.0;
        $act       = null;

        if ($positions === []) {
            return 'nothing_picked';
        }

        // Several ticked positions: the same pieces and reasons for each — one act all the same (D-1605).
        $answer = \Taxmod\WordPress\ModelDoor::inAct(function () use ($order, $positions, $reasons, $today, &$short): void {
            foreach ($positions as $position) {
                $short += $this->service->scrapPosition($order, absint($_POST['assembly'] ?? 0), $position, $reasons, isset($_POST['replace']), $today)['short'];
            }
        });
        $act = $answer['act'] ?? null;

        if ($act !== null) {
            $back['act'] = (int) $act;
        }

        if ($short > 0.0) {
            $back['ohne'] = (string) $short;

            return 'scrapped_short';
        }

        return isset($_POST['replace']) ? 'scrapped_replaced' : 'scrapped_parts';
    }

    /**
     * D-1652, D-1611: «Nachbestücken» on the ticked open positions, or the Storno of ticked refills.
     *
     * @param array<string, string|int> $back
     */
    private function later(int $order, string $action, string $today, array &$back): string
    {
        $back['auftrag'] = $order;

        if ($action === LaterSection::DEFER) {
            $by = [];

            foreach (LaterSection::picked('defer') as [$assembly, $position]) {
                $by[$assembly][] = $position;
            }

            if ($by === []) {
                return 'nothing_picked';
            }

            foreach ($by as $assembly => $positions) {
                $this->service->deferPositions($order, $assembly, $positions);
            }

            return 'deferred';
        }

        if ($action === LaterSection::REFILL) {
            $picks = LaterSection::picked('undefer');

            if ($picks === []) {
                return 'nothing_picked';
            }

            $act = $this->service->refill($order, $picks, $today);
            $act === null || $back['act'] = $act;

            return 'refilled';
        }

        // D-1693: a row's own Storno asks the right to cancel; the ticked ones at once the right to change many too.
        // Nacht-Review 12.12. (fertigung-a 1): the row's Storno was missing, so a role without the bulk right had no way back.
        $row = absint($_GET['row'] ?? 0);

        if (! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL) || ($row === 0 && ! \TaxmodManufacturing\WordPress\ManufacturingRights::mayCancelMany())) {
            $this->page->refuse(__('No permission.', 'taxmod-manufacturing'));
        }

        $deals = $row > 0 ? [$row] : array_values(array_filter(array_map('absint', (array) ($_POST['refill_deal'] ?? []))));

        if ($deals === []) {
            return 'nothing_picked';
        }

        $act = $this->service->cancelRefills($order, $deals);
        $act === null || $back['act'] = $act;

        return 'refill_cancelled';
    }

    /**
     * D-1615, D-1611: «Stornieren» on the head's scrap lines — one (`row`) or the ticked ones — with their replacement, one act.
     *
     * @param array<string, string|int> $back
     */
    private function cancelScrap(int $order, array &$back): string
    {
        $back['auftrag'] = $order;
        $row             = absint($_GET['row'] ?? 0);
        $deals           = $row > 0 ? [$row] : array_values(array_filter(array_map('absint', (array) ($_POST['scrap_deal'] ?? []))));

        if ($deals === []) {
            return 'nothing_picked';
        }

        $act = $this->service->cancelScraps($order, $deals);

        if ($act !== null) {
            $back['act'] = $act;
        }

        return 'scrap_cancelled';
    }

    /**
     * D-1611: picks into the box taken back — the row's one, or the ticked ones together.
     *
     * @param array<string, string|int> $back
     */
    private function cancelPicks(int $order, array &$back): string
    {
        $back['auftrag'] = $order;
        $row             = absint($_GET['row'] ?? 0);
        $deals           = $row > 0 ? [$row] : array_values(array_filter(array_map('absint', (array) ($_POST['pick_deal'] ?? []))));

        if ($deals === []) {
            return 'nothing_picked';
        }

        // Earth-e2e 19.12.: the Storno of «Gebinde leer räumen» brings the parts back into the container, not to their place.
        $emptied = ManufacturingService::emptiedTitle($this->service->order($order)->label);
        $titles  = array_column(array_filter($this->service->picksOf($order), static fn (array $pick): bool => in_array($pick['deal'], $deals, true)), 'title');
        $back['act'] = $this->service->cancelPicks($order, $deals);

        return $titles !== [] && array_diff($titles, [$emptied]) === [] ? 'emptied_cancelled' : 'pick_cancelled';
    }

    /**
     * D-1615: «Bestand hinzufügen» in the fitting — the stock chosen in the material search goes into the box at once, the
     * order as its Bezug, like «Umbuchen» in the staging (D-1601).
     *
     * @param array<string, string|int> $back
     */
    private function addStock(int $order, string $today, array &$back): string
    {
        $chosen          = (array) ($_POST['assign'] ?? []);
        $thing           = absint($chosen['thing'] ?? 0);
        $place           = absint($chosen['place'] ?? 0);
        $qty             = (float) DecimalText::typed(sanitize_text_field(wp_unslash((string) ($chosen['quantity'] ?? '0'))));
        $back['auftrag'] = $order;

        if ($thing === 0 || $place === 0 || $qty <= 0.0) {
            return 'nothing_picked';
        }

        $this->service->bookPick($order, [['thing' => $thing, 'from' => $place, 'qty' => $qty]], $today);

        return 'picked';
    }

    /**
     * D-1419: the ticked boards of the test list — passed, failed with a note, or scrapped with a reason; each one act at the stock.
     *
     * @param array<string, string|int> $back
     */
    private function test(int $order, string $action, string $today, array &$back): string
    {
        $back['auftrag'] = $order;
        $lots            = array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));

        // D-1611: the ticks stand at every board now (the way back too) — each act touches only the boards it fits.
        $fits = match ($action) {
            TestSection::PASSED, TestSection::FAILED, TestSection::SCRAP => [Positions::TEST, Positions::REWORK],
            TestSection::RETEST                                         => [Positions::REWORK],
            TestSection::BACK_TEST                                      => [Positions::DONE],
            TestSection::UNSCRAP                                        => [Positions::SCRAPPED],
            default                                                     => null,
        };

        if ($fits !== null) {
            $lots = $this->service->lotsIn($order, $lots, $fits);

            if ($lots === []) {
                throw ManufacturingError::nothingSelected();
            }
        }

        // D-1611: a passed board back into «Test», untested — the row's and the bar's way back of «Bestanden».
        if ($action === TestSection::BACK_TEST) {
            $back['act'] = $this->service->backToTest($order, $today, $lots);

            return 'back_to_test';
        }

        // D-1611, D-1701, D-1693: «Verschrotten» taken back by its Storno; the right to cancel, for several boards also the bulk right.
        if ($action === TestSection::UNSCRAP) {
            if (! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL) || (count($lots) > 1 && ! \TaxmodManufacturing\WordPress\ManufacturingRights::mayCancelMany())) {
                $this->page->refuse(__('No permission.', 'taxmod-manufacturing'));
            }

            $back['act'] = $this->service->unscrapBoards($order, $lots);

            return 'unscrapped';
        }

        // The bar's scrap dialog names it «reason»; a row's dialog has one box «Befund» for every result.
        $field = match (true) {
            $action === TestSection::SCRAP && ($_POST['reason'] ?? '') !== '' => 'reason',
            $action === TestSection::RETEST                                    => 'retest_note',
            default                                                            => 'note',
        };
        $text  = sanitize_text_field(wp_unslash((string) ($_POST[$field] ?? '')));

        if (in_array($action, [TestSection::FAILED, TestSection::SCRAP], true) && trim($text) === '') {
            throw ManufacturingError::textNeeded($action === TestSection::SCRAP ? 'reason' : 'note');
        }

        if ($action === TestSection::SCRAP) {
            $back['act'] = $this->service->scrapBoards($order, $lots, $text, $today);

            return 'scrapped';
        }

        // D-1433 B: rework done, back into «Test».
        if ($action === TestSection::RETEST) {
            $back['act'] = $this->service->retest($order, $lots, $text, $today);

            return 'retested';
        }

        // D-1609, Stefan 01.12. «Preis neu berechnen»: the frozen price of the boards, priced again; nothing booked.
        if ($action === TestSection::RECALCULATE) {
            $answer      = $this->service->recalculateCost($order, $lots);
            $back['act'] = $answer['act'];

            return $answer['complete'] ? 'price_recalculated' : 'price_still_incomplete';
        }

        // D-1433 C: «Bestanden» finishes the board and moves it to «Wareneingang Produktion», one act.
        // B25: the step results of the dialog, laid over each board's plan as the stock reads it.
        $steps = $this->stepResults($lots, $action === TestSection::PASSED ? TestSection::STEPS_PASSED : TestSection::STEPS_FAILED);

        if ($action === TestSection::PASSED) {
            $failed = array_values(array_unique(array_merge([], ...array_map([TestReport::class, 'failed'], array_values($steps)))));

            if ($failed !== []) {
                throw ManufacturingError::stepsFailed(implode(', ', $failed));
            }

            $back['act'] = $this->service->passBoards($order, $lots, $today, $this->testMinutes(count($lots)), LaterSection::chosen(), $steps);

            return 'passed_moved';
        }

        $back['act'] = $this->service->recordTest($order, $lots, 'failed', $text, $today, $steps);

        return 'test_failed';
    }

    /**
     * B25: per board the step results the dialog sent (`step[n][ok]` ok|nok, `step[n][value]`, `step[n][version]`) over the plan
     * of its revision (`$prefix` names the dialog's inputs); boards without a plan, or a dialog without a checklist, give nothing.
     *
     * @param list<int> $lots
     * @return array<int, list<array<string, mixed>>>
     */
    private function stepResults(array $lots, string $prefix): array
    {
        $posted = is_array($_POST[$prefix] ?? null) ? wp_unslash($_POST[$prefix]) : []; // phpcs:ignore WordPress.Security -- each value cleaned below
        $clean  = [];

        foreach ($posted as $n => $given) {
            $given       = is_array($given) ? $given : [];
            $typed       = DecimalText::typed(sanitize_text_field((string) ($given['value'] ?? '')));
            $clean[absint($n)] = [
                'ok'      => sanitize_key((string) ($given['ok'] ?? '')),
                'value'   => $typed === null || ! is_numeric($typed) ? null : (float) $typed,
                'version' => sanitize_text_field((string) ($given['version'] ?? '')),
            ];
        }

        $data = $clean === [] ? null : $this->service->testProtocols($lots);
        $out  = [];

        foreach ($lots as $lot) {
            $steps = TestReport::steps((array) ($data['plan'][$lot] ?? []), $clean);

            if ($steps !== []) {
                $out[$lot] = $steps;
            }
        }

        return $out;
    }

    /**
     * D-1624, his word 01.12. 11:45 «Gesamttest … wie bei dem Bau auch»: the test time per board — given for all boards passed
     * now (divided) or for one; empty leaves the price without test time.
     */
    private function testMinutes(int $boards): ?float
    {
        $minutes = TimeText::typed('test_minutes');

        return $minutes === null ? null : Stopwatch::perBoard($minutes, sanitize_key((string) ($_POST['time_for'] ?? 'all')) === 'all', $boards);
    }

    /**
     * D-1433 D: an act on all boards of the order at once; its change number goes back with the message.
     *
     * @param array<string, string|int> $back
     * @param callable(): int $act
     */
    private function positions(int $order, array &$back, callable $act, string $message): string
    {
        $this->backToPage($order, $back);
        $back['act']     = $act();

        return $message;
    }

    /**
     * D-1419 «Fertigung abschließen»: n boards completed in one act — consumption, the boards onto «Test», «x von N
     * abgeschlossen»; all N take the order to «Test».
     *
     * @param array<string, string|int> $back
     */
    private function finish(int $order, string $today, array &$back, bool $fitAll = false): string
    {
        $this->backToPage($order, $back);
        $categories      = [];

        foreach ((array) ($_POST['category'] ?? []) as $assembly => $category) {
            $categories[absint($assembly)] = absint($category);
        }

        // D-1425: the time, a clock «1:30:00» or minutes (7,5). Stefan 01.01.2027 «wenn ich nichts eintrage, soll er einfach 0
        // annehmen»: empty is 0 where the stock prices.
        $minutes = TimeText::typed('minutes') ?? ($this->service->canPrice() ? 0.0 : null);
        $built   = $fitAll ? $this->service->order($order) : null;
        // From the list every open board goes (Stefan 01.12. 06:59); the dialog asks no count.
        $boards  = $built !== null ? $built->count - min(array_map(static fn (Assembly $a): int => $a->done, $built->assemblies) ?: [0]) : absint($_POST['boards'] ?? 0);
        // D-1475: the time given was that of all boards of this completion — divided by them — or of one.
        $minutes = $minutes !== null ? Stopwatch::perBoard($minutes, sanitize_key((string) ($_POST['time_for'] ?? '')) === 'all', $boards) : null;
        $done    = $fitAll
            ? $this->service->fitAllAndFinish($order, $boards, $today, $categories, $minutes)
            : $this->service->finishBuild($order, $boards, $today, $categories, $minutes);

        if ($done['act'] !== null) {
            $back['act'] = $done['act'];
        }

        // D-1460: the material this completion made, with the systems it took over from the plan.
        foreach ($this->service->madeMaterials() as $material => $systems) {
            $back['made']    = $material;
            $back['systems'] = implode(',', $systems);
        }

        return match ($done['step']) {
            'order_test' => $this->service->order($order)->kit ? 'kits_finished' : 'finished',
            default      => $this->service->order($order)->kit ? 'kits_part' : 'finished_part',
        };
    }

    /**
     * D-1403, his word 17.11. «keine kästchen am anfang für bulk operation»: the fitting table's choices on the ticked positions.
     * «Voll bestückt» sets each to all pieces of the order, «Bestückt auf 0» to none; «Nicht verwenden» / «Wieder verwenden»
     * leave a position out of this build or take it back (D-1384).
     *
     * @param array<string, string|int> $back
     */
    private function fitBulk(int $order, string $action, string $today, array &$back): string
    {
        $assembly        = absint($_POST['assembly'] ?? 0);
        $selected        = array_values(array_filter(array_map('absint', (array) ($_POST['selected'] ?? []))));
        $back['auftrag'] = $order;
        $built           = $this->service->order($order);
        $part            = $built->assembly($assembly) ?? throw ManufacturingError::assemblyNotOfOrder($assembly, $order);

        if ($selected === []) {
            return 'nothing_picked';
        }

        // D-1652: «Später bestücken»; «Doch jetzt bestücken» is a refill — the finished boards' parts are booked.
        if ($action === OrdersPage::BULK_LATER) {
            $this->service->deferPositions($order, $assembly, $selected);

            return 'deferred';
        }

        if ($action === OrdersPage::BULK_NOW) {
            $act = $this->service->refill($order, array_map(static fn (int $position): array => [$assembly, $position], $selected), $today);
            $act === null || $back['act'] = $act;

            return 'refilled';
        }

        if ($action === OrdersPage::BULK_UNUSE || $action === OrdersPage::BULK_USE) {
            $unused = $action === OrdersPage::BULK_UNUSE
                ? array_values(array_unique([...$part->unused, ...$selected]))
                : array_values(array_diff($part->unused, $selected));
            $this->service->updateAssembly($order, $assembly, [], $unused, null, null, null, $today);

            return 'saved';
        }

        // E35 (e2e 12.12.): «Voll bestückt» set an assigned single strip (JP1) to 2 of 4 — the pieces must come from the counts
        // updateAssembly() reads them back with, the list with what is assigned to its positions.
        $counts = array_column($this->service->assignedLists($built, $this->service->partsLists([$part->revision]))[$part->revision] ?? [], 'count', 'id');
        $pieces = [];

        foreach ($selected as $position) {
            if (isset($counts[$position]) && ! in_array($position, $part->unused, true)) {
                $pieces[$position] = $action === OrdersPage::BULK_FIT_FULL ? (float) $counts[$position] * $built->count : 0.0;
            }
        }

        $this->service->updateAssembly($order, $assembly, $pieces, $part->unused, null, null, null, $today);

        return 'saved';
    }

    /**
     * The order's shortfall as read now, not as the page showed it: what lies nowhere (D-1156).
     *
     * @param array<string, string|int> $back
     */
    private function reorder(int $order, array &$back): string
    {
        $built            = $this->service->order($order);
        [$lists] = $this->page->context([$built]);
        $lists            = $this->service->assignedLists($built, $lists);
        $share            = $this->page->boxShare($this->service->orders(), $built) ?? $this->service->presentIn($built->box);
        $held             = $this->service->reservationRows($order);
        $demand           = Demand::of($built->assemblies, $lists, $built->count, Staging::available($share, $held, $built->box));
        $things           = array_values(array_unique(array_merge(...array_map(static fn (array $rows): array => array_column($rows, 'thing'), array_values($demand)) ?: [[]])));
        $back['auftrag']  = $order;
        $lines            = Staging::lines($demand, $share, $held, $this->service->placesOf($things, (int) $built->box), $built->box, $this->service->foreignBoxes((int) $built->box));
        // Stefan 07.12.: what purchasing already holds is not asked for twice; «Bedarf anmelden» at a row takes only that material,
        // and (Stefan 02.01.2027) all of it that is missing, even where free stock lies — the order-wide act takes what lies nowhere.
        $quantities       = Staging::reorderable($lines, $this->service->supplyOf($order), absint($_POST['thing'] ?? 0));

        if ($quantities === []) {
            return 'nothing_missing';
        }

        $this->service->reorder($order, $quantities);

        return 'reordered';
    }

    /**
     * D-1535 (P4) «Rundkontakt statt eckig»: position → «plain strip:missing pins» as the dialog sent it; the counterpart
     * and its place are found again by the service, nothing posted is taken as the substitute.
     *
     * @param array<string, string|int> $back
     */
    private function round(int $order, string $today, array &$back): string
    {
        $back['auftrag'] = $order;
        $positions       = [];

        foreach ((array) ($_POST['round'] ?? []) as $position => $text) {
            $text = sanitize_text_field(wp_unslash((string) $text));

            if (absint($position) > 0 && preg_match('/^(\d+):([\d.,]+)$/', $text, $m) === 1 && (float) DecimalText::typed($m[2]) > 0.0) {
                $positions[absint($position)] = ['thing' => (int) $m[1], 'quantity' => (float) DecimalText::typed($m[2])];
            }
        }

        if ($positions === []) {
            return 'nothing_picked';
        }

        return $this->service->reserveRound($order, $positions, $today) > 0 ? 'rounded' : 'no_round';
    }

    /**
     * D-1535 (P1): «5:2,2:3» → pins per piece → pieces; anything else is left out.
     *
     * @return array<int, int>
     */
    private static function cutsOf(string $text): array
    {
        $out = [];

        foreach (explode(',', $text) as $pair) {
            if (preg_match('/^(\d+):(\d+)$/', trim($pair), $m) === 1 && (int) $m[1] > 0 && (int) $m[2] > 0) {
                $out[(int) $m[1]] = (int) $m[2];
            }
        }

        return $out;
    }

    /** @param array<string, string|int> $back */
    private function pick(int $order, string $today, array &$back, bool $reserve): string
    {
        $quantities = (array) ($_POST['qty'] ?? []);
        $row        = sanitize_text_field(wp_unslash((string) ($_GET['row'] ?? '')));
        // A row's own button (Stefan 20.11. 20:39) acts on that row alone, ticked or not.
        $selected   = $row !== '' ? [$row] : array_map(static fn ($key): string => sanitize_text_field(wp_unslash((string) $key)), (array) ($_POST['selected'] ?? []));
        $positions  = (array) ($_POST['position'] ?? []);
        $lines      = [];
        // D-1601: another project's box is booked over, never reserved where it lies.
        $foreign    = $reserve ? $this->service->foreignBoxes($this->service->order($order)->box) : [];

        foreach ($selected as $key) {
            // A reserved row («res:line:thing:place») is moved like a free one; reserving it again would hold it twice.
            if (preg_match('/^(?:res:\d+:)?(\d+):(\d+)$/', $key, $match) !== 1 || ($reserve && str_starts_with($key, 'res:'))
                || in_array((int) $match[2], $foreign, true)) {
                continue;
            }

            $qty = (float) DecimalText::typed(sanitize_text_field(wp_unslash((string) ($quantities[$key] ?? '0'))));

            $piece = absint(((array) ($_POST['piece'] ?? []))[$key] ?? 0);
            $lengths = self::cutsOf(sanitize_text_field(wp_unslash((string) (((array) ($_POST['cuts'] ?? []))[$key] ?? ''))));

            if ($qty > 0.0) {
                // D-1398: pieces of a strip counted in pins — the stock cuts them whole from its strips at `from`.
                // D-1535 (P1): all lengths of the material in one plan, while the quantity is the whole need.
                $all      = array_sum(array_map(static fn (int $pins, int $count): int => $pins * $count, array_keys($lengths), $lengths));
                $position = absint($positions[$key] ?? 0);
                $lines[]  = ['thing' => (int) $match[1], 'from' => (int) $match[2], 'qty' => $qty]
                    + ($lengths !== [] && $qty + 0.000001 >= $all ? ['cuts' => $lengths] : [])
                    + ($piece > 0 ? ['piece' => $piece, 'pieces' => (int) ceil($qty / $piece)] : [])
                    // D-1387: a reservation keeps its position; the move into the box carries none.
                    + ($reserve && $position > 0 ? ['position' => $position] : []);
            }
        }

        $cutQty = (array) ($_POST['cutqty'] ?? []);
        $cuts   = [];

        foreach ($selected as $key) {
            $key = str_starts_with($key, 'cut:') ? substr($key, 4) : '';
            $qty = (float) DecimalText::typed(sanitize_text_field(wp_unslash((string) ($cutQty[$key] ?? '0'))));

            if (preg_match('/^(\d+):(\d+)$/', $key, $match) === 1 && $qty > 0.0) {
                // Prüftor 21.11.: the box is a text field now (D-1500), so a half piece can arrive; a strip is cut in whole pieces.
                if (abs($qty - round($qty)) > 1e-9) {
                    $back['auftrag'] = $order;

                    return 'whole_pieces';
                }

                $cuts[] = ['from' => (int) $match[2], 'thing' => (int) $match[1], 'pieces' => (int) round($qty)];
            }
        }

        $back['auftrag'] = $order;

        if ($lines === [] && $cuts === []) {
            return 'nothing_picked';
        }

        if ($cuts !== []) {
            $this->service->cutForOrder($order, $cuts, $today);
        }

        if ($lines !== [] && $reserve) {
            $this->service->reserve($order, $lines, $today);

            return 'reserved';
        }

        // Stefan 19.12.: what already lies in the order's box is not moved into it again; it is reserved there for its position.
        $box    = (int) $this->service->order($order)->box;
        $inBox  = array_values(array_filter($lines, static fn (array $line): bool => $line['from'] === $box));
        $lines  = array_values(array_filter($lines, static fn (array $line): bool => $line['from'] !== $box));
        $inBox  = array_map(static fn (array $line): array => $line + (absint($positions[$line['thing'] . ':' . $line['from']] ?? 0) > 0 ? ['position' => absint($positions[$line['thing'] . ':' . $line['from']])] : []), $inBox);

        if ($inBox !== []) {
            $this->service->reserve($order, $inBox, $today);
        }

        if ($lines !== []) {
            $this->service->bookPick($order, $lines, $today);
            // Stefan 19.12. «bucht es zwar um, aber reserviert es nicht»: another material moved in for a position (a stand-in
            // or alternative) is not counted by the box for that position — it is reserved there for it, in the same request.
            $standIns = $this->standInsMoved($order, $lines, $positions);

            if ($standIns !== []) {
                $this->service->reserve($order, $standIns, $today);
            }
        }

        return $lines === [] && $inBox !== [] ? 'reserved' : 'picked';
    }

    /**
     * «Reservierung ändern» / «aufheben» (his words 16.11.): the ticked reserved rows are given free in one Storno; on a
     * change each is reserved anew with its new quantity at the same place, keeping its position (D-1387). 0 gives it free.
     *
     * @param array<string, string|int> $back
     */
    private function changeReservations(int $order, string $today, array &$back, bool $release): string
    {
        $quantities      = (array) ($_POST['qty'] ?? []);
        $positions       = (array) ($_POST['position'] ?? []);
        $back['auftrag'] = $order;
        $lines           = [];
        $again           = [];

        $row = sanitize_text_field(wp_unslash((string) ($_GET['row'] ?? '')));

        // A row's own button acts on that row alone (D-1601), like «Umbuchen».
        // F56: the material row's button names all reservations of its material, comma separated.
        foreach ($row !== '' ? explode(',', $row) : (array) ($_POST['selected'] ?? []) as $key) {
            $key = sanitize_text_field(wp_unslash((string) $key));

            if (preg_match('/^res:(\d+):(\d+):(\d+)$/', $key, $match) !== 1) {
                continue;
            }

            $line  = (int) $match[1];
            $typed = DecimalText::typed(sanitize_text_field(wp_unslash((string) ($quantities[$key] ?? '0'))));

            // Nacht-Review 12.12. (fertigung-b 32): an emptied or unreadable quantity changes nothing — as a 0 it gave the reservation free.
            if (! $release && $typed === null) {
                continue;
            }

            $qty  = max(0.0, (float) $typed);
            $old  = $this->reservedQuantity($order, $line);

            if (! $release && abs($qty - $old) < 1e-9) {
                continue;
            }

            $lines[$line] = $line;

            if (! $release && $qty > 0.0 && (int) $match[3] > 0) {
                $again[] = ['thing' => (int) $match[2], 'from' => (int) $match[3], 'qty' => $qty, 'position' => absint($positions[$key] ?? 0)];
            }
        }

        if ($lines === []) {
            return 'nothing_picked';
        }

        $this->service->release($order, array_values($lines));

        if ($again !== []) {
            $this->service->reserve($order, $again, $today);
        }

        return $release ? 'released' : 'changed';
    }

    private function reservedQuantity(int $order, int $line): float
    {
        foreach ($this->service->reservationRows($order) as $row) {
            if ($row['line'] === $line) {
                return $row['quantity'];
            }
        }

        return 0.0;
    }

    /** @param array<string, string|int> $back */
    private function box(int $order, array &$back): string
    {
        $this->service->setBox($order, absint($_POST['box'] ?? 0));
        $back['auftrag'] = $order;

        return 'box';
    }

    /**
     * D-1464: «Fehlgeschlagen …» on a «Fertig» order, with the finding.
     *
     * @param array<string, string|int> $back
     */
    /** @param array<string, string|int> $back */
    private function timer(int $order, bool $start, array &$back, bool $test = false): string
    {
        $back['auftrag'] = $order;
        $act             = $this->service->timer($order, $start, $test);

        if ($act !== null) {
            $back['act'] = $act;
        }

        return $start ? 'timer_started' : 'timer_stopped';
    }

    private function markFailed(int $order, array &$back): string
    {
        $this->service->markFailed($order, sanitize_textarea_field(wp_unslash((string) ($_POST['finding'] ?? ''))));
        $back['auftrag'] = $order;

        return 'failed';
    }

    /** @param array<string, string|int> $back */
    private function head(int $order, string $today, array &$back): string
    {
        $built           = $this->service->order($order);
        $back['auftrag'] = $order;

        $revision = absint($_POST['revision'] ?? 0);
        // Stefan 21.11. 10:34: while planned the head sends the plans; an empty chooser sends nothing worth keeping.
        $plans    = isset($_POST['revisions']) ? array_values(array_filter(array_map('absint', (array) $_POST['revisions']))) : null;
        $have     = array_map(static fn (Assembly $a): int => $a->revision, $built->assemblies);
        // A new revision has other positions: its options are chosen after it is saved, not with the old ones.
        $sameRevision = ($revision === 0 || count($built->assemblies) !== 1 || $built->assemblies[0]->revision === $revision)
            && ($plans === null || (array_diff($have, $plans) === [] && array_diff($plans, $have) === []));

        // Review F11, D-1410: one 💾 is one change, with one number to take it back.
        $answer = \Taxmod\WordPress\ModelDoor::inAct(function () use ($order, $built, $revision, $sameRevision, $today, $plans): void {
            if ($plans !== null && $built->step === 'order_planned') {
                $this->service->setBoards($order, $plans);
            }

            $this->saveHead($order, $built, $revision, $sameRevision, $today);

            // D-1612: the time typed into the head, in this 💾's act.
            if (isset($_POST['worked'])) {
                $this->service->putWorked($order, sanitize_text_field(wp_unslash((string) $_POST['worked'])));
            }

            // D-1625: the test time typed into the head, in the same act.
            if (isset($_POST['test_worked'])) {
                $this->service->putTestWorked($order, sanitize_text_field(wp_unslash((string) $_POST['test_worked'])));
            }
        });

        if (($answer['act'] ?? null) !== null) {
            $back['act'] = (int) $answer['act'];
        }

        $this->releaseUnfitting($order, $built, $back);

        // Stefan 01.12. 14:53 «löscht das Feld anstatt hinzuzufügen»: ▶/⏸ sit in the head's form, so a time typed beside them
        // is saved first (the act above) and the stopwatch then adds to it (its own act), instead of a reload losing it.
        $watch = sanitize_key((string) ($_POST[self::STOPWATCH] ?? ''));

        if (in_array($watch, ['start', 'stop', 'test_start', 'test_stop'], true)) {
            $msg = $this->timer($order, str_ends_with($watch, 'start'), $back, str_starts_with($watch, 'test_'));

            return $msg;
        }

        return 'head';
    }

    private function saveHead(int $order, BuildOrder $built, int $revision, bool $sameRevision, string $today): void
    {
        // Stefan 30.11. 20:04: count and box are set while planning only; later the head sends the due date alone.
        $planned = $built->step === 'order_planned';

        if (! $built->isClosed() && (isset($_POST['count']) || isset($_POST['due']))) {
            $due      = isset($_POST['due']) ? sanitize_text_field(wp_unslash((string) $_POST['due'])) : null;
            $count    = $planned && isset($_POST['count']) ? sanitize_text_field(wp_unslash((string) $_POST['count'])) : (string) $built->count;
            $this->service->setHead($order, $count, $revision > 0 ? $revision : null, $due);
        }

        // Live 20.12. (Auftrag 138338): in «Bereitstellung» a box is set once, where none was (planning skipped without one).
        $boxOpen = $planned || ($built->step === 'order_staging' && $built->box === null);

        if ($boxOpen && isset($_POST['box']) && absint($_POST['box']) !== (int) $built->box) {
            $this->service->setBox($order, absint($_POST['box']));
        }

        // N19c (2.0): the workplace may change until the order is closed; only a place the stock offers as one.
        if (! $built->isClosed() && isset($_POST['workplace']) && $this->service->canChooseWorkplace()) {
            $place = absint($_POST['workplace']);

            if ($place !== $this->service->workplaceOf($order) && ($place === 0 || isset($this->service->workplaces()[$place]))) {
                $this->service->setWorkplace($order, $place);
            }
        }

        if ($sameRevision) {
            $this->saveOptions($order, $today);
        }

        $this->saveFittings($order, $today);
        $this->saveCategories($built);
    }

    /**
     * Stefan 01.12. «die Materialkategorie speichert nicht»: the chooser stands in the master data, so its 💾 makes the
     * material in the chosen Sparte (D-1261, the same as D-1600 «Fertigmaterial erzeugen») — the Sparte is where the record
     * lies, nothing else stores it. In the head's act, so one undo takes it back.
     */
    private function saveCategories(BuildOrder $built): void
    {
        if ($built->step !== 'order_building' || ! $this->service->canReceive()) {
            return;
        }

        $chosen = array_filter(array_map('absint', (array) ($_POST['category'] ?? [])));

        foreach ($built->assemblies as $assembly) {
            if (isset($chosen[$assembly->id]) && $this->service->existingMaterial($assembly->revision, $built->kit, $assembly->variant) === null) {
                $this->service->materialFor($assembly->revision, $chosen[$assembly->id], $built->kit, $assembly->variant);
            }
        }
    }

    /**
     * The build options of «Angelegt», sent with the master data by its one 💾 (architecture 17.11.): per board the optional
     * positions, `optional[assembly][]`, and the ticked ones, `build[assembly][]`; what is not ticked is left out.
     */
    private function saveOptions(int $order, string $today): void
    {
        $built = (array) ($_POST['build'] ?? []);

        // D-1598: the variant first, so the ticks below are read against the positions it builds.
        foreach ((array) ($_POST['variant'] ?? []) as $assembly => $variant) {
            $this->service->setVariant($order, absint($assembly), absint($variant));
        }

        foreach ((array) ($_POST['optional'] ?? []) as $assembly => $optional) {
            $optional = array_map('absint', (array) $optional);
            $ticked   = array_map('absint', (array) ($built[$assembly] ?? []));
            $this->service->updateAssembly($order, absint($assembly), [], array_values(array_diff($optional, $ticked)), null, null, null, $today);
        }
    }

    /**
     * D-1300 and Stefan 26.12.2026: after the head's 💾 in «Planung» the reservations the order no longer
     * fits are given free — after the act, as a reservation's way back is its Storno (D-1701), which an act cannot undo. The
     * page names what went (`released`), so nothing goes silently.
     *
     * @param array<string, string|int> $back
     */
    private function releaseUnfitting(int $order, BuildOrder $before, array &$back): void
    {
        if ($before->step !== 'order_planned' || ! $this->service->canRelease()) {
            return;
        }

        $after = $this->service->order($order);

        // Only a change of what is built moves the demand: count, plans, revision, variant, options. A 💾 of the due date alone
        // reads nothing more.
        if ($after->count === $before->count && serialize($after->assemblies) === serialize($before->assemblies)) {
            return;
        }

        [$lists] = $this->page->context([$after]);
        $gone    = $this->service->releaseUnfitting($after, $this->service->assignedLists($after, $lists));

        if ($gone === []) {
            return;
        }

        $names = $this->service->labelsOf(array_values(array_unique(array_column($gone, 'thing'))));
        $back['unfit'] = count($gone);
        ReleasedNote::remember(array_map(static fn (array $line): string => ListPage::number($line['quantity'], 2) . ' × ' . ($names[$line['thing']] ?? '#' . $line['thing']), $gone));
    }

    /** @param array<string, string|int> $back */
    private function readd(int $order, string $today, array &$back): string
    {
        [$assembly, $position] = array_map('absint', explode(':', (string) ($_POST['readd'] ?? '')) + [0, 0]);
        $part            = $this->service->order($order)->assembly($assembly) ?? throw ManufacturingError::assemblyNotOfOrder($assembly, $order);
        $back['auftrag'] = $order;

        if (array_filter(array_column($part->fitted, 'pieces')) !== []) {
            throw ManufacturingError::readdAfterUse($assembly);
        }

        $this->service->updateAssembly($order, $assembly, [], array_values(array_diff($part->unused, [$position])), null, null, null, $today);

        return 'readded';
    }

    /**
     * Nacht-Review 12.12. (fertigung-a 5): a step sent from the order's page comes back to that page, one sent from a list's row
     * to the list — «In Bereitstellung →» and «Wieder aufnehmen» did so, «← Zurück», «In Bau →», «In Test →» jumped to the page.
     *
     * @param array<string, string|int> $back
     */
    private function backToPage(int $order, array &$back): void
    {
        if (sanitize_key((string) ($_POST['view'] ?? '')) === 'detail') {
            $back['auftrag'] = $order;
        }
    }

    /** @param array<string, string|int> $back */
    private function stepBack(int $order, array &$back): string
    {
        // His report 16.11.: back at «Angelegt» nothing stays reserved for the order; the box keeps what was moved (D-1384).
        $this->backOne($this->service->order($order));
        $this->backToPage($order, $back);

        return 'stepped_back';
    }

    /**
     * Stefan 21.11. 10:30: the selected orders one step on or back. Only the orders standing where the step starts move; into
     * «Bau» only those with nothing missing — the others need their reason, one by one (D-1301).
     *
     * @param list<int> $selected
     * @param array<string, string|int> $back
     */
    private function stepBulk(string $action, array $selected, string $today, array &$back): string
    {
        $all    = $this->service->orders();
        $from   = $action === OrdersPage::BULK_BACK ? ['order_staging', 'order_building'] : ($action === OrdersPage::BULK_STAGING ? ['order_planned'] : ['order_planned', 'order_staging']);
        $chosen = array_values(array_filter($all, static fn (BuildOrder $o): bool => in_array($o->id, $selected, true) && in_array($o->step, $from, true)));
        $short  = [];

        // D-1611: a fitted order does not go back out of «Bau»; it stays, named with its reason.
        if ($action === OrdersPage::BULK_BACK) {
            $short  = array_filter($chosen, static fn (BuildOrder $o): bool => $o->step === 'order_building' && OrdersPage::isFitted($o));
            $chosen = array_values(array_filter($chosen, static fn (BuildOrder $o): bool => ! ($o->step === 'order_building' && OrdersPage::isFitted($o))));
        }

        if ($action === OrdersPage::BULK_BUILDING) {
            $missing = $this->page->missingOf($chosen, $all);
            // E22: an order without a box stays, named like one with missing parts.
            $short   = array_filter($chosen, static fn (BuildOrder $o): bool => ($missing[$o->id] ?? 0) > 0 || $o->box === null);
            $chosen  = array_values(array_filter($chosen, static fn (BuildOrder $o): bool => ($missing[$o->id] ?? 0) === 0 && $o->box !== null));
        }

        // Prüftor 01.12. (PR-9): the selected orders move as one act, taken back with one undo.
        $act = \Taxmod\WordPress\ModelDoor::inAct(function () use ($chosen, $action, $today): void {
            foreach ($chosen as $order) {
                match ($action) {
                    OrdersPage::BULK_BACK    => $this->backOne($order),
                    OrdersPage::BULK_STAGING => $this->service->setStep($order->id, 'order_staging', $today),
                    default                  => $this->service->setStep($order->id, 'order_building', $today),
                };
            }
        })['act'];

        if ($act !== null) {
            $back['act'] = $act;
        }

        if ($short === []) {
            return 'stepped';
        }

        $back['short'] = implode(',', array_map(static fn (BuildOrder $o): int => $o->id, $short));
        BulkReport::remember(__('Next step: not every order moved', 'taxmod-manufacturing'), array_combine(
            array_map(static fn (BuildOrder $o): int => $o->id, $short),
            array_map(static fn (BuildOrder $o): string => $o->box === null ? __('No container chosen yet.', 'taxmod-manufacturing') : __('Parts are missing in the container.', 'taxmod-manufacturing'), $short)
        ));

        return $action === OrdersPage::BULK_BACK ? 'stepped_back_fitted' : 'stepped_short';
    }

    /**
     * D-1611: the selected orders one step back — «Fertig» → «Test» (D-1433 D) or «Test» → «Bau» (D-1608) — each in its own
     * act; kits too (Stefan 08.12.). An order whose way back is refused stays, named with a link to its page.
     *
     * @param list<int> $selected
     * @param array<string, string|int> $back
     */
    private function backBulk(string $action, array $selected, string $today, array &$back): string
    {
        $from    = $action === OrdersPage::BULK_BACK_TEST ? 'order_done' : 'order_test';
        $refused = [];
        // e2e 08.12.: the step the boards give (D-1433 A), as the list's tab shows it.
        $orders  = $this->service->derived($this->service->orders());

        // Prüftor 01.12. (PR-9): one act for all; a refusal is checked before its order writes, so the others stand.
        $act = \Taxmod\WordPress\ModelDoor::inAct(function () use ($orders, $selected, $from, $action, $today, &$refused): void {
            foreach ($orders as $order) {
                if (! in_array($order->id, $selected, true) || $order->step !== $from) {
                    continue;
                }

                try {
                    $action === OrdersPage::BULK_BACK_TEST ? $this->service->backToTest($order->id, $today) : $this->service->backToBuild($order->id, $today);
                } catch (ManufacturingError $error) {
                    $refused[$order->id] = $this->page->message($error);
                }
            }
        })['act'];

        if ($act !== null) {
            $back['act'] = $act;
        }

        if ($refused !== []) {
            $back['short'] = implode(',', array_keys($refused));
            BulkReport::remember(__('Back: not every order moved', 'taxmod-manufacturing'), $refused);

            return 'back_refused';
        }

        return $action === OrdersPage::BULK_BACK_TEST ? 'back_to_test' : 'back_to_build';
    }

    /**
     * D-1616 as a bulk action (Live-Check 80): every ticked order in «Bau» fitted fully and finished, in one act. An order that
     * cannot (a missing part, a kit) rolls back only itself and is named; the others stand.
     *
     * @param list<int> $selected
     * @param array<string, string|int> $back
     */
    private function fitFinishBulk(array $selected, string $today, array &$back): string
    {
        // D-1425: the time per piece, a clock «0:07:30» or minutes (7,5); empty where the stock does not price yet.
        try {
            $minutes = TimeText::typed('minutes');
        } catch (ManufacturingError) {
            return 'fit_finish_no_time';
        }

        // Stefan 01.01.2027: an empty time is 0.
        $minutes ??= $this->service->canPrice() ? 0.0 : null;

        // D-1616: what is missing is asked before anything is written — the field is not «required» (Live-Check 81).
        if ($this->service->canPrice() && ($minutes === null || $minutes < 0)) {
            return 'fit_finish_no_time';
        }
        $chosen  = array_values(array_filter($this->service->orders(), static fn (BuildOrder $o): bool => in_array($o->id, $selected, true) && $o->step === 'order_building'));
        $refused = [];

        $act = \Taxmod\WordPress\ModelDoor::inAct(function () use ($chosen, $today, $minutes, &$refused): void {
            foreach ($chosen as $order) {
                if ($order->kit) {
                    $refused[$order->id] = __('A kit is packed, not fitted: put it into test by its own page.', 'taxmod-manufacturing');
                    continue;
                }

                $boards = $order->count - min(array_map(static fn (Assembly $a): int => $a->done, $order->assemblies) ?: [0]);

                try {
                    $this->service->fitAllAndFinish($order->id, $boards, $today, [], $minutes);
                } catch (ManufacturingError $error) {
                    $refused[$order->id] = $this->page->message($error);
                }
            }
        })['act'];

        if ($act !== null) {
            $back['act'] = $act;
        }

        if ($refused !== []) {
            $back['short'] = implode(',', array_keys($refused));
            BulkReport::remember(__('Fit and finish: not every order went into test', 'taxmod-manufacturing'), $refused);

            return 'fit_finish_refused';
        }

        return 'fit_finished';
    }

    /**
     * Stefan 08.12. «drüber gehen … ja, alles ist da»: every open piece of the ticked orders in «Test» passed (D-1433 D), one
     * act; an order that cannot rolls back only itself and is named, the others stand.
     *
     * @param list<int> $selected
     * @param array<string, string|int> $back
     */
    private function finishAllBulk(array $selected, string $today, array &$back): string
    {
        try {
            $minutes = TimeText::typed('test_minutes');
        } catch (ManufacturingError) {
            $minutes = null;
        }

        // e2e 08.12.: the list's tab «In Test» shows the step the boards give (D-1433 A), the stored one often still says «In Bau».
        $chosen  = array_values(array_filter($this->service->derived($this->service->orders()), static fn (BuildOrder $o): bool => in_array($o->id, $selected, true) && $o->step === 'order_test'));
        $refused = [];

        $act = \Taxmod\WordPress\ModelDoor::inAct(function () use ($chosen, $today, $minutes, &$refused): void {
            foreach ($chosen as $order) {
                try {
                    $this->service->finishAll($order->id, $today, $minutes);
                } catch (ManufacturingError $error) {
                    $refused[$order->id] = $this->page->message($error);
                }
            }
        })['act'];

        if ($act !== null) {
            $back['act'] = $act;
        }

        if ($refused !== []) {
            $back['short'] = implode(',', array_keys($refused));
            BulkReport::remember(__('Finish all: not every order was finished', 'taxmod-manufacturing'), $refused);

            return 'finish_all_refused';
        }

        return 'finished_all_bulk';
    }

    /**
     * Back to «Planung»: Stefan 26.12.2026 (D-1837, card «Behalten, Abgleich jetzt vor 1.0», replacing his word of 30.11.) — the order
     * keeps its reservations; what a change in planning no longer fits is given free when it is saved ({@see head()}). The box
     * keeps what was moved (D-1384).
     */
    private function backOne(BuildOrder $order): void
    {
        $this->service->stepBack($order->id);
    }

    /**
     * Stefan 26.12.2026: kept reservations hold stock for the order, so planning has its way to give them all free — at the
     * order's page and row («Reservierungen lösen»), as one Storno.
     *
     * @param array<string, string|int> $back
     */
    private function releaseAll(int $order, array &$back): string
    {
        $built = $this->service->order($order);

        if (! in_array($built->step, ['order_planned', 'order_staging'], true)) {
            throw ManufacturingError::unknownStatus('release_all');
        }

        $this->service->release($order, null);
        $this->backToPage($order, $back);

        return 'released_all';
    }

    /**
     * The same for the ticked orders of «Planung»; each its own Storno, those that may not (a later step) stay and are named.
     *
     * @param list<int> $selected
     * @param array<string, string|int> $back
     */
    private function releaseBulk(array $selected, array &$back): string
    {
        $short = [];

        foreach ($selected as $order) {
            try {
                $built = $this->service->order($order);

                if (! in_array($built->step, ['order_planned', 'order_staging'], true)) {
                    throw ManufacturingError::unknownStatus('release_all');
                }

                $this->service->release($order, null);
            } catch (ManufacturingError $error) {
                $short[$order] = $this->page->message($error);
            }
        }

        if ($short === []) {
            return 'released_all';
        }

        $back['short'] = implode(',', array_keys($short));
        BulkReport::remember(__('Release reservations: not every order', 'taxmod-manufacturing'), $short);

        return 'release_refused';
    }

    /** @param array<string, string|int> $back */
    private function clear(int $order, string $today, array &$back): string
    {
        $this->service->clearBox($order, $today);
        $back['auftrag'] = $order;

        return 'cleared';
    }

    /**
     * D-1301: into building; the parts still missing are read now, and with any missing the reason must be given.
     *
     * @param array<string, string|int> $back
     */
    private function toBuilding(int $order, string $today, array &$back): string
    {
        $built           = $this->service->order($order);
        [$lists] = $this->page->context([$built]);
        $lists           = $this->service->assignedLists($built, $lists);
        $share           = $this->page->boxShare($this->service->orders(), $built) ?? $this->service->presentIn($built->box);
        $missing         = Demand::missingRows(Demand::of($built->assemblies, $lists, $built->count, Staging::available($share, $this->service->reservationRows($order), $built->box)));
        $this->backToPage($order, $back);

        $this->service->setStep($order, 'order_building', $today, $missing, sanitize_text_field(wp_unslash((string) ($_POST['reason'] ?? ''))));

        return 'building';
    }

    /**
     * @param 'order_staging'|'order_done'|'order_cancelled'|'reopen' $to
     * @param array<string, string|int> $back
     */
    /**
     * Stefan 05.12.2026: the order is deleted, its reservations given free; the page goes back to the list.
     *
     * @param array<string, string|int> $back
     */
    private function delete(int $order, array &$back): string
    {
        if (! current_user_can(\TaxmodManufacturing\WordPress\ManufacturingRights::CANCEL)) {
            $this->page->refuse(__('No permission.', 'taxmod-manufacturing'));
        }

        $act = $this->service->delete($order, SettingsTab::settings()->clearOnDelete);

        if ($act !== null) {
            $back['act'] = $act;
        }

        return 'deleted';
    }

    /**
     * Stefan 05.12.2026: the selected orders deleted, as one act each; those that may not go (a later step, a booking left)
     * stay and are named.
     *
     * @param list<int> $selected
     * @param array<string, string|int> $back
     */
    private function deleteBulk(array $selected, array &$back): string
    {
        $short = [];

        foreach ($selected as $order) {
            try {
                $act = $this->service->delete($order, SettingsTab::settings()->clearOnDelete);

                if ($act !== null) {
                    $back['act'] = $act;
                }
            } catch (ManufacturingError $error) {
                $short[$order] = $this->page->message($error);
            }
        }

        if ($short === []) {
            return 'deleted';
        }

        $back['short'] = implode(',', array_keys($short));
        BulkReport::remember(__('Delete: not every order was deleted', 'taxmod-manufacturing'), $short);

        return 'delete_refused';
    }

    private function step(int $order, string $to, string $today, array &$back): string
    {
        $this->service->setStep($order, $to, $today);
        $this->backToPage($order, $back);

        return ['order_staging' => 'staging', 'order_done' => 'closed', 'order_cancelled' => 'cancelled', 'reopen' => 'reopened'][$to];
    }
}
