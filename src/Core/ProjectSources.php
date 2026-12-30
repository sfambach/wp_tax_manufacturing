<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * The project's original page and repository as rows of a revision's «Quellen» (Stefan 2026-12-30: «der Link zur Originalseite bzw.
 * zu unserer GitHub-Seite … wenn wir die Version getaggt haben, dass er auf die richtige Revision zeigt. Dann haben wir bei Quellen
 * alles zusammen»). Kept once at the project as sources with the category «Originalprojekt» or «Repository»; nothing at the revision.
 *
 * ```mermaid
 * flowchart LR
 *   P["Projekt › Quellen (Original, Repository)"] --> R["Revision › Quellen"]
 *   R --> T{"Tag zur Version?"}
 *   T -->|"ja"| A["github.com/o/r/tree/<tag>"]
 *   T -->|"nein"| B["github.com/o/r"]
 * ```
 */
final class ProjectSources
{
    /**
     * Owner and name of a GitHub repository address, null for any other address.
     *
     * @return ?array{0: string, 1: string}
     */
    public static function gitHub(string $address): ?array
    {
        return preg_match('~^https?://(?:www\.)?github\.com/([A-Za-z0-9-]+)/([A-Za-z0-9._-]+?)(?:\.git)?/?(?:[?#].*)?$~', trim($address), $m) === 1
            ? [$m[1], $m[2]]
            : null;
    }

    /**
     * The tag that names this version — «v0.1», «0.1», «rev0.1», «rev-0.1», «r0.1», any case; '' when none does.
     *
     * @param list<string> $tags
     */
    public static function tagOf(string $version, array $tags): string
    {
        $version = strtolower(ltrim(trim($version), 'vV'));

        if ($version === '') {
            return '';
        }

        foreach ($tags as $tag) {
            if (preg_match('/^(?:v|rev|rev-|rev_|r)?' . preg_quote($version, '/') . '$/i', trim($tag)) === 1) {
                return trim($tag);
            }
        }

        return '';
    }

    /**
     * The rows for the revision: each original page as it is, each repository at the version's tag where there is one.
     *
     * @param list<array{label: string, address: string, category: int, repository: bool}> $sources the project's, in field order
     * @param callable(string, string): list<string>                                         $tags    owner, name → the repository's tags
     * @return list<array{label: string, address: string, category: int}>
     */
    public static function rows(array $sources, string $version, callable $tags): array
    {
        $out = [];

        foreach ($sources as $source) {
            $address = trim($source['address']);
            $label   = trim($source['label']);
            $repo    = $source['repository'] ? self::gitHub($address) : null;

            if ($address === '') {
                continue;
            }

            if ($repo !== null) {
                $tag     = self::tagOf($version, $tags($repo[0], $repo[1]));
                $address = 'https://github.com/' . $repo[0] . '/' . $repo[1] . ($tag === '' ? '' : '/tree/' . rawurlencode($tag));
                $label   = ($label !== '' ? $label : $repo[0] . '/' . $repo[1]) . ($tag === '' ? '' : ' @ ' . $tag);
            }

            $out[] = ['label' => $label, 'address' => $address, 'category' => $source['category']];
        }

        return $out;
    }
}
