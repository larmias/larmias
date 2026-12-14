<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Larmias\Engine\Swoole\Contracts\WorkerInterface;
use Larmias\Engine\Swoole\ProcessManager;
use Larmias\Engine\Swoole\Scheduler\CoWorkerScheduler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Throwable;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class CoWorkerSchedulerTest extends TestCase
{
    protected function setUp(): void
    {
        ProcessManager::setRunning(true);
    }

    public function testAddWorkerReturnsSchedulerAndStoresWorker(): void
    {
        $scheduler = new CoWorkerScheduler();
        $worker = $this->createMock(WorkerInterface::class);

        self::assertSame($scheduler, $scheduler->addWorker($worker));
        $ref = new ReflectionProperty($scheduler, 'workers');
        self::assertSame([$worker], $ref->getValue($scheduler));
    }

    public function testConstructorAcceptsWorkers(): void
    {
        $worker = $this->createMock(WorkerInterface::class);
        $scheduler = new CoWorkerScheduler([$worker]);

        $ref = new ReflectionProperty($scheduler, 'workers');
        self::assertSame([$worker], $ref->getValue($scheduler));
    }

    public function testSetStoresSettings(): void
    {
        $scheduler = new CoWorkerScheduler();
        self::assertSame($scheduler, $scheduler->set(['foo' => 'bar']));
        $ref = new ReflectionProperty($scheduler, 'settings');
        self::assertSame(['foo' => 'bar'], $ref->getValue($scheduler));
    }

    public function testStartRunsWorkerLifecycleInCoroutine(): void
    {
        $events = [];
        $worker = new RecordingWorker($events);
        $scheduler = new CoWorkerScheduler([$worker]);

        $scheduler->start();

        self::assertSame(['start:0', 'process', 'stop'], $events);
    }

    public function testStartRunsEachWorkerWithItsIndex(): void
    {
        $events = [];
        $scheduler = new CoWorkerScheduler([
            new RecordingWorker($events),
            new RecordingWorker($events),
        ]);

        $scheduler->start();

        self::assertContains('start:0', $events);
        self::assertContains('start:1', $events);
        self::assertSame(2, count(array_filter($events, fn ($e) => $e === 'process')));
        self::assertSame(2, count(array_filter($events, fn ($e) => $e === 'stop')));
    }

    public function testStartIgnoresWorkerNumInCoWorkerMode(): void
    {
        // CoWorkerScheduler 每个 worker 只跑一次，不像 WorkerPoolScheduler 按 workerNum 展开
        $events = [];
        $worker = new RecordingWorker($events);
        $worker->workerNum = 3;
        $scheduler = new CoWorkerScheduler([$worker]);

        $scheduler->start();

        self::assertSame(1, count(array_filter($events, fn ($e) => $e === 'process')));
    }

    public function testStopThrowsOutsideRunningScheduler(): void
    {
        $scheduler = new CoWorkerScheduler();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('outside the process');
        $scheduler->stop();
    }

    public function testStopMarksProcessManagerNotRunningWhenActive(): void
    {
        $scheduler = new CoWorkerScheduler();
        $ref = new ReflectionProperty(CoWorkerScheduler::class, 'active');
        $ref->setValue(null, true);

        try {
            ProcessManager::setRunning(true);
            $scheduler->stop();
            self::assertFalse(ProcessManager::isRunning());
        } finally {
            $ref->setValue(null, false);
            ProcessManager::setRunning(true);
        }
    }

    public function testReloadThrows(): void
    {
        $scheduler = new CoWorkerScheduler();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Cannot support reloading.');
        $scheduler->reload();
    }

    public function testStartWithNoWorkersCompletes(): void
    {
        $scheduler = new CoWorkerScheduler();
        $scheduler->start();
        self::assertTrue(true); // 能返回即证明没有卡死
    }
}

class RecordingWorker implements WorkerInterface
{
    public int $workerNum = 1;

    /** @param array<int, string> $events */
    public function __construct(public array &$events)
    {
    }

    public function workerStart(int $workerId): void
    {
        $this->events[] = 'start:' . $workerId;
    }

    public function process(): void
    {
        $this->events[] = 'process';
    }

    public function workerStop(): void
    {
        $this->events[] = 'stop';
    }

    public function getWorkerNum(): int
    {
        return $this->workerNum;
    }

    public function printException(Throwable $e): void
    {
        $this->events[] = 'exception:' . $e->getMessage();
    }
}
