<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\TestReport;

/** B25/B27 (2.0): the dialog's step input over the revision's plan, and the order's test report from the protocols. */
final class TestReportTest extends TestCase
{
    private const PLAN = [
        ['instruction' => 'Sichtprüfung', 'kind' => 'check'],
        ['instruction' => '5 V an J1', 'kind' => 'point', 'target' => 5.0, 'tolerance' => 0.25, 'unit' => 7],
        ['instruction' => 'Firmware aufspielen', 'kind' => 'firmware', 'firmware' => 'picopost 1.2'],
    ];

    public function testTheInputIsLaidOverThePlanAndAFailedStepIsNamed(): void
    {
        $steps = TestReport::steps(self::PLAN, [0 => ['ok' => 'ok'], 1 => ['value' => 5.4], 2 => ['version' => ' 1.2 ']]);

        self::assertSame(['Sichtprüfung', '5 V an J1', 'Firmware aufspielen'], array_column($steps, 'instruction'));
        self::assertSame(5.0, $steps[1]['target'], 'the plan\'s own target, not the form\'s');
        self::assertSame('1.2', $steps[2]['version']);
        self::assertSame(['5 V an J1'], TestReport::failed($steps), '5,4 V is outside 5 ± 0,25 V');
        self::assertSame([], TestReport::failed(TestReport::steps(self::PLAN, [1 => ['value' => 5.2]])));
        self::assertSame(['Sichtprüfung'], TestReport::failed(TestReport::steps(self::PLAN, [0 => ['ok' => 'nok']])));
        self::assertSame([], TestReport::steps(self::PLAN, []), 'nothing entered: the test without a checklist, as before');
        self::assertSame([], TestReport::steps(self::PLAN, [0 => ['ok' => '']]));
    }

    public function testTheReportCountsTheLatestProtocolOfEachPiece(): void
    {
        $protocols = [
            11 => [
                ['date' => '2026-12-26', 'result' => 'failed', 'steps' => [['instruction' => '5 V an J1', 'ok' => false, 'value' => 5.6, 'firmware' => '']]],
                ['date' => '2026-12-27', 'result' => 'passed', 'steps' => [['instruction' => '5 V an J1', 'ok' => true, 'value' => 5.1, 'firmware' => ''], ['instruction' => 'Firmware aufspielen', 'ok' => true, 'value' => null, 'firmware' => '1.2']]],
            ],
            12 => [['date' => '2026-12-27', 'result' => 'passed', 'steps' => [['instruction' => '5 V an J1', 'ok' => true, 'value' => 4.9, 'firmware' => '']]]],
            13 => [],
        ];
        $rows = TestReport::rows(self::PLAN, $protocols);

        self::assertSame(['Sichtprüfung', '5 V an J1', 'Firmware aufspielen'], array_column($rows, 'instruction'), 'the plan\'s order');
        self::assertSame([2, 0, 4.9, 5.1], [$rows[1]['passed'], $rows[1]['failed'], $rows[1]['min'], $rows[1]['max']], 'only the latest test of lot 11 counts');
        self::assertSame([11 => '5.1', 12 => '4.9'], $rows[1]['pieces']);
        self::assertSame([11 => '1.2'], $rows[2]['pieces']);
        self::assertSame([], $rows[0]['pieces']);
    }
}
