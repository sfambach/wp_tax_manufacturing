<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * B25/B27 (2.0): the test of an order's boards against its revision's test plan. Two halves, both pure:
 *
 * - **Input**: what the «Bestanden …»/«Nacharbeit …» dialog sent per step, laid over the plan the stock read — so the stock
 *   gets the plan's own text, kind, target and tolerance, never what a form claims. A measuring point outside target ±
 *   tolerance, or a tick «nicht ok», is a failed step: «Bestanden» is refused naming it (Nacharbeit instead).
 * - **Report**: the protocols of the order's boards as one test report. Without serial numbers it is the order's report (per
 *   step how many passed, failed, and the measured range); with serial numbers each piece is a column (Stefan 23.12. «ohne Nr.
 *   am Auftrag, mit Nr. am Stück»).
 *
 * ```mermaid
 * flowchart LR
 *   P["plan (revision › Prüfschritte)"] --> I["dialog input"] --> S["step results"] -->|stock| PR["protocol per test at the lot"]
 *   PR --> R{"serial numbers?"}
 *   R -->|no| A["report per order: n ✓ · m ✗ · min–max"]
 *   R -->|yes| B["report per piece: a column each"]
 * ```
 */
final class TestReport
{
    /**
     * The step results for the stock: the plan's steps with what was entered. A step nothing was entered for stays without
     * result; an empty input altogether gives [] (the test without a checklist, as before).
     *
     * @param list<array{instruction: string, firmware?: string, kind?: string, target?: ?float, tolerance?: ?float, unit?: int}> $plan
     * @param array<int|string, mixed> $posted step index → ['ok' => 'ok'|'nok'|'', 'value' => number|null, 'version' => text]
     * @return list<array{instruction: string, kind: string, target: ?float, tolerance: ?float, unit: int, firmware: string, ok: ?bool, value: ?float, version: string}>
     */
    public static function steps(array $plan, array $posted): array
    {
        $out     = [];
        $entered = false;

        foreach (array_values($plan) as $n => $step) {
            $given   = is_array($posted[$n] ?? null) ? $posted[$n] : [];
            $tick    = (string) ($given['ok'] ?? '');
            $value   = $given['value'] ?? null;
            $version = trim((string) ($given['version'] ?? ''));
            $ok      = match ($tick) {
                'ok'    => true,
                'nok'   => false,
                default => null,
            };
            $value   = is_float($value) || is_int($value) ? (float) $value : null;
            $entered = $entered || $ok !== null || $value !== null || $version !== '';
            $out[]   = [
                'instruction' => $step['instruction'],
                'kind'        => (string) ($step['kind'] ?? 'check'),
                'target'      => $step['target'] ?? null,
                'tolerance'   => $step['tolerance'] ?? null,
                'unit'        => (int) ($step['unit'] ?? 0),
                'firmware'    => (string) ($step['firmware'] ?? ''),
                'ok'          => $ok,
                'value'       => $value,
                'version'     => $version,
            ];
        }

        return $entered ? $out : [];
    }

    /**
     * Whether a step passes — the stock's rule (ProtocolStep::passes), kept here so the dialog can refuse before booking.
     *
     * @param array{kind: string, target: ?float, tolerance: ?float, ok: ?bool, value: ?float, version: string} $step
     */
    public static function passes(array $step): ?bool
    {
        if ($step['ok'] === false) {
            return false;
        }

        return match ($step['kind']) {
            'point'    => $step['value'] === null ? $step['ok'] : ($step['target'] === null || abs($step['value'] - $step['target']) <= ($step['tolerance'] ?? 0.0) + 1e-9),
            'measure'  => $step['value'] === null ? $step['ok'] : true,
            'firmware' => $step['version'] === '' ? $step['ok'] : true,
            default    => $step['ok'],
        };
    }

    /**
     * @param list<array{instruction: string, kind: string, target: ?float, tolerance: ?float, ok: ?bool, value: ?float, version: string}> $steps
     * @return list<string> the instructions of the failed steps
     */
    public static function failed(array $steps): array
    {
        return array_values(array_map(static fn (array $s): string => $s['instruction'], array_filter($steps, static fn (array $s): bool => self::passes($s) === false)));
    }

    /**
     * The report of the order: per step of the plan, from each board's latest protocol, how many passed and failed and the
     * measured range; `pieces` holds per lot its cell (✓, ✗, the value or the version) for the report per piece.
     *
     * @param list<array{instruction: string}> $plan
     * @param array<int, list<array{date: string, result: string, steps: list<array{instruction: string, ok: ?bool, value: ?float, firmware: string}>}>> $protocols lot → protocols, oldest first
     * @return list<array{instruction: string, passed: int, failed: int, min: ?float, max: ?float, pieces: array<int, string>, symbol: string}>
     */
    public static function rows(array $plan, array $protocols): array
    {
        $rows = [];

        foreach ($plan as $step) {
            $rows[$step['instruction']] = ['instruction' => $step['instruction'], 'passed' => 0, 'failed' => 0, 'min' => null, 'max' => null, 'pieces' => [], 'symbol' => trim((string) ($step['symbol'] ?? ''))];
        }

        foreach ($protocols as $lot => $list) {
            $latest = end($list);

            foreach ($latest === false ? [] : $latest['steps'] as $found) {
                if (! isset($rows[$found['instruction']])) {
                    continue;
                }

                $row = &$rows[$found['instruction']];

                if ($found['ok'] === true) {
                    ++$row['passed'];
                } elseif ($found['ok'] === false) {
                    ++$row['failed'];
                }

                if ($found['value'] !== null) {
                    $row['min'] = $row['min'] === null ? $found['value'] : min($row['min'], $found['value']);
                    $row['max'] = $row['max'] === null ? $found['value'] : max($row['max'], $found['value']);
                }

                $row['pieces'][(int) $lot] = match (true) {
                    $found['value'] !== null => (string) $found['value'],
                    $found['firmware'] !== '' => $found['firmware'],
                    $found['ok'] === true    => '✓',
                    $found['ok'] === false   => '✗',
                    default                  => '○',
                };
                unset($row);
            }
        }

        return array_values($rows);
    }
}
