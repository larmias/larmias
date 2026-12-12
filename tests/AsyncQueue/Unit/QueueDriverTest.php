<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Unit;

use Larmias\AsyncQueue\Events\AfterHandle;
use Larmias\AsyncQueue\Events\BeforeHandle;
use Larmias\AsyncQueue\Events\FailedHandle;
use Larmias\AsyncQueue\Events\RetryHandle;
use Larmias\AsyncQueue\Message\Message;
use LarmiasTest\AsyncQueue\Stub\FailingJobHandler;
use LarmiasTest\AsyncQueue\Stub\MemoryQueueDriver;
use LarmiasTest\AsyncQueue\Stub\NotAJobHandler;
use LarmiasTest\AsyncQueue\Stub\RecordingEventDispatcher;
use LarmiasTest\AsyncQueue\Stub\RecordingJobHandler;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class QueueDriverTest extends UnitTestCase
{
    protected function setUp(): void
    {
        RecordingJobHandler::reset();
    }

    public function testGetConfig(): void
    {
        $driver = $this->makeDriver();

        $this->assertSame('default', $driver->getConfig('name'));
        $this->assertSame('test:', $driver->getConfig('prefix'));
        $this->assertSame('fallback', $driver->getConfig('not_exists', 'fallback'));
        $this->assertSame('default', $driver->getConfig('name', 'fallback'));
    }

    public function testHandleSuccessDispatchesEvents(): void
    {
        $dispatcher = new RecordingEventDispatcher();
        $driver = $this->makeDriver($dispatcher);
        $message = new Message(RecordingJobHandler::class, ['id' => 1], 'message-1', 1, 3);
        $driver->messages[] = $message;

        $driver->handle();

        $this->assertSame([['id' => 1]], RecordingJobHandler::$handled);
        $this->assertSame([$message], $driver->acked);
        $this->assertSame([], $driver->failed);
        $this->assertTrue($dispatcher->has(BeforeHandle::class));
        $this->assertTrue($dispatcher->has(AfterHandle::class));
        $this->assertFalse($dispatcher->has(FailedHandle::class));
        $this->assertFalse($dispatcher->has(RetryHandle::class));
    }

    public function testHandleFailureWhenAttemptsReached(): void
    {
        $dispatcher = new RecordingEventDispatcher();
        $driver = $this->makeDriver($dispatcher);
        $message = new Message(FailingJobHandler::class, [], 'message-2', 1, 1);
        $driver->messages[] = $message;

        $driver->handle();

        $this->assertSame([$message], $driver->failed);
        $this->assertSame([], $driver->messages);
        $this->assertTrue($dispatcher->has(FailedHandle::class));
        $this->assertFalse($dispatcher->has(RetryHandle::class));
    }

    public function testHandleFailureRetriesBeforeMaxAttempts(): void
    {
        $dispatcher = new RecordingEventDispatcher();
        $driver = $this->makeDriver($dispatcher);
        $message = new Message(FailingJobHandler::class, [], 'message-3', 1, 3);
        $driver->messages[] = $message;

        $driver->handle();

        $this->assertSame([], $driver->failed);
        $this->assertCount(1, $driver->messages);
        $this->assertSame(2, $driver->messages[0]->getAttempts());
        $this->assertSame([$message], $driver->acked);
        $this->assertTrue($dispatcher->has(RetryHandle::class));
        $this->assertFalse($dispatcher->has(FailedHandle::class));
    }

    public function testHandleInvalidHandlerIsTreatedAsFailure(): void
    {
        $dispatcher = new RecordingEventDispatcher();
        $driver = $this->makeDriver($dispatcher);
        $message = new Message(NotAJobHandler::class, [], 'message-4', 1, 1);
        $driver->messages[] = $message;

        $driver->handle();

        $this->assertSame([$message], $driver->failed);
        $this->assertTrue($dispatcher->has(FailedHandle::class));
    }

    public function testHandleEmptyQueueDoesNothing(): void
    {
        $dispatcher = new RecordingEventDispatcher();
        $driver = $this->makeDriver($dispatcher);

        $driver->handle();

        $this->assertSame([], $dispatcher->events);
        $this->assertSame([], $driver->failed);
    }

    protected function makeDriver(?RecordingEventDispatcher $dispatcher = null): MemoryQueueDriver
    {
        return new MemoryQueueDriver(
            $this->container(),
            $this->context(),
            $dispatcher ?? new RecordingEventDispatcher(),
            null,
            []
        );
    }
}
