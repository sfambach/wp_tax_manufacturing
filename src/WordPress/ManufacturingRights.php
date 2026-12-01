<?php declare(strict_types=1);

namespace TaxmodManufacturing\WordPress;

use Taxmod\WordPress\Rights;

/**
 * The right «Fertigung» and the role that carries it: the module's own, not the modeller's (D-1585, D-1632). Touched only
 * once the modeller is loaded — its data rights stand in the role.
 *
 * @see https://github.com/sfambach/wp-taxonomy-modeler/blob/main/docs/pakete/rechte/umzug.md
 */
final class ManufacturingRights
{
    public const MANUFACTURE = 'taxmod_manufacture';

    public static function boot(): void
    {
        add_filter(Rights::FILTER, static fn (array $rights): array => $rights + [self::MANUFACTURE => __('Fertigung', 'taxmod-manufacturing')]);
        add_filter('taxmod_user_roles', [self::class, 'roles']);
    }

    /**
     * `taxmod_user_roles`: the role Fertigung, as D-1585 shipped it in the modeller.
     *
     * @param array<string, array{name: string, rights: list<string>}> $roles
     * @return array<string, array{name: string, rights: list<string>}>
     */
    public static function roles(array $roles): array
    {
        return $roles + ['taxmod_manufacture' => ['name' => __('Taxmod: Fertigung', 'taxmod-manufacturing'), 'rights' => [Rights::VIEW, Rights::WRITE_DATA, self::MANUFACTURE]]];
    }
}
