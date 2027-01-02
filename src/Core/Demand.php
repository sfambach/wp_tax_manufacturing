<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * What a build order needs, board by board, against what is fitted already and what lies in its box (D-1145, D-1146).
 *
 * ```mermaid
 * flowchart LR
 *   A["assembly: revision"] --> B["board itself × pieces"]
 *   A --> P["positions: count × pieces<br/>without «nein» and unused options"]
 *   F["fitted on n boards"] --> R["still to fit = needed − n × count"]
 *   P --> R
 *   B --> R
 *   X["box and the places in it"] --> M["missing = still to fit − there"]
 *   R --> M
 * ```
 *
 * What lies in the box is handed out in the order of the assemblies and their rows, so a part needed on two boards is
 * counted once (INFERRED). The board itself counts as used once any of its positions is fitted: its fitted count is the
 * largest of theirs (INFERRED, D-1146).
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/fertigung/konzept.md §2
 */
final class Demand
{
    /**
     * @param list<Assembly> $assemblies
     * @param array<int, list<array{id: int, thing: int, count: float, fitting: string}>> $positions revision → positions;
     *        fitting: '' (fitted), 'optional' or 'no'
     * @param array<int, float> $present thing → pieces in the box
     * @return array<int, list<array{position: int, thing: int, count: float, needed: float, boards: int, fitted: float, open: float, present: float, missing: float, optional: bool, unused: bool, later: bool}>>
     *         assembly id → rows, the board itself first (position 0); `boards`: on how many boards it is complete, `fitted`: its parts fitted (D-1763), `open`: still to fit, `later`: fitted later (D-1652)
     */
    public static function of(array $assemblies, array $positions, int $pieces, array $present): array
    {
        $left = $present;
        $out  = [];

        foreach ($assemblies as $assembly) {
            $rows = [];
            $most = 0;
            // D-1302: only finished boards have used their parts up; a fitted one still holds them in the box.
            $done = min($pieces, $assembly->done);

            // Prüftor 02.01.2027: a piece cut from a strip another position holds takes its own strips where that one is left out.
            $list   = StripCuts::forBuild($positions[$assembly->revision] ?? [], $assembly->leftOut());
            $counts = array_column($list, 'count', 'id');

            foreach ($list as $position) {
                // D-1598: a position of another variant is not part of this build at all — not needed, not shown as left out.
                if ($position['fitting'] === 'no' || $position['thing'] <= 0 || in_array($position['id'], $assembly->variantOut, true)) {
                    continue;
                }

                // His word 2026-11-15: any position can be left out at «Angelegt» (a socket when the IC is soldered directly), not only an option.
                $optional = $position['fitting'] === 'optional';
                $unused   = in_array($position['id'], $assembly->unused, true);
                // D-1652: fitted later counts like left out — nothing needed, nothing missing — but stays marked as open.
                $later    = ! $unused && in_array($position['id'], $assembly->deferred(), true);
                $skip     = $unused || $later;
                $needed   = $skip ? 0.0 : $position['count'] * $pieces;
                // D-1763: the parts as entered, capped at what the build needs; whole boards only derived from them.
                $fitted   = $skip ? 0.0 : min($needed, $assembly->fittedPieces($position['id']));
                // A piece cut from the strip of another position is fitted as that one is: it needs no strip of its own.
                $head     = (int) ($position['cut_in'] ?? 0);
                $boards   = $skip ? 0 : min($pieces, $head > 0 ? $assembly->fittedOn($head, (float) ($counts[$head] ?? 0.0)) : $assembly->fittedOn($position['id'], (float) $position['count']));
                $most     = max($most, $boards);
                $rows[]   = self::row($position['id'], $position['thing'], $position['count'], $needed, $boards, $skip ? 0 : $done, $optional, $unused, $left, $later, $position['mix'] ?? [], $fitted);
            }

            // D-1572: the bare board is its own material pointing at the revision. A revision without one has no board row
            // (Prüftor 21.11., step 3: the revision itself is no material any more).
            if ($assembly->boardThing() > 0) {
                // Live-Check 21.11. (88226): with nothing to fit every piece of the board counts as fitted (package assumption §4, 7).
                $most = array_filter($rows, static fn (array $row): bool => ! $row['unused'] && ! $row['later']) === [] ? $pieces : $most;
                array_unshift($rows, self::row(0, $assembly->boardThing(), 1.0, (float) $pieces, $most, $done, false, false, $left));
            }
            $out[$assembly->id] = $rows;
        }

        return $out;
    }

