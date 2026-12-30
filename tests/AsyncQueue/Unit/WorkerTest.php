<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Unit;

use Larmias\AsyncQueue\Contracts\PollingDriverInterface;
use Larmias\AsyncQueue\Contracts\QueueDriverInterface;
use Larmias\AsyncQueue\Contracts\QueueInterface;
use Larmias\AsyncQueue\Worker;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TimerInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class WorkerTest extends UnitTestCase
{
    public function testRunUsesSecondIntervalTimer(): void
    {
        $driver = $this->createMock(QueueDriverInterface::class);
        $driver->expects($this->once())->method('consumer')->with('emails');
        $queue = $this->createMock(QueueInterface::class);
        $queue->expects($this->once())->method('driver')->with('redis')->willReturn($driver);

        $timer = $this->createMock(TimerInterface::class);
        $timer->expects($this->once())
            ->method('tick')
            ->with(TimerInterface::SECOND, $this->isType('callable'))
            ->willReturnCallback(function (int $duration, callable $callback): int {
                $callback();
                return 1;
            });
        $timer->expects($this->once())->method('del')->with(1)->willReturn(true);

        $worker = new Worker($this->container(), $queue, $this->coroutine(), $timer);
        $worker->run('redis', 'emails');

        $this->assertTrue($worker->isRunning());
        $worker->stop();
        $this->assertFalse($worker->isRunning());
    }

    public function testPollingWorkerDrainsABatchAndBacksOffWhenEmpty(): void
    {
        $remaining = 65;
        $driver = $this->createMock(PollingDriverInterface::class);
        $driver->method('consumeAvailable')->with('emails')->willReturnCallback(
            static function () use (&$remaining): bool {
                if ($remaining === 0) {
                    return false;
                }
                --$remaining;
                return true;
            }
        );
        $queue = $this->createStub(QueueInterface::class);
        $queue->method('driver')->willReturn($driver);
        $timer = $this->createMock(TimerInterface::class);
        $scheduled = [];
        $timer->method('after')->willReturnCallback(function ($delay, $callback) use (&$scheduled) {
            $scheduled[] = [$delay, $callback];
            return count($scheduled);
        });
        $timer->expects($this->once())->method('del')->with(3);
        $worker = new Worker($this->container(), $queue, $this->coroutine(), $timer);
        self::assertFalse($worker->isRunning());
        $worker->run(null, 'emails');
        $scheduled[0][1]();
        self::assertSame(1, $remaining);
        $scheduled[1][1]();
        self::assertSame(0, $remaining);
        self::assertSame([1, 1, 1000], array_column($scheduled, 0));
        $worker->stop();
        self::assertFalse($worker->isRunning());
    }

    public function testRunInCoroutineConsumesUntilStopped(): void
    {
        $worker = null;
        $driver = $this->createMock(QueueDriverInterface::class);
        $driver->expects($this->once())->method('consumer')->willReturnCallback(function () use (&$worker): void {
            $worker->stop();
        });
        $queue = $this->createMock(QueueInterface::class);
        $queue->method('driver')->willReturn($driver);

        $coroutine = $this->createMock(CoroutineInterface::class);
        $coroutine->method('isCoroutine')->willReturn(true);
        $coroutine->method('isFiber')->willReturn(false);
        $coroutine->method('isTrueAsync')->willReturn(true);

        $worker = new Worker($this->container(), $queue, $coroutine, $this->createMock(TimerInterface::class));
        $worker->run();

        $this->assertFalse($worker->isRunning());
    }
}
