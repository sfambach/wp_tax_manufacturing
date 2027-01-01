<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\Usage;

final class UsageTest extends TestCase
{
    /** Stefan 19.12.: per material each revision of a project that uses it, with how many one board needs; not fitted is no use. */
    public function testTheProjectsPartsListsNameWhereAMaterialIsUsed(): void
    {
        $plans = [7 => [['board' => 70, 'board_label' => 'SIMM', 'revision' => 71, 'revision_label' => 'Rev 1'], ['board' => 70, 'board_label' => 'SIMM', 'revision' => 72, 'revision_label' => 'Rev 2']]];
        $lists = [
            71 => [['thing' => 5, 'count' => 8.0], ['thing' => 6, 'count' => 1.0], ['thing' => 5, 'count' => 1.0]],
            72 => [['thing' => 5, 'count' => 9.0, 'fitting' => 'no'], ['thing' => 9, 'count' => 2.0]],
        ];

        self::assertSame([5 => [['project' => 7, 'project_label' => 'GW4190', 'revision' => 71, 'revision_label' => 'SIMM · Rev 1', 'count' => 9.0]]], Usage::of($plans, [7 => 'GW4190'], $lists, [5]));
        self::assertSame([], Usage::of($plans, [7 => 'GW4190'], $lists, [42]));
    }

    /** Earth-e2e 20.12.: a revision whose word already names its board («Cart - Nano-Platine 1.2») does not get the board twice. */
    public function testARevisionThatNamesItsBoardIsNotPrefixedAgain(): void
    {
        $plans = [7 => [['board' => 70, 'board_label' => 'Cart - Nano-Platine', 'revision' => 71, 'revision_label' => 'Cart - Nano-Platine 1.2']]];

        self::assertSame('Cart - Nano-Platine 1.2', Usage::of($plans, [7 => 'Cart'], [71 => [['thing' => 5, 'count' => 1.0]]], [5])[5][0]['revision_label']);
    }

    /** Stefan 01.01.2027: the use names the revision as the lists do — once, with its number. */
    public function testTheUseTakesTheRevisionsOneName(): void
    {
        $plans = [7 => [['board' => 70, 'board_label' => 'Haupt', 'revision' => 71, 'revision_label' => 'Haupt', 'name' => 'Haupt 0.4']]];

        self::assertSame('Haupt 0.4', Usage::of($plans, [7 => 'Joy'], [71 => [['thing' => 5, 'count' => 1.0]]], [5])[5][0]['revision_label']);
    }
}
