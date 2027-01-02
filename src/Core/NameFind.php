<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Stefan 02.01.2027 («rechts oben suchen, da kommen die Revisionen und Projekte nicht»): projects and revisions whose name holds the
 * typed text, for the head's find page (filter `taxmod_head_find`). Case and accents as `mb_stripos` sees them; at most `$max` per kind.
 */
final class NameFind
{
    /**
     * @param array<int, string>                                   $projects project id → label
     * @param array<int, list<array{revision: int, name: string}>> $plans    project id → its revisions with their one name
     * @return array{projects: array<int, string>, revisions: list<array{revision: int, name: string, project: string}>}
     */
    public static function of(array $projects, array $plans, string $term, int $max): array
    {
        $term = trim($term);
        $out  = ['projects' => [], 'revisions' => []];

        if ($term === '' || $max < 1) {
            return $out;
        }

        foreach ($projects as $project => $label) {
            if (count($out['projects']) < $max && mb_stripos($label, $term) !== false) {
                $out['projects'][$project] = $label;
            }

            foreach ($plans[$project] ?? [] as $revision) {
                if (count($out['revisions']) < $max && mb_stripos($revision['name'], $term) !== false) {
                    $out['revisions'][] = ['revision' => $revision['revision'], 'name' => $revision['name'], 'project' => $label];
                }
            }
        }

        return $out;
    }
}
