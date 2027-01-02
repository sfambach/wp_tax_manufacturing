<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Why a manufacturing step cannot be made; the boundary turns it into a WP_Error (CD-10).
 *
 * The message is a code plus a detail, not user text: the boundary words it through the text domain (AR-2).
 */
final class ManufacturingError extends \RuntimeException
{
    private function __construct(public readonly string $reason, public readonly string $detail)
    {
        parent::__construct($reason . ': ' . $detail);
    }

    public static function notConfigured(string $key): self
    {
        return new self('not_configured', $key);
    }

    public static function shortageWithoutReason(int $order): self
    {
        return new self('shortage_without_reason', (string) $order);
    }

    /** D-1598: a chosen variant the assembly's revision does not name. */
    public static function foreignVariant(int $variant): self
    {
        return new self('foreign_variant', (string) $variant);
    }

    /** Stefan 26.12.2026: a revision is released (module «Entwicklung») before it is built or ordered. */
    public static function notReleased(int $revision): self
    {
        return new self('not_released', (string) $revision);
    }

    /** Stefan 05.12.2026: deleting goes only out of «Planung» or «Bereitstellung». */
    public static function notDeletable(int $order): self
    {
        return new self('not_deletable', (string) $order);
    }

    /** Stefan 05.12.2026: an order with a booking of its own still standing is not deleted; the booking is cancelled first. */
    public static function bookingsLeft(int $order): self
    {
        return new self('bookings_left', (string) $order);
    }

    public static function noBoardChosen(int $project): self
    {
        return new self('no_board_chosen', (string) $project);
    }

    /** Stefan 26.12.2026: an order builds exactly one revision; the project follows from it. */
    public static function oneRevisionPerOrder(int $project): self
    {
        return new self('one_revision_per_order', (string) $project);
    }

    public static function projectWithoutBoards(int $project): self
    {
        return new self('project_without_boards', (string) $project);
    }

    /** D-1300: a closed order keeps its count. */
    public static function headFixed(int $order): self
    {
        return new self('head_fixed', (string) $order);
    }

    /** Stefan 21.11. 15:08 «was soll die Fehlermeldung heißen»: the stock names no place «Wareneingang Produktion». */
    public static function noProductionInbound(): self
    {
        return new self('no_production_inbound', '');
    }

    /** Stefan 21.11. 10:34: the plans of an order change only while it is planned. */
    public static function boardsFixed(int $order): self
    {
        return new self('boards_fixed', (string) $order);
    }

    /** D-1373: a step back only until the first booking; after it, back is «Storno». */
    public static function noStepBack(int $order): self
    {
        return new self('no_step_back', (string) $order);
    }

    /** A left-out position comes back only while nothing of the board is used yet (architecture 2026-11-15). */
    public static function readdAfterUse(int $assembly): self
    {
        return new self('readd_after_use', (string) $assembly);
    }

    /** D-1300: the count never falls below the finished boards. */
    public static function countBelowDone(int $count, int $done): self
    {
        return new self('count_below_done', $count . ' < ' . $done);
    }

    /** D-1305: a deadline is a whole number of days. */
    public static function deadlineNotWhole(string $channel, string $given): self
    {
        return new self('deadline_not_whole', $channel . ': ' . $given);
    }

    /** D-1425: the hourly wage and the set-up time are decimals from 0. */
    public static function notAnAmount(string $setting, string $given): self
    {
        return new self('not_an_amount', $setting . ': ' . $given);
    }

    /** D-1419: «nicht bestanden» needs what was found, «Verschrotten» its reason. */
    public static function textNeeded(string $field): self
    {
        return new self('text_needed', $field);
    }

    /** B25: «Bestanden» with a test step that failed — the steps, joined. */
    public static function stepsFailed(string $steps): self
    {
        return new self('steps_failed', $steps);
    }

    /** D-1300: the wished date is a day, Y-m-d. */
    public static function dueNotDate(string $given): self
    {
        return new self('due_not_date', $given);
    }

