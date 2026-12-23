<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress;

use TaxmodManufacturing\Core\ManufacturingError;

/**
 * Stage 1.4, Frage 5 (Stefan 23.12.: bought kits are kits too): marks bought materials as art «Kit», so the stock shows them as
 * kits — with «content missing» until their content is entered. Dry run by default; the real run is a data act with its card.
 */
final class KitAbility
{
    public const NAME = 'taxmod-manufacturing/mark-kits';

    public function register(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        wp_register_ability(self::NAME, [
            'label'               => __('Mark materials as kit', 'taxmod-manufacturing'),
            'description'         => 'Stage 1.4 (question 5, Stefan 2026-12-23: bought kits count as kits). Sets the art «Kit» (field assembled_art) on the materials named in `things`. A material with a revision is skipped (its art belongs to the manufacturing), one already «Kit» too. dry_run (default true) answers each material with label, whether it is a kit and why it would be skipped. dry_run=false writes one act; way back: undo that act. The stock then shows each as «Kit», with «content missing» until its Set-Inhalt is entered.',
            'category'            => 'taxmod',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'things'  => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'minItems' => 1],
                    'dry_run' => ['type' => 'boolean', 'default' => true],
                ],
                'required'             => ['things'],
                'additionalProperties' => false,
            ],
            'execute_callback'    => static function (mixed $input = null): array|\WP_Error {
                $input = is_array($input) ? $input : [];

                try {
                    return (new ManufacturingService())->markKits(array_map('intval', (array) ($input['things'] ?? [])), ($input['dry_run'] ?? true) !== false);
                } catch (ManufacturingError | \InvalidArgumentException | \RuntimeException $e) {
                    return new \WP_Error('taxmod_manufacturing_refused', $e->getMessage());
                }
            },
            'permission_callback' => static fn (): bool => current_user_can(\Taxmod\WordPress\Rights::WRITE_DATA),
            'meta'                => ['public' => true, 'annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
        ]);
    }
}
