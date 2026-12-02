<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress;

use Taxmod\Core\Exception\ModelDoorRefused;
use Taxmod\WordPress\ModelDoor;
use TaxmodManufacturing\Core\ManufacturingError;
use TaxmodManufacturing\Core\Table;

/**
 * The module's side of the modeller's one door into the model (`Taxmod\WordPress\ModelDoor`, D-1186): it only wraps the
 * answers in the core's {@see Table} and words a refusal as {@see ManufacturingError}.
 */
final class ModelGateway
{
    private ModelDoor $door;

    /** @var array<int, Table> Review F2: node → its table, read once until the next write here or in the stock */
    private array $tables = [];
    private int $tablesAt = -1;

    public function __construct()
    {
        $this->door = new ModelDoor();
    }

    public function table(int $node): Table
    {
        $stamp = self::stockWrites();

        if ($stamp !== $this->tablesAt) {
            // The door remembers what it read; after a booking in the stock a fresh one reads again.
            $this->door     = $this->tablesAt === -1 ? $this->door : new ModelDoor();
            $this->tables   = [];
            $this->tablesAt = $stamp;
        }

        return $this->tables[$node] ??= new Table($this->ask(fn (): array => $this->door->records($node)));
    }

    /** @return array<int, array{name: string, parent: int, class: string, hidden: bool}> every node under `$node`, itself included */
    public function tree(int $node): array
    {
        return $this->ask(fn (): array => $this->door->tree($node));
    }

    /** @param list<int> $records */
    public function records(array $records): Table
    {
        return new Table($records === [] ? [] : $this->ask(fn (): array => $this->door->valuesOf($records)));
    }

    /**
     * The records whose field `$relation` points at one of these records (D-1195).
     *
     * @param list<int> $records
     * @return list<int>
     */
    public function referrers(array $records, int $relation): array
    {
        return $records === [] ? [] : $this->ask(fn (): array => $this->door->referrers($records, $relation));
    }

    /**
     * @param list<int> $records
     * @return array<int, int> record → node
     */
    public function nodesOf(array $records): array
    {
        return $records === [] ? [] : $this->ask(fn (): array => $this->door->nodesOf($records));
    }

    /**
     * Feldkatalog 21.11.: which of these fields already hold unit values; none while the modeller is older than
     * `ModelDoor::amountFields`.
     *
     * @param list<int> $fields
     * @return list<int>
     */
    public function amountFields(array $fields): array
    {
        return $fields === [] || ! method_exists($this->door, 'amountFields') ? [] : array_map('intval', $this->ask(fn (): array => $this->door->amountFields($fields)));
    }

    /** Feldkatalog 21.11.: a number in its base unit (a time in seconds) into a unit-value field; the modeller builds the part. */
    public function putAmount(int $record, int $field, float $base): void
    {
        $this->tables = [];
        $this->ask(fn (): array => [$this->door->putAmount($record, $field, $base)]);
    }

    /**
     * Feldkatalog 21.11.: the unit values of these fields in their base unit (a time in seconds), converted by the modeller;
     * an empty field or an old plain number is missing here and read as before.
     *
     * @param list<int> $records
     * @param list<int> $fields
     * @return array<int, array<int, float>> record → field → amount
     */
    public function amountsOf(array $records, array $fields): array
    {
        return $records === [] || $fields === [] || ! method_exists($this->door, 'amountsOf') ? [] : $this->ask(fn (): array => $this->door->amountsOf($records, $fields));
    }

    /** D-1612: the modeller draws and counts a duration with its stopwatch — from the release that brought `ModelDoor::startStopwatch`. */
    public function hasStopwatch(): bool
    {
        return method_exists($this->door, 'startStopwatch');
    }

    /** @return array<string, float> D-1612: symbol → factor to seconds of the field's units */
    public function durationUnits(int $field): array
    {
        return $this->ask(fn (): array => $this->door->durationUnits($field));
    }

    /** D-1612: the field that holds since when the stopwatch runs; null: the field has none. */
    public function stopwatchPartner(int $field): ?int
    {
        return $this->ask(fn (): array => [$this->door->stopwatchPartner($field)])[0];
    }

    /**
     * @param list<int> $records
     * @return array<int, array{seconds: float, since: ?string}>
     */
    public function stopwatchesOf(array $records, int $field): array
    {
        return $this->ask(fn (): array => $this->door->stopwatchesOf($records, $field));
    }