    /**
     * D-1387: a position assigned from stock counts with the material assigned to it, a substitute too; the project's parts
     * list stays as it is (as D-1384).
     *
     * D-1724: strips assigned with pieces per strip count ⌈count ÷ pieces per strip⌉ — single strips of the piece's length for a
     * piece of more rows (2×40 from 2 × 1×40, ½ each). A longer strip is cut in the staging instead (Prüftor 06.12.).
     *
     * @param array<int, list<array<string, mixed>>> $lists revision → positions, from the parts lists
     * @param array<int, int> $assigned position → material
     * @param array<int, float> $perStrip position → pieces one assigned strip gives ({@see piecesPerStrip})
     * @return array<int, list<array<string, mixed>>>
     */
    public static function withAssigned(array $lists, array $assigned, array $perStrip = []): array
    {
        if ($assigned === []) {
            return $lists;
        }

        foreach ($lists as $revision => $positions) {
            foreach ($positions as $i => $position) {
                if (isset($assigned[$position['id']]) && $assigned[$position['id']] > 0) {
                    $lists[$revision][$i]['thing'] = $assigned[$position['id']];
                    $per                           = $perStrip[$position['id']] ?? 0;

                    if ($per > 0 && abs($per - 1.0) > 1e-9) {
                        $lists[$revision][$i]['count'] = ceil((float) $position['count'] / $per - 1e-9);
                    }
                }
            }
        }

        return $lists;
    }

    /**
     * D-1737 (Stefan 08.12. «nur eines bzw. notfalls gemischte Menge»): a position is one demand, never one per alternative.
     * Where its reservations hold more than one material, the position keeps one as its own — the guide material if reserved,
     * else the one {@see withAssigned()} chose — and the others become its mix, with the pieces reserved of each. Together
     * they cover the position; the rest is missing once, as its own material.
     *
     * @param array<int, list<array<string, mixed>>>             $lists    revision → positions, after {@see withAssigned()}
     * @param array<int, list<array{thing: int, quantity: float}>> $assigned position → its reservations
     * @return array<int, list<array<string, mixed>>>
     */
    public static function withMixed(array $lists, array $assigned): array
    {
        if ($assigned === []) {
            return $lists;
        }

        foreach ($lists as $revision => $positions) {
            foreach ($positions as $i => $position) {
                $mix = [];

                foreach ($assigned[(int) ($position['id'] ?? 0)] ?? [] as $line) {
                    $thing = (int) ($line['thing'] ?? 0);

                    if ($thing > 0 && $thing !== (int) $position['thing']) {
                        $mix[$thing] = ($mix[$thing] ?? 0.0) + (float) ($line['quantity'] ?? 0.0);
                    }
                }

                $mix = array_filter($mix, static fn (float $q): bool => $q > 1e-9);

                if ($mix !== []) {
                    $lists[$revision][$i]['mix'] = $mix;
                }
            }
        }

        return $lists;
    }

    /**
     * D-1535 (P4) «Rundkontakt statt eckig»: per position its round counterpart from the place that holds most of it.
     * E40 (e2e 12.12.): a longer round strip is not cut into the plain piece here (another «Kontaktart», D-1724) — it is
     * reserved whole, as many strips as the missing pieces need; the position counts the pieces per strip (D-1724).
     * A position whose counterpart is not there in that number is left as it is.
     *
     * @param array<int, array{thing: int, quantity: float}> $positions position → its strip and the pieces missing
     * @param array<int, int>                                $round     plain strip → round counterpart
     * @param array<int, array<int, float>>                  $places    thing → place → pieces there
     * @param array<int, int>                                $pins      strip → pins
     * @param array<int, int>                                $rows      strip → rows
     * @param array<int, int>                                $loss      strip → pins lost per cut
     * @return list<array{thing: int, from: int, qty: float, position: int}>
     */
    public static function roundLines(array $positions, array $round, array $places, array $pins, array $rows, array $loss): array
    {
        $lines = [];
        $left  = $places;

        foreach ($positions as $position => $want) {
            $other = $round[$want['thing']] ?? 0;
            $at    = $left[$other] ?? [];
            arsort($at);
            $place = (int) array_key_first($at);
            $per   = $other === 0 ? 0.0 : (self::piecesPerStrip([$position => $pins[$want['thing']] ?? 0], [$position => $rows[$want['thing']] ?? 1], [$position => $other], $pins, $rows, [], $loss)[$position] ?? 0.0);
            $qty   = $per > 0.0 ? (float) ceil($want['quantity'] / $per - 1e-9) : $want['quantity'];

            if ($other === 0 || $place === 0 || $at[$place] + 0.000001 < $qty) {
                continue;
            }

            $lines[]               = ['thing' => $other, 'from' => $place, 'qty' => $qty, 'position' => (int) $position];
            $left[$other][$place] -= $qty;
        }

        return $lines;
    }

