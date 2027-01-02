<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use TaxmodManufacturing\Core\NameFind;
use TaxmodManufacturing\WordPress\ManufacturingRights;
use TaxmodManufacturing\WordPress\ManufacturingService;

/**
 * Projects and revisions as hits by name on the head's find page (filter `taxmod_head_find`, Stefan 02.01.2027). The find page
 * (Lager ScanPage::byName) applies the filter only when no record carries the text as a code, so a code scan never reads here.
 */
final class HeadFind
{
    private const LEAST = 3;

    private const HITS = 10;

    /** @return list<array{kind: string, title: string, url: string, meta?: string}> */
    public static function found(mixed $hits, mixed $term): array
    {
        $hits = is_array($hits) ? array_values($hits) : [];
        $term = is_string($term) ? trim($term) : '';

        if (mb_strlen($term) < self::LEAST || ! current_user_can(ManufacturingRights::MANUFACTURE)) {
            return $hits;
        }

        try {
            $service  = new ManufacturingService();
            $projects = $service->projects();
            $found    = NameFind::of($projects, $service->revisionsOfProjects(array_keys($projects)), $term, self::HITS);
        } catch (\Throwable) {
            return $hits;
        }

        foreach ($found['projects'] as $project => $label) {
            $hits[] = ['kind' => __('Projects', 'taxmod-manufacturing'), 'title' => $label, 'url' => ProjectPages::projectUrl($project)];
        }

        foreach ($found['revisions'] as $revision) {
            $hits[] = ['kind' => __('Revisions', 'taxmod-manufacturing'), 'title' => $revision['name'], 'url' => ProjectPages::revisionUrl($revision['revision']), 'meta' => $revision['project']];
        }

        return $hits;
    }
}
