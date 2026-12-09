<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\Demand;
use TaxmodManufacturing\Core\Staging;

/**
 * D-1737, Stefan 08.12.: of a position's alternatives only one is needed, at worst a mixed quantity that sums to the demand —
 * never a full demand per alternative. Case: Uni-Cart D1, 1N4148 as MiniMELF (guide) or SOD-123 (alternative).
 */
final class AlternativesTest extends TestCase
{
    private const GUIDE = 9101;

    private const OTHER = 9102;

    /** @return array<int, list<array<string, mixed>>> */
    private static function lists(): array
    {
        return [305 => [['id' => 700, 'thing' => self::GUIDE, 'count' => 1.0, 'fitting' => '', 'alternatives' => [self::OTHER]]]];
    }

    /** @param array<int, float> $box */
    private static function fitted(array $box): array
    {
        $lists = self::lists();

        return Demand::withFitting($lists, Demand::fitsWithAlternatives($lists, []), $box);
    }

    public function testNothingThereIsMissingOnceAsTheGuide(): void
    {
        $rows = Demand::of([new Assembly(600, 305, [], [])], self::fitted([]), 2, [])[600];

        self::assertCount(1, $rows);
        self::assertSame(self::GUIDE, $rows[0]['thing']);
        self::assertSame(2.0, $rows[0]['missing']);
    }

    public function testOnlyTheAlternativeThereTakesItWhole(): void
    {
        $box  = [self::OTHER => 3.0];
        $rows = Demand::of([new Assembly(600, 305, [], [])], self::fitted($box), 2, $box)[600];

        self::assertSame(self::OTHER, $rows[0]['thing']);
        self::assertSame(0.0, $rows[0]['missing']);
        self::assertSame(2.0, $rows[0]['needed']);
    }

    public function testTooFewOfTheGuideIsMixedWithTheAlternative(): void
    {
        $box  = [self::GUIDE => 1.0, self::OTHER => 5.0];
        $rows = Demand::of([new Assembly(600, 305, [], [])], self::fitted($box), 2, $box)[600];

        self::assertSame(self::GUIDE, $rows[0]['thing']);
        self::assertSame(2.0, $rows[0]['present']);
        self::assertSame(0.0, $rows[0]['missing']);
        self::assertSame([self::OTHER => 1.0], $rows[0]['mixed']);
    }

    public function testReservedOfBothCoversThePositionTogether(): void
    {
        $assigned = [700 => [['thing' => self::OTHER, 'quantity' => 1.0], ['thing' => self::GUIDE, 'quantity' => 1.0]]];
        $own      = Demand::ownOfAssigned($assigned, [700 => self::GUIDE]);

        self::assertSame([700 => self::GUIDE], $own);

        $lists = Demand::withMixed(Demand::withAssigned(self::lists(), $own), $assigned);
        $rows  = Demand::of([new Assembly(600, 305, [], [])], $lists, 2, [self::GUIDE => 1.0, self::OTHER => 1.0])[600];

        self::assertSame(0.0, $rows[0]['missing']);
        self::assertSame([self::OTHER => 1.0], $rows[0]['mixed']);
    }

    public function testFinishingTakesTheOwnMaterialFirstThenTheMix(): void
    {
        $box      = [self::GUIDE => 1.0, self::OTHER => 5.0];
        $position = self::fitted($box)[305];
        $assembly = new Assembly(600, 305, [700 => ['part' => 1, 'boards' => 2]], []);

        self::assertSame([self::GUIDE => 1.0], Demand::finished($assembly, 1, $position, [], $box));
        self::assertSame([self::GUIDE => 1.0, self::OTHER => 1.0], Demand::finished($assembly, 2, $position, [], $box));
        self::assertSame([self::GUIDE => -1.0], Demand::finished($assembly, -1, $position, [], $box));
    }

    public function testTheGroupStandsForEachOtherInTheStaging(): void
    {
        $allowed = Staging::allowed(self::lists());

        self::assertSame([self::GUIDE => [self::OTHER], self::OTHER => [self::GUIDE]], $allowed);
        self::assertSame([self::GUIDE => [self::OTHER => 4.0]], Staging::withAllowed([], [self::GUIDE => 2.0], [self::OTHER => 4.0], $allowed), 'any node, offered as alternative');
        self::assertSame([], Staging::withAllowed([], [self::GUIDE => 0.0], [self::OTHER => 4.0], $allowed), 'nothing missing, nothing offered');
    }
}
