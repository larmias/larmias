<?php

declare(strict_types=1);

namespace LarmiasTest\Task;

use Closure;
use JsonSerializable;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\ChannelInterface;
use Larmias\Task\Client\SyncWait;
use Larmias\Task\Command\TaskCommand;
use Larmias\Task\Enum\WorkerStatus;
use Larmias\Task\Exceptions\TaskException;
use Larmias\Task\Exceptions\TaskTimeoutException;
use Larmias\Task\Store\TaskStore;
use Larmias\Task\Task;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use stdClass;

use function bin2hex;
use function json_decode;
use function json_encode;
use function microtime;
use function random_bytes;
use function serialize;
use function strlen;
use function unserialize;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class TaskTest extends TestCase
{
    public function testGeneratesIdWhenMissing(): void
    {
        $task = new Task('strlen', ['abc']);

        self::assertNotSame('', $task->getId());
        self::assertSame(32, strlen($task->getId()));
        self::assertNotSame($task->getId(), (new Task('strlen', ['abc']))->getId());
    }

    public function testJsonRoundTripWithStringHandler(): void
    {
        $task = new Task('strlen', ['abc'], 5, bin2hex(random_bytes(8)));
        $data = json_decode(json_encode($task, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        $parsed = Task::parse($data);
        self::assertSame($task->getId(), $parsed->getId());
        self::assertSame('strlen', $parsed->getHandler());
        self::assertSame(['abc'], $parsed->getArgs());
        self::assertSame(5, $parsed->getPriority());
    }

    public function testJsonRoundTripWithArrayHandler(): void
    {
        $task = new Task([self::class, 'handle'], [1, 2]);
        $data = json_decode(json_encode($task, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        $parsed = Task::parse($data);
        self::assertSame([self::class, 'handle'], $parsed->getHandler());
        self::assertSame([1, 2], $parsed->getArgs());
    }

    public function testJsonRoundTripWithClosureHandler(): void
    {
        $task = new Task(static fn (int $n): int => $n + 1, [41]);
        $data = json_decode(json_encode($task, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        $handler = Task::parse($data)->getHandler();
        self::assertInstanceOf(Closure::class, $handler);
        self::assertSame(42, $handler(41));
    }

    public function testRejectsInvalidHandlerArray(): void
    {
        $this->expectException(TaskException::class);
        new Task(['only-one-element']);
    }

    public function testRejectsClosureArgument(): void
    {
        $this->expectException(TaskException::class);
        new Task('strlen', [static fn (): int => 1]);
    }

    public function testRejectsPlainObjectArgument(): void
    {
        $this->expectException(TaskException::class);
        new Task('strlen', [new stdClass()]);
    }

    public function testAllowsJsonSerializableArgument(): void
    {
        $value = new class implements JsonSerializable {
            public function jsonSerialize(): array
            {
                return ['a' => 1];
            }
        };

        $task = new Task('strlen', [$value]);
        self::assertSame([$value], $task->getArgs());
    }

    public function testParseRejectsMissingHandler(): void
    {
        $this->expectException(TaskException::class);
        Task::parse([]);
    }

    public function testParseRejectsInvalidArgsAndPriority(): void
    {
        $this->expectException(TaskException::class);
        Task::parse(['handler' => 'strlen', 'args' => 'not-array']);
    }

    public function testParseRejectsInvalidPriority(): void
    {
        $this->expectException(TaskException::class);
        Task::parse(['handler' => 'strlen', 'priority' => '1']);
    }

    public function testStoreReturnsHigherPriorityFirst(): void
    {
        $store = new TaskStore();
        $low = new Task('strlen', [], 1);
        $high = new Task('strlen', [], 10);

        $store->publish($low);
        $store->publish($high);

        self::assertSame($high->getId(), $store->pop()['task']->getId());
        self::assertSame($low->getId(), $store->pop()['task']->getId());
        self::assertNull($store->pop());
    }

    public function testStoreFinishRequiresAssignedWorker(): void
    {
        $store = new TaskStore();
        $task = new Task('strlen', []);

        $store->taskAssign($task->getId(), 7, $task, 3);

        self::assertNull($store->taskFinish($task->getId(), 8));
        $record = $store->taskFinish($task->getId(), 7);
        self::assertIsArray($record);
        self::assertSame(3, $record['publisher']);
        self::assertSame(7, $record['worker']);
        self::assertNull($store->taskFinish($task->getId(), 7));
    }

    public function testStoreTaskClearReturnsRecordsForBothRoles(): void
    {
        $store = new TaskStore();
        $first = new Task('strlen', []);
        $second = new Task('strlen', []);
        $third = new Task('strlen', []);

        $store->taskAssign($first->getId(), 1, $first, 100);
        $store->taskAssign($second->getId(), 1, $second, 101);
        $store->taskAssign($third->getId(), 2, $third, 1);

        $cleared = $store->taskClear(1);
        self::assertCount(3, $cleared);
        self::assertNull($store->taskFinish($third->getId(), 2));
    }

    public function testStoreExpiresAssignedTasks(): void
    {
        $store = new TaskStore();
        $store->setTimeout(1);
        $task = new Task('strlen', []);
        $store->taskAssign($task->getId(), 1, $task, 2);

        self::assertSame([], $store->taskExpire(microtime(true)));
        $expired = $store->taskExpire(microtime(true) + 2);
        self::assertArrayHasKey($task->getId(), $expired);
        self::assertSame(1, $expired[$task->getId()]['worker']);
    }

    public function testStoreSerializeRestoresQueueAndRequeuesInFlightTasks(): void
    {
        $store = new TaskStore();
        $pending = new Task('strlen', ['a']);
        $running = new Task('strlen', ['b']);

        $store->publish($pending, 5);
        $store->publish($running, 6);
        $popped = $store->pop();
        $store->taskAssign($popped['task']->getId(), 9, $popped['task'], 6);

        /** @var TaskStore $copy */
        $copy = unserialize(serialize($store), ['allowed_classes' => true]);

        $ids = [];
        while (! $copy->isEmpty()) {
            $task = $copy->pop()['task'];
            $ids[] = $task instanceof Task ? $task->getId() : (string) $task['id'];
        }

        self::assertContains($pending->getId(), $ids);
        self::assertContains($running->getId(), $ids);
    }

    public function testStoreSupportsRawPayloadWithoutDeserialization(): void
    {
        $store = new TaskStore();
        $payload = ['id' => 'raw-task', 'handler' => 'strlen', 'args' => [], 'priority' => 5];

        $store->publishRaw($payload);
        $data = $store->pop();

        self::assertSame($payload, $data['task']);
        self::assertNull($data['id']);
    }

    public function testRestoreDropsPublisherConnectionIds(): void
    {
        $store = new TaskStore();
        $store->publish(new Task('strlen', []), 5);

        /** @var TaskStore $copy */
        $copy = unserialize(serialize($store), ['allowed_classes' => true]);
        $data = $copy->pop();

        self::assertNull($data['id']);
    }

    public function testRequeuePreservesAttemptsWithoutPublishingMetric(): void
    {
        $store = new TaskStore();
        $task = new Task('strlen', []);

        self::assertTrue($store->requeue($task, null, 3));
        self::assertSame(3, $store->pop()['attempts']);
        self::assertSame(0, $store->stats()['metrics']['published']);
    }

    public function testSetInfoUnknownWorkerReturnsFalse(): void
    {
        $store = new TaskStore();

        self::assertFalse($store->setInfo(999, 'status', WorkerStatus::IDLE));
        self::assertNull($store->getInfo(999));
    }

    public function testStoreRejectsWhenQueueIsFull(): void
    {
        $store = new TaskStore();
        $store->configure(['max_queue' => 1]);

        self::assertTrue($store->publish(new Task('strlen', [])));
        self::assertFalse($store->publish(new Task('strlen', [])));
        self::assertSame(1, $store->stats()['metrics']['rejected']);
    }

    public function testStoreRetriesUntilDeadLetter(): void
    {
        $store = new TaskStore();
        $store->configure(['max_retries' => 2]);
        $task = new Task('strlen', []);

        $store->publish($task);
        $data = $store->pop();
        $store->taskAssign($data['task']->getId(), 1, $data['task'], 2, $data['attempts']);

        $record = $store->taskFinish($task->getId(), 1);
        self::assertNotNull($record);
        self::assertTrue($store->taskRetry($record, 'worker disconnected'));

        $data = $store->pop();
        self::assertSame(2, $data['attempts']);
        $store->taskAssign($data['task']->getId(), 1, $data['task'], 2, $data['attempts']);
        $record = $store->taskFinish($task->getId(), 1);
        self::assertNotNull($record);
        self::assertTrue($store->taskRetry($record, 'worker disconnected'));

        $data = $store->pop();
        self::assertSame(3, $data['attempts']);
        $store->taskAssign($data['task']->getId(), 1, $data['task'], 2, $data['attempts']);
        $record = $store->taskFinish($task->getId(), 1);
        self::assertNotNull($record);
        self::assertFalse($store->taskRetry($record, 'worker disconnected'));
        self::assertArrayHasKey($task->getId(), $store->failed());
        self::assertSame(2, $store->stats()['metrics']['retried']);
    }

    public function testStoreDelaysRetriesUntilPromoted(): void
    {
        $store = new TaskStore();
        $store->configure(['max_retries' => 1, 'retry_delay' => 10]);
        $task = new Task('strlen', []);

        $store->publish($task);
        $data = $store->pop();
        $store->taskAssign($task->getId(), 1, $data['task'], 2, $data['attempts']);
        $record = $store->taskFinish($task->getId(), 1);
        self::assertNotNull($record);
        self::assertTrue($store->taskRetry($record, 'disconnected'));

        self::assertTrue($store->isEmpty());
        $store->promoteRetries(microtime(true));
        self::assertTrue($store->isEmpty());
        $store->promoteRetries(microtime(true) + 11);
        self::assertFalse($store->isEmpty());
        self::assertSame(2, $store->pop()['attempts']);
    }

    public function testStoreTracksSlotsAndInflight(): void
    {
        $store = new TaskStore();
        $store->subscribe(1, 'worker', 3);

        self::assertSame(3, $store->getInfo(1, 'slots'));
        self::assertSame(0, $store->getInfo(1, 'inflight'));
        self::assertSame(WorkerStatus::IDLE, $store->getInfo(1, 'status'));
    }

    public function testStoreStatsReflectMetrics(): void
    {
        $store = new TaskStore();
        $store->publish(new Task('strlen', []));
        $store->markCompleted(true);
        $store->markCompleted(false);

        $stats = $store->stats();
        self::assertSame(1, $stats['queued']);
        self::assertSame(1, $stats['metrics']['completed']);
        self::assertSame(1, $stats['metrics']['failed']);
        self::assertSame(1, $stats['metrics']['published']);
    }

    public function testCollectBatchRespectsLimitAndAttempts(): void
    {
        $store = new TaskStore();
        for ($i = 0; $i < 5; ++$i) {
            $store->publish(new Task('strlen', []));
        }

        $method = new ReflectionMethod(TaskCommand::class, 'collectBatch');
        $method->setAccessible(true);
        /** @var array<int, array{id: string, attempts: int}> $batch */
        $batch = $method->invoke(null, $store, 3);

        self::assertCount(3, $batch);
        self::assertSame(2, $store->count());
        self::assertSame(1, $batch[0]['attempts']);
    }

    public function testStoreSubscribeMarksWorkerIdle(): void
    {
        $store = new TaskStore();
        $store->subscribe(11, 'worker-a');

        self::assertSame(WorkerStatus::IDLE, $store->getInfo(11, 'status'));
        self::assertSame('worker-a', $store->getInfo(11, 'name'));
        self::assertNull($store->getInfo(99));
    }

    public function testSyncWaitRejectsOutsideCoroutine(): void
    {
        $context = $this->createMock(ContextInterface::class);
        $context->method('inCoroutine')->willReturn(false);
        $factory = $this->createMock(ChannelFactoryInterface::class);

        $wait = new SyncWait($context, $factory, 1.0);
        $this->expectException(TaskException::class);
        $wait->wait('missing');
    }

    public function testSyncWaitReturnsResult(): void
    {
        $channel = $this->createMock(ChannelInterface::class);
        $channel->method('pop')->willReturn(['result' => 42]);

        $context = $this->createMock(ContextInterface::class);
        $context->method('inCoroutine')->willReturn(true);
        $factory = $this->createMock(ChannelFactoryInterface::class);
        $factory->method('make')->willReturn($channel);

        $wait = new SyncWait($context, $factory, 1.0);
        $wait->add('task-1');

        self::assertSame(42, $wait->wait('task-1'));
    }

    public function testSyncWaitThrowsOnTimeout(): void
    {
        $channel = $this->createMock(ChannelInterface::class);
        $channel->method('pop')->willReturn(false);

        $context = $this->createMock(ContextInterface::class);
        $context->method('inCoroutine')->willReturn(true);
        $factory = $this->createMock(ChannelFactoryInterface::class);
        $factory->method('make')->willReturn($channel);

        $wait = new SyncWait($context, $factory, 0.1);
        $wait->add('task-2');

        $this->expectException(TaskTimeoutException::class);
        $wait->wait('task-2');
    }

    public static function handle(int $a, int $b): int
    {
        return $a + $b;
    }
}