    /**
     * D-1737: the material a position takes from its reservations — the guide material where one of them holds it, else the
     * first reserved (D-1387).
     *
     * E43 (e2e 12.12.): the guide material also stays where it lies in the box (`$present`) — a stand-in assigned beside it
     * then mixes in ({@see withMixed()}), so 1 original + 1 stand-in cover 2, not just the stand-in's 1.
     *
     * @param array<int, list<array{thing: int}>> $assigned position → its reservations
     * @param array<int, int>                     $guide    position → material of the parts list
     * @param array<int, float>                   $present  thing → pieces in the order's box
     * @return array<int, int> position → material
     */
    /**
     * Live 20.12. (138338): what lies in the box plus the order's reservations that name no position — a guide material
     * reserved where it lies counts as there for {@see ownOfAssigned()}, as in the box.
     *
     * @param array<int, float>                                  $present thing → pieces in the order's box
     * @param array<int, list<array{thing: int, quantity: float}>> $loose   thing → its reservations without a position
     * @return array<int, float> thing → pieces
     */
    public static function withLoose(array $present, array $loose): array
    {
        foreach ($loose as $thing => $lines) {
            foreach ($lines as $line) {
                $present[(int) $thing] = ($present[(int) $thing] ?? 0.0) + (float) ($line['quantity'] ?? 0.0);
            }
        }

        return $present;
    }

    public static function ownOfAssigned(array $assigned, array $guide, array $present = []): array
    {
        $out = [];

        foreach ($assigned as $position => $lines) {
            $things = array_map(static fn (array $line): int => (int) ($line['thing'] ?? 0), $lines);
            $own    = (int) ($guide[$position] ?? 0);
            $out[$position] = $own > 0 && (in_array($own, $things, true) || ($present[$own] ?? 0.0) > 1e-9) ? $own : (int) ($things[0] ?? 0);
        }

        return $out;
    }

    /**
     * D-1737: the alternatives a position allows count as materials that fit it (as D-1642), in the order they are named.
     *
     * @param array<int, list<array<string, mixed>>> $lists revision → positions with `alternatives`
     * @param array<int, list<int>>                  $fits  position → materials that fit its demands
     * @return array<int, list<int>>
     */
    public static function fitsWithAlternatives(array $lists, array $fits): array
    {
        foreach ($lists as $positions) {
            foreach ($positions as $position) {
                $also = array_map('intval', $position['alternatives'] ?? []);

                if ($also !== []) {
                    $id        = (int) $position['id'];
                    $fits[$id] = array_values(array_unique([...($fits[$id] ?? []), ...$also]));
                }
            }
        }

        return $fits;
    }

