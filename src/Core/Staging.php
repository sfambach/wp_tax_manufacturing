<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * The staging of a build order, one line per material: what is needed, what lies in the box, what is reserved elsewhere and
 * what is missing, and beneath it where it can come from (specification §3, D-1301, D-1387).
 *
 * ```mermaid
 * flowchart LR
 *   D["Demand: still to fit"] --> L["line per material"]
 *   B["box share"] --> L
 *   R["reservations outside the box"] --> L
 *   L --> S["sources: reserved rows, free places, other projects' boxes, «nicht zugewiesen»"]
 * ```
 *
 * A reservation whose lot already lies in the box counts as in the box, not a second time as reserved (his report 16.11.).
 *
 * @see /mnt/project-files/taxmod-fertigung/spezifikation-fertigungsprozess.md §3
 */
final class Staging
{
    /**
     * What counts as there for the demand: the box and what is reserved outside it.
     *
     * @param array<int, float> $box thing → pieces in the box (the order's share)
     * @param list<array{line: int, thing: int, quantity: float, places: array<int, float>, position: int}> $reservations
     * @return array<int, float> thing → pieces
     */
    public static function available(array $box, array $reservations, ?int $boxId): array
    {
        $there = $box;

        foreach (self::outside($reservations, $boxId) as $thing => $pieces) {
            $there[$thing] = ($there[$thing] ?? 0.0) + $pieces;
        }

        return $there;
    }

    /**
     * @param array<int, list<array{thing: int, open: float, missing: float}>> $demand from {@see Demand::of()} with {@see available()}
     * @param array<int, float> $box thing → pieces in the box
     * @param list<array{line: int, thing: int, quantity: float, places: array<int, float>, position: int}> $reservations
     * @param array<int, array<int, float>> $places thing → place → pieces, the box left out
     * @param list<int> $foreign the boxes of other projects (D-1601): taken from only by booking over, never reserved there
     * @param array<int, array<int, list<array{lot: int, quantity: float, reason: string}>>> $blocked thing → place → blocked lots:
     *        Stefan 23.12. — listed as «blocked» under the line while something is missing, covering nothing, offering nothing
     * @return list<array{thing: int, needed: float, box: float, reserved: float, missing: float, sources: list<array{kind: string, thing: int, place: ?int, there: float, quantity: float, line: int, position: int, lots?: list<array{lot: int, quantity: float, reason: string}>}>}>
     */
    public static function lines(array $demand, array $box, array $reservations, array $places, ?int $boxId, array $foreign = [], array $blocked = []): array
    {
        $needed  = [];
        $missing = [];

        foreach ($demand as $rows) {
            foreach ($rows as $row) {
                $needed[$row['thing']]  = ($needed[$row['thing']] ?? 0.0) + $row['open'];
                $missing[$row['thing']] = ($missing[$row['thing']] ?? 0.0) + $row['missing'];
            }
        }

        $outside = self::outside($reservations, $boxId);
        $held    = [];

        foreach ($reservations as $reservation) {
            foreach (self::spread($reservation['quantity'], $reservation['places'], $boxId, $foreign) as $place => [$there, $pieces]) {
                $held[$reservation['thing']][] = [
                    'kind'     => $boxId !== null && $place === $boxId ? 'reserved_box' : 'reserved',
                    'thing'    => $reservation['thing'],
                    'place'    => $place > 0 ? (int) $place : null,
                    'there'    => $there,
                    'quantity' => $pieces,
                    'line'     => $reservation['line'],
                    'position' => $reservation['position'],
                ];
            }
        }

        $out = [];

        foreach (array_unique([...array_keys($needed), ...array_keys($held)]) as $thing) {
            if (($needed[$thing] ?? 0.0) <= 0.0 && ! isset($held[$thing])) {
                continue;
            }

            $sources = $held[$thing] ?? [];
            $left    = $missing[$thing] ?? 0.0;
            $at      = self::ordered(array_filter($places[$thing] ?? [], static fn (float $q): bool => $q > 0.0), null, $foreign);

            // Stefan 20.11. 20:56 «du hast immer nur einen Bestand»: every place with free pieces is listed, so any of them can be
            // taken; each offers what is missing, as far as it holds. Nothing missing, nothing offered. What none of them covers stays «an keinem Lagerort».
            // Stefan 22.12. «anderes Projekt maximal ganz unten»: another project's box covers nothing, so what the own stock lacks
            // stays «an keinem Lagerort» (cut, stand-in, reorder are offered for it) and that box is listed after it.
            $offer = $left;
            $last  = [];

            foreach ($offer > 1e-9 ? $at : [] as $place => $there) {
                $source = ['kind' => 'free', 'thing' => $thing, 'place' => (int) $place, 'there' => $there, 'quantity' => min($offer, $there), 'line' => 0, 'position' => 0];

                if (in_array((int) $place, $foreign, true)) {
                    $last[] = ['kind' => 'foreign'] + $source;
                    continue;
                }

                $left     -= min(max($left, 0.0), $there);
                $sources[] = $source;
            }

            // Stefan 23.12. «einer der Posten gesperrt ist, aber … steht da frei»: a blocked lot is no source; it is named with its
            // reason so the line says why its stock does not count, and what it needs (a test result) before it can be taken.
            foreach ($offer > 1e-9 ? ($blocked[$thing] ?? []) : [] as $place => $lots) {
                if (in_array((int) $place, $foreign, true) || $lots === []) {
                    continue;
                }

                $sources[] = ['kind' => 'blocked', 'thing' => $thing, 'place' => (int) $place, 'there' => array_sum(array_column($lots, 'quantity')), 'quantity' => 0.0,
                    'line' => 0, 'position' => 0, 'lots' => $lots];
            }

            if ($left > 1e-9) {
                $sources[] = ['kind' => 'none', 'thing' => $thing, 'place' => null, 'there' => 0.0, 'quantity' => $left, 'line' => 0, 'position' => 0];
            }

            array_push($sources, ...$last);

            $out[] = [
                'thing'    => $thing,
                'needed'   => $needed[$thing] ?? 0.0,
                'box'      => $box[$thing] ?? 0.0,
                'reserved' => $outside[$thing] ?? 0.0,
                'missing'  => $missing[$thing] ?? 0.0,
                'sources'  => $sources,
            ];
        }

        return $out;
    }

