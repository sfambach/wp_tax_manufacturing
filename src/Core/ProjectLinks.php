<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Stefan 06.12.: «in Fertigung › Aufträge würde ich einen Link zu meinem Beitrag erwarten, und auch zu GitHub — die müssen ja
 * im Projekt drin sein». The project's «Beiträge» and «Links» (media records: address and caption) as the jumps an order shows.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/fertigung/konzept.md
 */
final class ProjectLinks
{
    public const POST = 'post';
    public const LINK = 'link';

    /**
     * @param list<array{0: string, 1: int}> $items the project's media records in field order: kind (POST or LINK), record
     * @param array<int, array{url: string, label: string}> $media record → address and caption
     * @param string $home the site's address; a post of this site found by `?p=`/`?page_id=` carries its id for the editor
     * @return list<array{kind: string, label: string, url: string, post: int}> without empty addresses, each address once
     */
    public static function of(array $items, array $media, string $home): array
    {
        $out  = [];
        $seen = [];

        foreach ($items as [$kind, $record]) {
            $url = trim((string) ($media[$record]['url'] ?? ''));

            if ($url === '' || isset($seen[$url])) {
                continue;
            }

            $seen[$url] = true;
            $label      = trim((string) ($media[$record]['label'] ?? ''));
            $out[]      = ['kind' => $kind, 'label' => $label === '' ? $url : $label, 'url' => $url, 'post' => self::postId($url, $home)];
        }

        return $out;
    }

    /** The id of a post of this site addressed by `?p=` or `?page_id=`; 0 for anything else. */
    public static function postId(string $url, string $home): int
    {
        $host = static fn (string $u): string => preg_replace('/^www\./', '', strtolower((string) parse_url($u, PHP_URL_HOST)));

        if ($host($url) === '' || $host($url) !== $host($home)) {
            return 0;
        }

        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return max(0, (int) ($query['p'] ?? $query['page_id'] ?? 0));
    }
}
