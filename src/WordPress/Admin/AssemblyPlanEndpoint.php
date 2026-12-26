<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress\Admin;

use Taxmod\WordPress\Admin\ListPage;
use TaxmodManufacturing\WordPress\ManufacturingRights;
use TaxmodManufacturing\WordPress\ManufacturingService;

/**
 * Stefan 26.12.: the interactive assembly plan of the step-by-step fitting, served as its own document into the step's
 * sandboxed frame — the browser keeps it (one plan is 0.3–3 MB) instead of every step page carrying it again.
 */
final class AssemblyPlanEndpoint
{
    public const ACTION = 'taxmod_manufacturing_assembly_plan';

    /** The frame's address: the revision and the position's references, under a nonce. */
    public static function url(int $revision, string $designators): string
    {
        return wp_nonce_url(add_query_arg(['action' => self::ACTION, 'revision' => $revision, 'refs' => rawurlencode($designators)], admin_url('admin-post.php')), self::ACTION);
    }

    public static function serve(ManufacturingService $service = new ManufacturingService()): never
    {
        if (! current_user_can(ManufacturingRights::MANUFACTURE)) {
            ListPage::fail(__('You may not do this.', 'taxmod-manufacturing'));
        }

        ListPage::nonce(self::ACTION);
        $document = $service->assemblyPlanDocument(absint($_GET['revision'] ?? 0), sanitize_text_field(wp_unslash((string) ($_GET['refs'] ?? ''))));

        if ($document === '') {
            // The plan could not be fetched or is no InteractiveHtmlBom page: the board photo in the frame, as without a plan.
            // A small document of its own, so a photo on another host shows too (a redirect would only allow this host).
            $photo = $service->revisionImage(absint($_GET['revision'] ?? 0), 'large');
            $photo === '' && status_header(404);
            $document = $photo === '' ? '' : '<!DOCTYPE html><html><body><img src="' . esc_url($photo) . '" alt="' . esc_attr__('Board', 'taxmod-manufacturing') . '" width="100%"></body></html>';
        }

        if ($document === '') {
            exit;
        }

        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, max-age=3600');
        header('X-Content-Type-Options: nosniff');
        // Sandboxed also when opened outside the frame: the fetched page never runs with the admin's origin.
        header('Content-Security-Policy: sandbox allow-scripts');
        // The plan is a whole document of its own (InteractiveHtmlBom, from the revision's sources); escaping would break it.
        echo $document; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
        exit;
    }
}