    /**
     * D-1642: a position with demands takes a material that fits them as its own — no stand-in, no deviation. The guide
     * material stays while the box holds it; else the fitting one the box holds most of. The parts list stays as it is.
     *
     * ⚠️ *INFERRED (beim Bau): the guide first, then the most pieces; what fits is chosen from the box, the stock offers its
     * candidates as before (D-1539).*
     *
     * @param array<int, list<array<string, mixed>>> $lists revision → positions
     * @param array<int, list<int>>                  $fits  position → materials that fit its demands
     * @param array<int, float>                      $present thing → pieces in the box
     * @return array<int, list<array<string, mixed>>>
     */
    public static function withFitting(array $lists, array $fits, array $present): array
    {
        if ($fits === []) {
            return $lists;
        }

        foreach ($lists as $revision => $positions) {
            foreach ($positions as $i => $position) {
                $id    = (int) ($position['id'] ?? 0);
                $guide = (int) ($position['thing'] ?? 0);

                if (! isset($fits[$id])) {
                    continue;
                }

                $best = 0;

                if (($present[$guide] ?? 0.0) <= 1e-9) {
                    foreach ($fits[$id] as $thing) {
                        if (($present[$thing] ?? 0.0) > ($present[$best] ?? 0.0) + 1e-9) {
                            $best = $thing;
                        }
                    }
                }

                if ($best > 0) {
                    $lists[$revision][$i]['thing'] = $best;
                    $lists[$revision][$i]['guide'] = $guide;
                }

                // D-1737 «notfalls gemischt»: what else fits and lies in the box may cover the rest; it is used only where the
                // position's own material does not reach (row(), finished()).
                $own = (int) $lists[$revision][$i]['thing'];
                $mix = $lists[$revision][$i]['mix'] ?? [];

                foreach ($fits[$id] as $thing) {
                    if ($thing !== $own && ($present[$thing] ?? 0.0) > 1e-9) {
                        $mix[$thing] = ($mix[$thing] ?? 0.0) + $present[$thing];
                    }
                }

                if ($mix !== []) {
                    $lists[$revision][$i]['mix'] = $mix;
                }
            }
        }

        return $lists;
    }

    /**
     * Boards with every used position fitted: the smallest count over them (D-1146).
     *
     * @param list<array{position: int, boards: int, unused: bool, later?: bool}> $rows of one assembly
     */
    public static function boardsFitted(array $rows): int
    {
        $counts = array_column(array_filter($rows, static fn (array $row): bool => $row['position'] > 0 && ! $row['unused'] && ! ($row['later'] ?? false)), 'boards');

        if ($counts !== []) {
            return min($counts);
        }

        // Live-Check 21.11. (88226): a board with no part to fit is fitted as it is — every piece the board row needs.
        $board = array_values(array_filter($rows, static fn (array $row): bool => $row['position'] === 0));

        return $board === [] ? 0 : (int) round($board[0]['needed'] / max(1.0, $board[0]['count']));
    }

    /**
     * Stefan 26.12.2026 (D-1837, card «Behalten, Abgleich jetzt vor 1.0»): back in planning an order keeps its reservations; after a
     * change there (count, variant, options, revision, build plan) only what no longer fits is given free. A line chosen for a
     * position the build no longer has — another variant, left out, another revision — goes; the rest goes as surplus
     * ({@see surplusReservations()}). A reservation lies where it lies (D-1302), so a changed box gives nothing free.
     *
     * @param array<int, list<array{position: int, thing: int, open: float, needed?: float}>> $demand from {@see of()} after the change
     * @param array<int, float> $box thing → pieces in the box, without the reservations
     * @param list<array{line: int, thing: int, quantity: float, position?: int}> $lines the order's reservations
     * @return list<int> the lines to release
     */
    public static function unfittingReservations(array $demand, array $box, array $lines): array
    {
        $built = [];

        foreach ($demand as $rows) {
            foreach ($rows as $row) {
                if ($row['position'] > 0 && ($row['needed'] ?? $row['open']) > 0.0) {
                    $built[$row['position']] = $row;
                }
            }
        }

        $gone  = [];
        $kept  = [];
        // D-1387: a line chosen for a built position with another material (a stand-in) counts as that position's need of its
        // material, so the surplus check does not give it free as «not needed».
        $extra = [];

        foreach ($lines as $line) {
            $position = (int) ($line['position'] ?? 0);

            if ($position > 0 && ! isset($built[$position])) {
                $gone[] = $line['line'];

                continue;
            }

            if ($position > 0 && $built[$position]['thing'] !== $line['thing'] && ! isset($extra[$position . ':' . $line['thing']])) {
                $extra[$position . ':' . $line['thing']] = ['thing' => $line['thing'], 'open' => $built[$position]['open']];
            }

            $kept[] = $line;
        }

        return [...$gone, ...self::surplusReservations([...$demand, array_values($extra)], $box, $kept)];
    }

