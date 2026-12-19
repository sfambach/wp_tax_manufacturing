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

    /** Cancel a booking of the manufacturing by its Gegenbuchung — scrap with its replacement, a refill (D-1693 (1)). */
    public const CANCEL = 'taxmod_manufacture_cancel';

    /**
     * The modeller's right to change many records at once (D-1693 (2)); named as a string and offered through the filter too,
     * so this module — played in before the modeller — runs and its administrator holds it on a modeller that has it not yet.
     */
    public const BULK = 'taxmod_bulk';

    public static function boot(): void
    {
        add_filter(Rights::FILTER, static fn (array $rights): array => $rights + [
            self::MANUFACTURE => __('Manufacturing', 'taxmod-manufacturing'),
            self::CANCEL      => __('Cancel manufacturing', 'taxmod-manufacturing'),
            self::BULK        => __('Change several records at once', 'taxmod-manufacturing'),
        ]);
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
        // D-1693 (1): the base role keeps cancelling, so nothing changes for whoever holds it.
        return $roles + ['taxmod_manufacture' => ['name' => __('Taxmod: Manufacturing', 'taxmod-manufacturing'), 'rights' => [Rights::VIEW, Rights::WRITE_DATA, self::MANUFACTURE, self::CANCEL]]];
    }

    /** D-1693 (2): a Storno of the ticked ones at once needs both rights, cancelling and changing many records. */
    public static function mayCancelMany(): bool
    {
        return current_user_can(self::CANCEL) && current_user_can(self::BULK);
    }
}