    /**
     * Stefan 22.12. «andere projekte erlauben standard mässig aus»: without the switch the lines offer no other project's box;
     * what is reserved for the order stays, wherever it lies.
     *
     * @param list<array{sources: list<array{kind: string}>}> $lines
     * @return list<array{sources: list<array{kind: string}>}>
     */
    public static function withoutForeign(array $lines): array
    {
        foreach ($lines as $i => $line) {
            $lines[$i]['sources'] = array_values(array_filter($line['sources'], static fn (array $source): bool => $source['kind'] !== 'foreign'));
        }

        return $lines;
    }

    /**
     * Prüftor Fertigung 28.12. (Earth 20261228-194913-s3, Auftrag 87247 SW1/SW2): the materials still missing for which a stand-in or an
     * alternative lies ready — in the box or elsewhere in the stock. Their row says «fehlt · Ersatz möglich» (yellow) and does not count
     * as missing in the order's head; green only once the stand-in is assigned.
     *
     * @param list<array{thing: int, missing: float}>  $lines
     * @param array<int, array<int, mixed>>            $inBox   missing thing → stand-in → pieces in the box
     * @param array<int, array<int, mixed>>            $inStock missing thing → stand-in → place → pieces
     * @return array<int, true> missing thing → true
     */
    public static function standInPossible(array $lines, array $inBox, array $inStock): array
    {
        $out = [];

        foreach ($lines as $line) {
            $thing = (int) $line['thing'];

            if ((float) $line['missing'] > 1e-9 && (($inBox[$thing] ?? []) !== [] || ($inStock[$thing] ?? []) !== [])) {
                $out[$thing] = true;
            }
        }

        return $out;
    }

    /**
     * The order's missing rows ({@see Demand::missingRows()}) split: those with a stand-in ready and the rest.
     *
     * @param array<int, list<array{thing: int, missing: float}>> $demand assembly → rows
     * @param array<int, true>                                   $possible from {@see self::standInPossible()}
     * @return array{0: int, 1: int} [still missing, with a stand-in possible]
     */
    public static function missingSplit(array $demand, array $possible): array
    {
        $open = 0;
        $can  = 0;

        foreach ($demand as $rows) {
            foreach ($rows as $row) {
                if ($row['missing'] > 0.0) {
                    isset($possible[(int) $row['thing']]) ? $can++ : $open++;
                }
            }
        }

        return [$open, $can];
    }