    /**
     * D-1300: after the count falls, the reservations the order no longer needs — whole lines, largest first, as long as what
     * stays reserved plus what lies in the box still covers what is left to fit. A line that is only partly surplus stays.
     *
     * @param array<int, list<array{thing: int, open: float}>> $demand from {@see of()} for the new count
     * @param array<int, float> $box thing → pieces in the box, without the reservations
     * @param list<array{line: int, thing: int, quantity: float}> $lines the order's reservations
     * @return list<int> the lines to release
     */
    public static function surplusReservations(array $demand, array $box, array $lines): array
    {
        $needed = [];

        foreach ($demand as $rows) {
            foreach ($rows as $row) {
                $needed[$row['thing']] = ($needed[$row['thing']] ?? 0.0) + $row['open'];
            }
        }

        $reserved = [];

        foreach ($lines as $line) {
            $reserved[$line['thing']] = ($reserved[$line['thing']] ?? 0.0) + $line['quantity'];
        }

        usort($lines, static fn (array $a, array $b): int => $b['quantity'] <=> $a['quantity']);
        $release = [];

        foreach ($lines as $line) {
            $spare = ($box[$line['thing']] ?? 0.0) + $reserved[$line['thing']] - ($needed[$line['thing']] ?? 0.0);

            if ($line['quantity'] <= $spare + 1e-9) {
                $reserved[$line['thing']] -= $line['quantity'];
                $release[]                 = $line['line'];
            }
        }

        return $release;
    }

    /**
     * Stefan 22.11. (card «Nur echte Zuweisungen», replacing the age split of 16.11.): a project box is not split among its
     * orders by age. What an order was given in the box (D-1582, its reservation naming a lot there) is its own; the rest
     * lies free for every order of the project until it is assigned.
     *
     * @param list<BuildOrder> $orders
     * @param array<int, array<int, float>> $present box → thing → pieces in it
     * @param array<int, array<int, float>> $given order → thing → pieces of its box its reservation names
     * @return array<int, array<int, float>> order → thing → pieces of its box open to it
     */
    public static function boxShares(array $orders, array $present, array $given = []): array
    {
        $free = $present;

        foreach ($orders as $order) {
            foreach ($order->box === null ? [] : ($given[$order->id] ?? []) as $thing => $pieces) {
                $free[$order->box][$thing] = max(0.0, ($free[$order->box][$thing] ?? 0.0) - $pieces);
            }
        }

        $out = [];

        foreach ($orders as $order) {
            $box = $order->box === null ? [] : $free[$order->box] ?? [];

            foreach ($order->box === null ? [] : ($given[$order->id] ?? []) as $thing => $pieces) {
                $box[$thing] = ($box[$thing] ?? 0.0) + $pieces;
            }

            $out[$order->id] = $box;
        }

        return $out;
    }

    /**
     * Which other orders of the same box were given what of it (D-1582) — the reason a line lacks what lies in the box.
     *
     * @param list<BuildOrder> $orders
     * @param array<int, array<int, float>> $given order → thing → pieces of its box given to it
     * @return array<int, array<int, array<int, float>>> order → thing → other order → pieces
     */
    public static function boxTakers(array $orders, array $given = []): array
    {
        $out = [];

        foreach ($orders as $order) {
            foreach ($orders as $other) {
                if ($other->id === $order->id || $other->box === null || $other->box !== $order->box) {
                    continue;
                }

                foreach (($given[$other->id] ?? []) as $thing => $pieces) {
                    $out[$order->id][$thing][$other->id] = $pieces;
                }
            }
        }

        return $out;
    }

    /**
     * What the box and the order's reservations outside it hold together (D-1302).
     *
     * @param array<int, float> $box      thing → pieces in the box
     * @param array<int, float> $reserved thing → pieces reserved for the order outside the box
     * @return array<int, float>
     */
    public static function together(array $box, array $reserved): array
    {
        foreach ($reserved as $thing => $pieces) {
            $box[$thing] = ($box[$thing] ?? 0.0) + $pieces;
        }

        return $box;
    }