    /** D-1612: start or stop, one change each; null when it ran already or was stopped already. */
    public function stopwatch(int $record, int $field, bool $start, string $now): ?int
    {
        $this->tables = [];

        return $this->ask(fn (): array => [$start ? $this->door->startStopwatch($record, $field, $now) : $this->door->stopStopwatch($record, $field, $now)])[0];
    }

    /** D-1612: a typed time into the duration field; refused when not understood, never read as 0. */
    public function putDuration(int $record, int $field, string $typed): void
    {
        $this->tables = [];

        try {
            $this->ask(fn (): array => [$this->door->putDuration($record, $field, $typed)]);
        } catch (\Taxmod\Core\Exception\NotADuration) {
            throw ManufacturingError::notADuration($typed);
        }
    }

    /** D-1540: the modeller compares key values from 0.2.197 on; without it no stand-in is offered. */
    public function comparesKeyValues(): bool
    {
        return method_exists($this->door, 'sameKeyValuesOf');
    }

    /**
     * D-1540: which candidates carry the same key values of their category as the record — one call for all records (CD-7).
     *
     * @param array<int, list<int>> $candidates record → candidates
     * @return array<int, list<int>> record → the candidates that match
     */
    public function sameKeyValuesOf(array $candidates): array
    {
        if ($candidates === [] || ! $this->comparesKeyValues()) {
            return [];
        }

        $answer = $this->ask(fn (): array => $this->door->sameKeyValuesOf($candidates));

        // mixed: the door answers a plain array; a foreign value is dropped rather than trusted.

        return array_map(static fn (mixed $list): array => is_array($list) ? array_values(array_map('intval', $list)) : [], $answer);
    }

    /**
     * D-1642: the candidates that fit a position of a bill of materials under its demands — one call for all positions (CD-7);
     * a modeller without the demands answers nothing, and the position then needs its guide material as before.
     *
     * @param array<int, array{record: int, candidates: list<int>, demands: list<array{field: int, rule: string, value: ?string}>}> $positions
     * @return array<int, list<int>> position → the candidates that fit
     */
    public function fittingKeyValuesOf(array $positions): array
    {
        if ($positions === [] || ! method_exists($this->door, 'fittingKeyValuesOf')) {
            return [];
        }

        $answer = $this->ask(fn (): array => $this->door->fittingKeyValuesOf($positions));

        // mixed: the door answers a plain array; a foreign value is dropped rather than trusted.
        return array_map(static fn (mixed $list): array => is_array($list) ? array_values(array_map('intval', $list)) : [], $answer);
    }

    /**
     * D-1619 F2: stand-ins that differ in one key value whose rule is «nearest», nearest first, each with the deviation in the
     * screen's words; a modeller without the rules answers nothing.
     *
     * @param array<int, list<int>> $candidates record → candidates
     * @return array<int, array<int, array{have: string, want: string}>> record → candidate → the differing value of each
     */
    public function nearKeyValuesOf(array $candidates): array
    {
        if ($candidates === [] || ! method_exists($this->door, 'nearKeyValuesOf')) {
            return [];
        }

        $answer = $this->ask(fn (): array => $this->door->nearKeyValuesOf($candidates));
        $out    = [];

        // mixed: the door answers a plain array; a foreign value is dropped rather than trusted.
        foreach ($answer as $record => $others) {
            foreach (is_array($others) ? $others : [] as $other => $words) {
                $out[(int) $record][(int) $other] = ['have' => (string) ($words['have'] ?? ''), 'want' => (string) ($words['want'] ?? '')];
            }
        }

        return $out;
    }

    /**
     * «Review nötig» on records made with only what could be derived (D-1255); a modeller before 0.2.44 has no such mark.
     *
     * @param list<int> $records
     */
    public function markForReview(array $records): void
    {
        if (method_exists($this->door, 'markForReview')) {
            $this->ask(function () use ($records): array {
                $this->door->markForReview($records);

                return [];
            });
        }
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @return array<string, mixed> the modeller's answer, with the new ids under `refs`
     */
    public function write(array $changes): array
    {
        $this->tables = [];

        return $this->ask(fn (): array => $this->door->write($changes));
    }

    /** The stock's write count: a booking there may change records this module reads (Review F1/F2). */
    private static function stockWrites(): int
    {
        $gateway = \TaxmodStock\WordPress\ModelGateway::class;

        return class_exists($gateway) && property_exists($gateway, 'writes') ? (int) $gateway::$writes : 0;
    }

    /**
     * @param callable(): array<mixed> $read
     * @return array<mixed>
     */
    private function ask(callable $read): array
    {
        try {
            return $read();
        } catch (ModelDoorRefused $refused) {
            throw ManufacturingError::fromModel($refused->getMessage());
        }
    }
}
