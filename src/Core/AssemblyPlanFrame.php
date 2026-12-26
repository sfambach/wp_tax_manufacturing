<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * Stefan 26.12.: the step-by-step fitting shows the revision's interactive assembly plan (InteractiveHtmlBom, MIT) — only
 * the board drawing, no parts list — with the current position's parts marked; the board photo only where there is no plan.
 * The plan page itself (GitHub Pages) can not be steered across domains and has no URL parameters, so its HTML is served by
 * our own endpoint into a sandboxed frame, with a small script added that hides the list and marks the references.
 */
final class AssemblyPlanFrame
{
    /** The marker of a page written by InteractiveHtmlBom: its board data. */
    private const IBOM_MARK = 'var pcbdata';

    /** Whether a fetched page is an InteractiveHtmlBom plan, which alone is kept and shown. */
    public static function isPlan(string $html): bool
    {
        return str_contains($html, self::IBOM_MARK) && stripos($html, '</body>') !== false;
    }

    /**
     * The references of one position: «C1, C2 C3» → [C1, C2, C3]; ranges like «R1-R4» stay one word (the plan names each).
     *
     * @return list<string>
     */
    public static function references(string $designators): array
    {
        $words = preg_split('/[\s,;]+/', trim($designators), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_unique($words));
    }

    /**
     * The plan's HTML with the marking script (by its address, the references in its data) added before </body>; null when
     * the page is no InteractiveHtmlBom plan.
     *
     * @param list<string> $references
     */
    public static function document(string $plan, array $references, string $scriptUrl): ?string
    {
        if (! self::isPlan($plan)) {
            return null;
        }

        $end = (int) strripos($plan, '</body>');

        $refs  = (string) json_encode(array_values($references), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // S5: the plan is its own document (served into a sandboxed frame), not a page of the admin.
        $added = '<script src="' . htmlspecialchars($scriptUrl, ENT_QUOTES) . '" data-refs="' . htmlspecialchars($refs, ENT_QUOTES) . '"></script>'; // S5: own document

        return substr($plan, 0, $end) . $added . substr($plan, $end);
    }
}