    /**
     * What a finish would use up that its box does not hold: thing → pieces short (his word 16.11. «wenn halt nichts mehr da
     * ist»). The parts of a finished board come from the box or
     * from the order's own reservations (D-1302).
     *
     * @param array<int, float> $use thing → pieces, from {@see finished()}
     * @param array<int, float> $box thing → pieces in the box and reserved for the order, from {@see together()}
     * @return array<int, float>
     */
    public static function shortfall(array $use, array $box): array
    {
        $short = [];

        foreach ($use as $thing => $pieces) {
            $lack = $pieces - ($box[$thing] ?? 0.0);

            if ($lack > 1e-9) {
                $short[$thing] = $lack;
            }
        }

        return $short;
    }

    /** @param array<int, list<array{missing: float}>> $rows from {@see of()} */
    /**
     * The rows still short, for the build-order ability's read (D-1301).
     *
     * @param array<int, list<array<string, mixed>>> $rows
     * @return list<array{position: int, thing: int, missing: float}>
     */
    public static function shortRows(array $rows): array
    {
        $out = [];

        foreach ($rows as $list) {
            foreach ($list as $row) {
                if ($row['missing'] > 0.0) {
                    $out[] = ['position' => (int) $row['position'], 'thing' => (int) $row['thing'], 'missing' => (float) $row['missing']];
                }
            }
        }

        return $out;
    }

    public static function missingRows(array $rows): int
    {
        $count = 0;

        foreach ($rows as $list) {
            $count += count(array_filter($list, static fn (array $row): bool => $row['missing'] > 0.0));
        }

        return $count;
    }