    /**
     * Stefan 18.12. «habe ein anderes Material ausgewählt, an keinem Lagerort sollte dann verschwinden»: what is taken over
     * «Aus Bestand wählen» (also a replacement) covers the line's «an keinem Lagerort» by its quantity; covered in full, the row goes.
     *
     * @param list<array{thing: int, sources: list<array{kind: string, quantity: float}>}> $lines
     * @param array<int, list<array{quantity: float}>> $taken line's thing → the rows taken for it
     * @return list<array{thing: int, sources: list<array{kind: string, quantity: float}>}>
     */
    public static function coverByTaken(array $lines, array $taken): array
    {
        foreach ($lines as $i => $line) {
            $left = array_sum(array_column($taken[$line['thing']] ?? [], 'quantity'));

            if ($left <= 1e-9) {
                continue;
            }

            $sources = [];

            foreach ($line['sources'] as $source) {
                if ($source['kind'] === 'none') {
                    $cut                 = min($left, $source['quantity']);
                    $left               -= $cut;
                    $source['quantity'] -= $cut;

                    if ($source['quantity'] <= 1e-9) {
                        continue;
                    }
                }

                $sources[] = $source;
            }

            $lines[$i]['sources'] = $sources;
        }

        return $lines;
    }

    /**
     * F58 (e2e 19.12.): a reservation taken at a place names it. While its lot still holds the reserved pieces there, the
     * reservation lies at that place only — not laid box-first over the lot's other places. Without a place, or once the
     * pieces left it, the lot's places stay as they are.
     *
     * @param array{quantity?: mixed, places?: mixed, place?: mixed} $line a reservation line as the stock reports it
     * @return array<int, float> place → pieces of the lot there
     */
    public static function placesOf(array $line): array
    {
        $places = is_array($line['places'] ?? null) ? array_map('floatval', $line['places']) : [];
        $place  = (int) ($line['place'] ?? 0);

        if ($place > 0 && ($places[$place] ?? 0.0) + 1e-9 >= (float) ($line['quantity'] ?? 0)) {
            return [$place => $places[$place]];
        }

        return $places;
    }

    /**
     * D-1601, Stefan 30.11. «beide reserviert? … bei 2 auch reserviert»: a reservation names a lot, not a place, and one lot can
     * lie in several places. Its pieces are laid on those places once — the box first, then the stock, the most first, other
     * projects' boxes last — so only where it is taken from reads «reserviert», never more than the reservation holds.
     *
     * @param array<int, float> $places place → pieces of the lot there
     * @param list<int> $foreign
     * @return array<int, array{0: float, 1: float}> place (0 = none known) → [pieces there, pieces reserved there]
     */
    public static function spread(float $quantity, array $places, ?int $boxId, array $foreign = []): array
    {
        if ($places === []) {
            return [0 => [$quantity, $quantity]];
        }

        $out  = [];
        $left = $quantity;

        foreach (self::ordered($places, $boxId, $foreign) as $place => $there) {
            if ($left <= 1e-9) {
                break;
            }

            $take         = min($left, (float) $there);
            $left        -= $take;
            $out[$place]  = [(float) $there, $take];
        }

        return $out === [] ? [0 => [$quantity, $quantity]] : $out;
    }

    /**
     * The box first, then the stock by most pieces, other projects' boxes last (D-1601).
     *
     * @param array<int, float> $places
     * @param list<int> $foreign
     * @return array<int, float>
     */
    private static function ordered(array $places, ?int $boxId, array $foreign): array
    {
        $rank = static fn (int $place): int => $place === $boxId ? 0 : (in_array($place, $foreign, true) ? 2 : 1);
        $keys = array_keys($places);
        usort($keys, static fn (int $a, int $b): int => [$rank($a), -$places[$a]] <=> [$rank($b), -$places[$b]]);

        return array_combine($keys, array_map(static fn (int $k): float => (float) $places[$k], $keys));
    }

    /**
     * @param list<array{thing: int, quantity: float, places: array<int, float>}> $reservations
     * @return array<int, float> thing → pieces reserved outside the box
     */
    private static function outside(array $reservations, ?int $boxId): array
    {
        $out = [];

        foreach ($reservations as $reservation) {
            $inBox = $boxId !== null ? min($reservation['quantity'], (float) ($reservation['places'][$boxId] ?? 0.0)) : 0.0;
            $rest  = $reservation['quantity'] - $inBox;

            if ($rest > 0.0) {
                $out[$reservation['thing']] = ($out[$reservation['thing']] ?? 0.0) + $rest;
            }
        }

        return $out;
    }

