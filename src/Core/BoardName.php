<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * N25 (2.0, assumption): which board revisions an order line of a board names — JLCPCB's line is «Leiterplatte <gerber name>»,
 * the gerber name carries the board's name and often its revision («silly-sound-bastard_v1.1»). Only a proposal: the person
 * assigns the material.
 */
final class BoardName
{
    /** Letters and digits only, lower case: «Silly Sound Bastard» and «silly-sound-bastard» read alike. */
    public static function key(string $text): string
    {
        return preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($text)) ?? '';
    }

    /**
     * @param list<array{board_label: string, revision_label: string}> $revisions
     * @return list<int> indexes into `$revisions`: those whose revision the title names too, else every revision of a board it
     *                   names; none when it names no board
     */
    public static function matches(string $title, array $revisions): array
    {
        $line   = self::key(preg_replace('/^Leiterplatte\s+/u', '', $title) ?? $title);
        $board  = [];
        $exact  = [];

        foreach ($revisions as $i => $revision) {
            $name = self::key($revision['board_label']);

            if ($line === '' || mb_strlen($name) < 3 || ! str_contains($line, $name)) {
                continue;
            }

            $board[] = $i;
            $rest    = self::key(str_replace($revision['board_label'], '', $revision['revision_label']));
            $rest    = preg_replace('/^(rev|revision|version|v)/u', '', $rest) ?? $rest;

            if ($rest !== '' && preg_match('/(rev|revision|version|v)?' . preg_quote($rest, '/') . '(?!\d)/u', str_replace($name, '', $line)) === 1) {
                $exact[] = $i;
            }
        }

        return $exact !== [] ? $exact : $board;
    }
}