    /** Live 20.12. (Auftrag 138338): with «Planung überspringen» an order is created with its box. */
    /** Stefan 02.01.2027: the new project box asked in the order's dialog was refused by the stock; the detail is its words. */
    public static function newBoxRefused(string $why): self
    {
        return new self('new_box_refused', $why);
    }

    public static function boxNeededToSkipPlanning(): self
    {
        return new self('box_needed_to_skip_planning', '');
    }

    /** A finish would use up parts its box does not hold; the detail names them. */
    public static function shortAtFinish(string $parts): self
    {
        return new self('short_at_finish', $parts);
    }

    public static function countNotPositive(string $given): self
    {
        return new self('count_not_positive', $given);
    }

    public static function unknownOrder(int $order): self
    {
        return new self('unknown_order', (string) $order);
    }

    public static function assemblyNotOfOrder(int $assembly, int $order): self
    {
        return new self('assembly_not_of_order', $assembly . '/' . $order);
    }

    /** D-1612: a typed time the duration field does not understand. */
    public static function notADuration(string $typed): self
    {
        return new self('not_a_duration', $typed);
    }

    public static function unknownStatus(string $key): self
    {
        return new self('unknown_status', $key);
    }

    public static function positionNotOnRevision(int $position, int $revision): self
    {
        return new self('position_not_on_revision', $position . '/' . $revision);
    }

    /** D-1763: fitted parts below 0 or above parts per board × boards of the order. */
    public static function piecesOutOfRange(float $given, float $most): self
    {
        return new self('pieces_out_of_range', $given . '/' . $most);
    }

    public static function boardsOutOfRange(int $given, int $pieces): self
    {
        return new self('boards_out_of_range', $given . '/' . $pieces);
    }

    public static function doneBeyondFitted(int $done, int $fitted): self
    {
        return new self('done_beyond_fitted', $done . '>' . $fitted);
    }

    /** D-1419: «Fertigung abschließen» for more boards than are fully fitted and not yet completed. */
    public static function notReadyToFinish(int $asked, int $ready): self
    {
        return new self('not_ready_to_finish', $asked . '>' . $ready);
    }

    /** D-1419: the bookings of a completion must be one act; without the modeller's bracket nothing is booked. */
    public static function noActBracket(): self
    {
        return new self('no_act_bracket', '');
    }

    /** Stefan 30.11.: «Zurück in Bau» only while no board is tested — a result is taken back first («Zurück in Test»). */
    public static function boardsTested(int $order): self
    {
        return new self('boards_tested', (string) $order);
    }

    public static function testsOpen(int $order): self
    {
        return new self('tests_open', (string) $order);
    }

    public static function nothingSelected(): self
    {
        return new self('nothing_selected', '');
    }

    public static function sparteNeeded(int $revision): self
    {
        return new self('sparte_needed', (string) $revision);
    }

    /** D-1572: «Platinenmaterial erzeugen» on a record that is no board revision. */
    public static function notARevision(int $record): self
    {
        return new self('not_a_revision', (string) $record);
    }

    public static function stockRefused(string $message): self
    {
        return new self('stock_refused', $message);
    }

    /** D-1724 (e2e 06.12.): the strips were cut, the reservation of the pieces for the position was refused. */
    public static function cutNotReserved(string $message): self
    {
        return new self('cut_not_reserved', $message);
    }

    public static function assembliesNotDone(int $order): self
    {
        return new self('assemblies_not_done', (string) $order);
    }

    /** D-1652: «später bestücken» only before the first board is finished — else the finished ones would be charged twice. */
    public static function laterAfterDone(int $assembly): self
    {
        return new self('later_after_done', (string) $assembly);
    }

    /** D-1653: «Fertiggestellt» asks each open position «Nachbestücken» or «Nicht im Lieferumfang». */
    public static function deferredUndecided(string $refs): self
    {
        return new self('deferred_undecided', $refs);
    }

    public static function fromModel(string $message): self
    {
        return new self('model_refused', $message);
    }
}