    /**
     * D-1566 (Stefan 21.11. 15:08 «der findet die im eigenen Gebinde nicht»): a position whose part already has the position's
     * pins is a strip cut to length — it counts in pieces, not in pins (D-1398 stays for a long strip).
     *
     * @param array<int, int> $piece    position → pins per piece
     * @param array<int, int> $partOf   position → its part
     * @param array<int, int> $partPins part → its own pins, where set
     * @return array<int, int> position → pins per piece, without the cut strips
     */
    public static function withoutCutStrips(array $piece, array $partOf, array $partPins): array
    {
        return array_filter($piece, static fn (int $pins, int $position): bool => ($partPins[$partOf[$position] ?? 0] ?? 0) !== $pins, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * D-1724: Stiftleisten are kept in whole strips; pins count only when cutting. A position whose pieces are cut from a
     * strip — its own longer strip with «Polzahl» at the position (Auftrag 131636), or a longer strip assigned to a length
     * material — needs ⌈pieces ÷ pieces per strip⌉ strips. A strip is cut along its length only (D-1596): it gives
     * ⌊(columns + loss) ÷ (piece columns + loss)⌋ pieces of its own rows. A piece of more rows is made of several single
     * strips side by side (Stefan 06.12.: «2×40 mit 2 × 1×40 abdecken»), so a 1×40 gives half a 2×40.
     * A strip whose Lager record names a pack is still counted in pins (D-1178) and left out.
     *
     * @param array<int, int>  $piece     position → pins per piece
     * @param array<int, int>  $pieceRows position → rows of a piece (none: one)
     * @param array<int, int>  $partOf    position → the strip it is cut from
     * @param array<int, int>  $partPins  strip → its pins
     * @param array<int, int>  $partRows  strip → its rows (none: one)
     * @param array<int, bool> $inPins    strip → its stock is counted in pins
     * @param array<int, int>  $loss      strip → pins lost per cut
     * @return array<int, float> position → pieces one strip gives, only where the strip is cut or doubled
     */
    public static function piecesPerStrip(array $piece, array $pieceRows, array $partOf, array $partPins, array $partRows, array $inPins, array $loss): array
    {
        $out = [];

        foreach ($piece as $position => $pins) {
            $part  = $partOf[$position] ?? 0;
            $strip = $partPins[$part] ?? 0;
            $rp    = max(1, $pieceRows[$position] ?? 1);
            $rs    = max(1, $partRows[$part] ?? 1);

            if ($pins < 1 || $strip < 1 || ($inPins[$part] ?? false) || $rp % $rs !== 0 || $pins % $rp !== 0 || $strip % $rs !== 0) {
                continue;
            }

            $c = intdiv($pins, $rp);
            $C = intdiv($strip, $rs);

            if ($C < $c || ($rs === $rp && $C === $c)) {
                continue;
            }

            $cut            = max(0, $loss[$part] ?? 0);
            $out[$position] = (float) (intdiv($C + $cut, $c + $cut) * $rs) / $rp;
        }

        return $out;
    }

    /**
     * Adds the pins lost at cutting to each position's count (D-1178): one cut per piece, a piece per reference designator
     * («J1, J2» are two pieces), at least one (INFERRED). Only a position counted in pins is cut; a part that already has
     * the piece's length counts in pieces and loses nothing (D-1566, D-1603: «1×12 Menge 2» needs 2, not 3).
     *
     * @param list<array{id: int, thing: int, count: float, piece?: int, fitting: string, ref: string}> $positions
     * @param array<int, int> $loss thing → pins lost per cut
     * @return list<array{id: int, thing: int, count: float, piece?: int, fitting: string, ref: string}>
     */
    public static function withCutLoss(array $positions, array $loss): array
    {
        foreach ($positions as $i => $position) {
            $per = $loss[$position['thing']] ?? 0;

            if ($per > 0 && ($position['piece'] ?? 0) > 0) {
                $pieces                  = max(1, count(array_filter(preg_split('/[\s,;]+/', $position['ref']) ?: [], static fn (string $r): bool => $r !== '')));
                $positions[$i]['count'] = $position['count'] + $pieces * $per;
            }
        }

        return $positions;
    }

    /**
     * D-1763: whole boards a position's fitted parts make up — `floor(parts ÷ count)`; started boards do not count (10 parts at
     * 3 per board are 3 boards). Only derived: the parts are what is stored (replaces D-1146's stored boards).
     */
    public static function boardsOf(float $pieces, float $count): int
    {
        return $count > 0.0 ? (int) floor($pieces / $count + 1e-9) : 0;
    }

    /**
     * Fitted parts → the boards they make up per position (D-1763: derived for the check «Fertig ≤ voll bestückt»).
     *
     * @param array<int, float> $pieces position → fitted parts
     * @param list<array{id: int, count: float}> $positions of the assembly's revision
     * @return array<int, int> position → boards
     */
    public static function boardsFromPieces(array $pieces, array $positions): array
    {
        $per    = array_column($positions, 'count', 'id');
        $boards = [];

        foreach ($pieces as $position => $count) {
            $boards[$position] = self::boardsOf((float) $count, (float) ($per[$position] ?? 0.0));
        }

        return $boards;
    }

    /**
     * D-1302 «erst bei fertig»: what finishing `$made` more boards takes out of the box and the order's reservations — each
     * used position × its count, and the bare board ({@see Assembly::boardThing()}, D-1572); negative gives back. A left-out position
     * and one not fitted at all («no») take nothing.
     *
     * @param list<array{id: int, thing: int, count: float, fitting: string}> $positions of the assembly's revision
     * @param list<int> $unused positions left out of this assembly
     * @param array<int, float>|null $available D-1737: thing → pieces in the box and reserved; with it a mixed position takes its
     *        own material first. Without it the mix goes first (giving back takes only the own material).
     * @return array<int, float> thing → pieces, without zeros
     */
    public static function finished(Assembly $assembly, int $made, array $positions, array $unused, ?array $available = null): array
    {
        if ($made === 0) {
            return [];
        }

        $out = [];

        foreach ($positions as $position) {
            if ($position['thing'] <= 0 || $position['fitting'] === 'no' || in_array($position['id'], $unused, true)) {
                continue;
            }

            $use = $made * $position['count'];
            $mix = $made > 0 ? ($position['mix'] ?? []) : [];

            // D-1737: a mixed position uses its own material as far as it is there, then the others, as Demand::of() covers it.
            if ($mix !== [] && $available !== null) {
                $own  = min($use, max(0.0, ($available[$position['thing']] ?? 0.0) - ($out[$position['thing']] ?? 0.0)));
                $out[$position['thing']] = ($out[$position['thing']] ?? 0.0) + $own;
                $use -= $own;
            }

            foreach ($mix as $other => $pieces) {
                $take = min($use, (float) $pieces, $available === null ? INF : max(0.0, ($available[$other] ?? 0.0) - ($out[$other] ?? 0.0)));

                if ($take > 1e-9) {
                    $out[$other] = ($out[$other] ?? 0.0) + $take;
                    $use        -= $take;
                }
            }

            $out[$position['thing']] = ($out[$position['thing']] ?? 0.0) + $use;
        }

        if ($assembly->boardThing() > 0) {
            $out[$assembly->boardThing()] = ($out[$assembly->boardThing()] ?? 0.0) + $made;
        }

        return array_filter($out, static fn (float $n): bool => $n !== 0.0);
    }

    /**
     * @param array<int, float> $mix D-1737: further materials reserved for the position, thing → pieces; they cover it together
     *        with its own material, and what is still missing is missing once, as its own material
     */
    private static function row(int $position, int $thing, float $count, float $needed, int $boards, int $done, bool $optional, bool $unused, array &$left, bool $later = false, array $mix = [], ?float $fitted = null): array
    {
        $open         = max(0.0, $needed - $done * $count);
        $there        = min($open, $left[$thing] ?? 0.0);
        $left[$thing] = ($left[$thing] ?? 0.0) - $there;
        $mixed        = [];

        foreach ($mix as $other => $pieces) {
            $take = min($open - $there, $pieces, $left[$other] ?? 0.0);

            if ($take > 1e-9) {
                $left[$other]  = ($left[$other] ?? 0.0) - $take;
                $there        += $take;
                $mixed[$other] = $take;
            }
        }

        // D-1763: the board row (and a row without parts) shows its boards as parts.
        $fitted ??= $boards * $count;

        return ['position' => $position, 'thing' => $thing, 'count' => $count, 'needed' => $needed, 'boards' => $boards, 'fitted' => $fitted, 'open' => $open, 'present' => $there, 'missing' => max(0.0, $open - $there), 'optional' => $optional, 'unused' => $unused, 'later' => $later, 'mixed' => $mixed];
    }

    /**
     * Stefan 06.12.2026: the solder joints of one BOM line — a line counted in pins (`$piece` > 0) has as many joints as pins;
     * else its pieces times the part's own pins («Polzahl»), and 2 per piece where none is known (a resistor).
     */
    public static function joints(float $count, int $piece, int $partPins): int
    {
        if ($piece > 0) {
            return (int) round($count * $piece);
        }

        return (int) round($count * ($partPins > 0 ? $partPins : 2));
    }

    /**
     * The solder joints of one board: every line that is fitted — not left out, not «nicht bestücken»/«extern», not packaging.
     *
     * @param list<array{id: int, thing: int, fitting: string, joints?: int}> $positions
     * @param list<int> $unused
     */
    public static function boardJoints(array $positions, array $unused): int
    {
        $sum = 0;

        foreach ($positions as $position) {
            if ($position['thing'] > 0 && $position['fitting'] !== 'no' && ! in_array($position['id'], $unused, true)) {
                $sum += (int) ($position['joints'] ?? 0);
            }
        }

        return $sum;
    }

    /**
     * D-1724: single strips for a piece of more rows go to the positions of that piece, each as many as it needs (its
     * pieces × the rows), in list order; what is left over stays with the last. A piece no position needs gets none.
     *
     * @param list<array{thing: int, from: int, qty: float, for: int, lot?: int}> $lines strips and the piece they stand in for
     * @param array<int, array<int, float>>                            $need  piece → position → pieces
     * @param array<int, int>                                          $rows  piece → its rows
     * @return list<array{thing: int, from: int, qty: float, position: int}>
     */
    public static function singleStripsFor(array $lines, array $need, array $rows): array
    {
        $out = [];

        foreach ($lines as $line) {
            $at = $need[$line['for']] ?? [];

            $per  = max(1, $rows[$line['for']] ?? 1);
            $left = $line['qty'];
            $last = (int) array_key_last($at);

            foreach ($at as $position => $pieces) {
                $take = $position === $last ? $left : min($left, $pieces * $per);

                if ($take > 1e-9) {
                    $out[]                         = ['thing' => $line['thing'], 'from' => $line['from'], 'qty' => $take, 'position' => $position] + (isset($line['lot']) ? ['lot' => $line['lot']] : []);
                    $left                         -= $take;
                    $need[$line['for']][$position] = max(0.0, $pieces - $take / $per);
                }
            }
        }

        return $out;
    }
}