    /**
     * D-1535 (P1): the pieces still missing of each strip counted in pins, by length — material → pins per piece →
     * pieces, from the positions' missing pins and their pins per piece. A position without pins per piece is no cut.
     *
     * @param array<int, list<array{position: int, thing: int, missing: float}>> $demand
     * @param array<int, int> $piece position → pins per piece
     * @return array<int, array<int, int>>
     */
    public static function pieces(array $demand, array $piece): array
    {
        $out = [];

        foreach ($demand as $rows) {
            foreach ($rows as $row) {
                $pins = $piece[$row['position']] ?? 0;

                if ($pins > 0 && $row['missing'] > 0.000001) {
                    $out[$row['thing']][$pins] = ($out[$row['thing']][$pins] ?? 0) + (int) ceil($row['missing'] / $pins - 1e-9);
                }
            }
        }

        foreach ($out as &$lengths) {
            krsort($lengths);
        }

        return $out;
    }

    /**
     * D-1540: who could stand in at all — another material of the same catalog node with pieces in the pool that the order does
     * not need itself. The model then says which of them carry the same key values; only those are offered.
     *
     * @param array<int, float> $missing thing → pieces still missing
     * @param array<int, int>   $nodes   record → its catalog node
     * @param array<int, float> $pool    thing → pieces there
     * @param list<int>         $needed  the order's own materials
     * @return array<int, list<int>> missing thing → candidates
     */
    public static function candidates(array $missing, array $nodes, array $pool, array $needed): array
    {
        $out = [];

        foreach ($missing as $thing => $pieces) {
            $node = $nodes[$thing] ?? 0;

            if ($pieces <= 1e-9 || $node === 0) {
                continue;
            }

            foreach ($pool as $other => $there) {
                if ($other !== $thing && $there > 1e-9 && ($nodes[$other] ?? 0) === $node && ! in_array($other, $needed, true)) {
                    $out[$thing][] = $other;
                }
            }
        }

        return $out;
    }

    /**
     * Stefan 02.01.2027 (Arcade-Joystick CPLD-Zusatzplatine: OpenC64Cart, BarrelBatteryBlaster … offered as «Ersatz»): a material
     * made for a revision — a bare board, a finished material with its variant — stands in only for one of the same revision (and
     * variant); a board never stands in for another board, nor for a material without revision, nor the other way round. Materials
     * without a revision keep their candidates.
     *
     * @param array<int, list<int>> $candidates missing thing → candidates
     * @param array<int, string>    $binding    record → its revision binding («b:<revision>», «a:<revision>:<variant>»); absent: none
     * @return array<int, list<int>>
     */
    public static function sameBinding(array $candidates, array $binding): array
    {
        $out = [];

        foreach ($candidates as $thing => $others) {
            $own  = $binding[$thing] ?? '';
            $keep = array_values(array_filter(array_map('intval', $others), static fn (int $other): bool => ($binding[$other] ?? '') === $own));

            if ($keep !== []) {
                $out[$thing] = $keep;
            }
        }

        return $out;
    }

    /**
     * Stefan 02.01.2027 (switch «Andere Projekte erlauben» off, yet stand-ins from the boxes «c64-cartridges», «PS/2 Serial Mouse
     * Adapter» were offered): without the switch a stand-in outside the box names no place in another project's box.
     *
     * @param array<int, array<int, array<int, float>>> $away    missing thing → stand-in → place → pieces
     * @param list<int>                                 $foreign other projects' boxes
     * @return array<int, array<int, array<int, float>>>
     */
    public static function awayWithoutForeign(array $away, array $foreign): array
    {
        $foreign = array_flip($foreign);
        $out     = [];

        foreach ($away as $thing => $others) {
            foreach ($others as $other => $places) {
                $left = array_diff_key($places, $foreign);

                if ($left !== []) {
                    $out[$thing][$other] = $left;
                }
            }
        }

        return $out;
    }

    /**
     * D-1737: the materials a position allows stand for each other — the guide and each named alternative; any of them may be
     * the line's material, so each one maps to the rest of its group.
     *
     * @param array<int, list<array<string, mixed>>> $plain revision → positions as the parts list has them
     * @return array<int, list<int>> material → the others its positions allow
     */
    public static function allowed(array $plain): array
    {
        $out = [];

        foreach ($plain as $positions) {
            foreach ($positions as $position) {
                $group = array_values(array_unique(array_filter([(int) ($position['thing'] ?? 0), ...array_map('intval', $position['alternatives'] ?? [])])));

                if (count($group) < 2) {
                    continue;
                }

                foreach ($group as $thing) {
                    $out[$thing] = array_values(array_unique([...($out[$thing] ?? []), ...array_diff($group, [$thing])]));
                }
            }
        }

        return $out;
    }

