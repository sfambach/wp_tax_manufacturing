<?php declare(strict_types=1);

namespace TaxmodManufacturing\Tests\Core;

use PHPUnit\Framework\TestCase;
use TaxmodManufacturing\Core\Assembly;
use TaxmodManufacturing\Core\BuildOrder;
use TaxmodManufacturing\Core\Emptying;

final class EmptyingTest extends TestCase
{
    private function order(int $id, string $step, ?int $box): BuildOrder
    {
        return new BuildOrder($id, 'F-' . $id, 1, 1, $step, $box, null, null, [new Assembly($id * 10, 300, [], [], 0, 1)]);
    }

    public function testEndedOrdersWithSomethingLeftAreEmptiedTheOthersNamedWithTheirReason(): void
    {
        [$boxes, $refused] = Emptying::sort([
            $this->order(1, 'order_done', 500),
            $this->order(2, 'order_building', 501),
            $this->order(3, 'order_done', null),
            $this->order(4, 'order_failed', 502),
            $this->order(5, 'order_cancelled', 503),
        ], [500 => [7 => 3.0], 501 => [7 => 1.0], 502 => [7 => 0.0], 503 => [8 => 2.0]]);

        self::assertSame([500 => [1], 503 => [5]], $boxes);
        self::assertSame([2 => Emptying::NOT_ENDED, 3 => Emptying::NO_BOX, 4 => Emptying::NOTHING_LEFT], $refused);
    }

    public function testASharedContainerIsEmptiedOnceForAllItsOrders(): void
    {
        [$boxes, $refused] = Emptying::sort([$this->order(1, 'order_done', 500), $this->order(2, 'order_done', 500)], [500 => [7 => 3.0]]);

        self::assertSame([500 => [1, 2]], $boxes);
        self::assertSame([], $refused);
    }

    public function testAContainerTheStockDoesNotKnowCountsAsEmpty(): void
    {
        self::assertSame([[], [1 => Emptying::NOTHING_LEFT]], Emptying::sort([$this->order(1, 'order_done', 500)], []));
    }

    public function testTheReasonsTravelThereAndBack(): void
    {
        $refused = [2 => Emptying::NOT_ENDED, 3 => Emptying::NO_BOX, 9 => Emptying::REFUSED];

        self::assertSame('2:not_ended,3:no_box,9:refused', Emptying::encode($refused));
        self::assertSame($refused, Emptying::decode(Emptying::encode($refused)));
        self::assertSame([4 => Emptying::NOTHING_LEFT], Emptying::decode('4:nothing_left,x:no_box,5:made_up,0:no_box,'));
    }
}
