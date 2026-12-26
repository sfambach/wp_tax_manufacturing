<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\AssemblyPlanFrame;

/** Stefan 26.12.: the interactive assembly plan in the step-by-step fitting, the current parts marked. */
final class AssemblyPlanFrameTest extends TestCase
{
    public function testReferencesSplitOnCommaAndSpaceOnce(): void
    {
        self::assertSame(['C1', 'C2', 'C3'], AssemblyPlanFrame::references(' C1, C2  C3;C1 '));
        self::assertSame([], AssemblyPlanFrame::references(''));
    }

    public function testScriptAndReferencesStandBeforeBodyEnd(): void
    {
        $doc = AssemblyPlanFrame::document('<html><head><script>var pcbdata = {};</script></head><body><p>x</p></body></html>', ['R1', '</script>'], 'run();');

        self::assertNotNull($doc);
        self::assertStringEndsWith('run();</script></body></html>', $doc);
        self::assertStringContainsString('window.taxmodPlanRefs = ["R1","\u003C\/script\u003E"]', $doc);
    }

    public function testNoPlanWithoutBoardData(): void
    {
        self::assertNull(AssemblyPlanFrame::document('<html><body>PDF viewer</body></html>', ['R1'], 'run();'));
        self::assertNull(AssemblyPlanFrame::document('var pcbdata = {};', ['R1'], 'run();'));
    }
}