    /**
     * D-1737: which «parts list material → alternative» pairs a remember/forget acts on — the row button's own pair
     * («123:456»), else each ticked row that carries the material it is an alternative of (`altof[key]`); the row's key holds
     * the alternative («thing:place» or «res:line:thing:place»). Each pair once.
     *
     * @param list<mixed>         $selected ticked row keys
     * @param array<string, mixed> $altof    row key → parts list material
     * @return list<array{0: int, 1: int}>
     */
    public static function alternativePairs(string $row, array $selected, array $altof): array
    {
        if ($row !== '') {
            return preg_match('/^(\d+):(\d+)$/', $row, $m) === 1 && (int) $m[1] > 0 && (int) $m[2] > 0 ? [[(int) $m[1], (int) $m[2]]] : [];
        }

        $out = [];

        foreach ($selected as $key) {
            $key   = (string) $key;
            $of    = (int) ($altof[$key] ?? 0);
            $thing = preg_match('/^res:\d+:(\d+):\d+$/', $key, $m) === 1 || preg_match('/^(\d+):\d+$/', $key, $m) === 1 ? (int) $m[1] : 0;

            if ($of > 0 && $thing > 0 && $of !== $thing) {
                $out[$of . ':' . $thing] = [$of, $thing];
            }
        }

        return array_values($out);
    }

    /**
     * D-1737: the named alternatives of a missing material that lie in the box, whatever node they are in — added to the
     * stand-ins found by kind (D-1539), most first.
     *
     * @param array<int, array<int, float>> $found   missing thing → stand-in → pieces, from {@see substitutes()}
     * @param array<int, float>             $missing thing → pieces still missing
     * @param array<int, float>             $box     thing → pieces in the box
     * @param array<int, list<int>>         $allowed from {@see allowed()}
     * @return array<int, array<int, float>>
     */
    public static function withAllowed(array $found, array $missing, array $box, array $allowed): array
    {
        foreach ($missing as $thing => $pieces) {
            foreach ($pieces > 1e-9 ? ($allowed[$thing] ?? []) : [] as $other) {
                if (($box[$other] ?? 0.0) > 1e-9) {
                    $found[$thing][$other] = $box[$other];
                }
            }

            if (isset($found[$thing])) {
                arsort($found[$thing]);
            }
        }

        return $found;
    }

    /**
     * D-1539: what in the box could stand in for a missing material — another material of the same catalog node that the order
     * does not need itself, with the same key values or, where none has them, one the model finds near (D-1619 F2). INFERRED (Prüftor 20.11.): Stefan said «Ersatzprodukte wählen»; «same node» is the reading.
     *
     * @param array<int, float> $missing thing → pieces still missing
     * @param array<int, int>   $nodes   record → its catalog node
     * @param array<int, float> $box     thing → pieces in the box
     * @param list<int>         $needed  the materials the order needs itself; they are never offered as another's stand-in
     * @param array<int, list<int>> $alike missing thing → candidates with the same key values (D-1540) or near them (D-1619 F2)
     * @return array<int, array<int, float>> missing thing → stand-in → pieces in the box, most first
     */
    public static function substitutes(array $missing, array $nodes, array $box, array $needed, array $alike): array
    {
        $out = [];

        foreach ($missing as $thing => $pieces) {
            $node = $nodes[$thing] ?? 0;

            if ($pieces <= 1e-9 || $node === 0) {
                continue;
            }

            foreach ($box as $other => $there) {
                if ($other !== $thing && $there > 1e-9 && ($nodes[$other] ?? 0) === $node && ! in_array($other, $needed, true) && in_array($other, $alike[$thing] ?? [], true)) {
                    $out[$thing][$other] = $there;
                }
            }

            // D-1619 F2, Stefan 01.12. 12:43 «ganz ohne macht keinen Sinn. Dann haben wir eine riesenlange Liste»: the rest of the group is
            // no longer offered; what differs in one key value the model offers as near (`$alike`), the rest is found in the tree dialog.

            if (isset($out[$thing])) {
                arsort($out[$thing]);
            }
        }

        return $out;
    }

