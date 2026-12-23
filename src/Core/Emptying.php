<?php declare(strict_types=1);

namespace TaxmodManufacturing\Core;

/**
 * «Empty the container» of many orders at once (Matrix 1.0 no. 9): which ticked orders can be emptied, and why the others
 * cannot — the same conditions as the row's button (an ended order, a container, something left in it). A container shared
 * by several ticked orders is emptied once; every order of it counts as emptied.
 */
final class Emptying
{
    public const NOT_ENDED    = 'not_ended';
    public const NO_BOX       = 'no_box';
    public const NOTHING_LEFT = 'nothing_left';
    /** The stock refused the booking back (its message travels on its own). */
    public const REFUSED      = 'refused';

    /**
     * @param list<BuildOrder>              $orders  the ticked orders, with the step the list shows (derived)
     * @param array<int, array<int, float>> $present box → thing → pieces, read once for all boxes (CD-7)
     * @return array{0: array<int, list<int>>, 1: array<int, string>} box → its ticked orders to empty, and order → reason
     */
    public static function sort(array $orders, array $present): array
    {
        $boxes   = [];
        $refused = [];

        foreach ($orders as $order) {
            if (! $order->isClosed()) {
                $refused[$order->id] = self::NOT_ENDED;
            } elseif ($order->box === null) {
                $refused[$order->id] = self::NO_BOX;
            } elseif (array_filter($present[$order->box] ?? [], static fn (float $pieces): bool => $pieces > 1e-9) === []) {
                $refused[$order->id] = self::NOTHING_LEFT;
            } else {
                $boxes[$order->box][] = $order->id;
            }
        }

        return [$boxes, $refused];
    }

    /**
     * The refusals for the way back to the page: «12:no_box,14:nothing_left».
     *
     * @param array<int, string> $refused
     */
    public static function encode(array $refused): string
    {
        return implode(',', array_map(static fn (int $order, string $why): string => $order . ':' . $why, array_keys($refused), $refused));
    }

    /**
     * The refusals as the page got them back; anything that is not «order:known reason» is left out.
     *
     * @return array<int, string>
     */
    public static function decode(string $text): array
    {
        $out = [];

        foreach (explode(',', $text) as $pair) {
            [$order, $why] = array_pad(explode(':', $pair, 2), 2, '');

            if ((int) $order > 0 && in_array($why, [self::NOT_ENDED, self::NO_BOX, self::NOTHING_LEFT, self::REFUSED], true)) {
                $out[(int) $order] = $why;
            }
        }

        return $out;
    }
}
