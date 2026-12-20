<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Stock questions (Stefan 19.12.2026: «alle SMD-ICs in der Bauform SOP … nicht was wir als Bestand haben, sondern in den
 * Projekten»): where the projects' parts lists use these materials — per material each revision with how many one board
 * needs. A position not fitted («nein», «extern») does not count. Nothing is read here.
 */
final class Usage
{
    /**
     * @param array<int, list<array{board: int, board_label: string, revision: int, revision_label: string}>> $plans project → its revisions
     * @param array<int, string> $projects project → its name
     * @param array<int, list<array{thing: int, count: float, fitting?: string}>> $lists revision → its positions
     * @param list<int> $things
     * @return array<int, list<array{project: int, project_label: string, revision: int, revision_label: string, count: float}>> material → uses
     */
    public static function of(array $plans, array $projects, array $lists, array $things): array
    {
        $wanted = array_flip($things);
        $out    = [];

        foreach ($plans as $project => $revisions) {
            foreach ($revisions as $revision) {
                $sum = [];

                foreach ($lists[$revision['revision']] ?? [] as $position) {
                    if (isset($wanted[$position['thing']]) && ($position['fitting'] ?? '') !== 'no') {
                        $sum[$position['thing']] = ($sum[$position['thing']] ?? 0.0) + $position['count'];
                    }
                }

                foreach ($sum as $thing => $count) {
                    $out[$thing][] = [
                        'project'        => (int) $project,
                        'project_label'  => $projects[$project] ?? '#' . $project,
                        'revision'       => $revision['revision'],
                        // Earth-e2e 20.12.: a revision's word often names its board already («… - Nano-Platine 1.2»); then not twice.
                        'revision_label' => str_starts_with($revision['revision_label'], $revision['board_label']) ? $revision['revision_label'] : $revision['board_label'] . ' ' . $revision['revision_label'],
                        'count'          => $count,
                    ];
                }
            }
        }

        return $out;
    }
}