    /**
     * D-1539, Stefan 20.11. 22:29 «wo die artikel die passen liegen»: stand-ins outside the box — other materials of the same
     * catalog node with free pieces in the stock, the most first, at most `$limit` per missing material (the rest is found in
     * «Aus Bestand wählen»; a node like resistors would otherwise list hundreds).
     *
     * @param array<int, float>             $missing thing → pieces still missing
     * @param array<int, int>               $nodes   record → its catalog node
     * @param array<int, array<int, float>> $free    node → thing → free pieces outside the box
     * @param list<int>                     $needed  the order's own materials
     * @param array<int, list<int>>         $alike   missing thing → candidates with the same key values (D-1540)
     * @return array<int, list<int>> missing thing → stand-ins, most first
     */
    public static function standIns(array $missing, array $nodes, array $free, array $needed, array $alike, int $limit = 5): array
    {
        $out = [];

        foreach ($missing as $thing => $pieces) {
            $node = $nodes[$thing] ?? 0;

            if ($pieces <= 1e-9 || $node === 0) {
                continue;
            }

            $there = array_filter($free[$node] ?? [], static fn (float $q, int $other): bool => $q > 1e-9 && $other !== $thing && ! in_array($other, $needed, true) && in_array($other, $alike[$thing] ?? [], true), ARRAY_FILTER_USE_BOTH);
            arsort($there);

            if ($there !== []) {
                $out[$thing] = array_slice(array_keys($there), 0, $limit);
            }
        }

        return $out;
    }

    /**
     * Stefan 07.12. «in der Bereitstellung auch das richtige Material»: a material line whose positions all ask for another
     * piece in the parts list (a 1×40 reserved for U1 «2 × 1×12») names that piece — the strip it comes from stays the line's
     * material for the numbers and the rows below.
     *
     * @param array<int, list<array{thing: int, position: int}>> $demand assembly → rows
     * @param array<int, int>                                     $bomOf  position → material of the parts list
     * @return array<int, int> line material → the piece the parts list asks for
     */
    public static function bomPieces(array $demand, array $bomOf): array
    {
        $seen = [];

        foreach ($demand as $rows) {
            foreach ($rows as $row) {
                $seen[$row['thing']][$bomOf[$row['position']] ?? 0] = true;
            }
        }

        $out = [];

        foreach ($seen as $thing => $asked) {
            $only = array_keys($asked);

            if (count($only) === 1 && $only[0] > 0 && $only[0] !== $thing) {
                $out[$thing] = $only[0];
            }
        }

        return $out;
    }

    /** E33 (e2e 12.12.): a source offers what its strips give — the rest of the need stays for the next source, not refused whole. */
    public static function cutDefault(float $need, int $gives): float
    {
        return $gives > 0 ? min($need, (float) $gives) : $need;
    }

    /**
     * Stefan 02.01.2027 «ein Hinweis, dass was auf Lager liegt, ist in Ordnung. Aber dennoch muss es möglich sein, einen Bedarf
     * anzumelden»: what «Bedarf anmelden» asks purchasing for. The order-wide act takes what lies nowhere (D-1156); the row's
     * own act for one material takes all that is missing, even where free stock could cover it — that stock may be meant for
     * something else. What purchasing already holds for the order is not asked for twice.
     *
     * @param list<array{thing: int, missing: float, sources: list<array{kind: string, quantity: float}>}> $lines
     * @param array<int, array{announced: float, drafted: float, ordered: float}> $supply thing → what purchasing holds
     * @return array<int, float> thing → pieces to announce
     */
    public static function reorderable(array $lines, array $supply, int $one = 0): array
    {
        $out = [];

        foreach ($lines as $line) {
            $thing = (int) $line['thing'];

            if ($one > 0 && $thing !== $one) {
                continue;
            }

            $pieces = $one > 0
                ? (float) $line['missing']
                : array_sum(array_column(array_filter($line['sources'], static fn (array $source): bool => $source['kind'] === 'none'), 'quantity'));
            $stages = $supply[$thing] ?? null;

            if ($stages !== null) {
                $pieces -= $stages['announced'] + $stages['drafted'] + $stages['ordered'];
            }

            if ($pieces > 1e-9) {
                $out[$thing] = ($out[$thing] ?? 0.0) + $pieces;
            }
        }

        return $out;
    }

    /**
     * The free stock a missing material could be taken from — the hint beside «Bedarf anmelden» (Stefan 02.01.2027).
     *
     * @param array{sources: list<array{kind: string, there?: float}>} $line
     */
    public static function freeThere(array $line): float
    {
        return array_sum(array_column(array_filter($line['sources'], static fn (array $source): bool => $source['kind'] === 'free'), 'there'));
    }
}
