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
        $doc = AssemblyPlanFrame::document('<html><head><script>var pcbdata = {};</script></head><body><p>x</p></body></html>', ['R1', '"><b>'], 'https://x.org/a.js?v=1&b=2');

        self::assertSame('<html><head><script>var pcbdata = {};</script></head><body><p>x</p><script src="https://x.org/a.js?v=1&amp;b=2" data-refs="[&quot;R1&quot;,&quot;\\&quot;&gt;&lt;b&gt;&quot;]"></script></body></html>', $doc);
    }

    public function testNoPlanWithoutBoardData(): void
    {
        self::assertNull(AssemblyPlanFrame::document('<html><body>PDF viewer</body></html>', ['R1'], 'a.js'));
        self::assertNull(AssemblyPlanFrame::document('var pcbdata = {};', ['R1'], 'a.js'));
    }

    public function testOnlyAnInteractiveHtmlBomPageIsAPlan(): void
    {
        self::assertTrue(AssemblyPlanFrame::isPlan('<script>var pcbdata = {};</script><body></body>'));
        self::assertFalse(AssemblyPlanFrame::isPlan('<body>404</body>'));
        self::assertFalse(AssemblyPlanFrame::isPlan(''));
    }
}
