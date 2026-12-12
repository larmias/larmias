<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Unit;

use Larmias\AsyncQueue\Exceptions\QueueException;
use Larmias\AsyncQueue\Queue;
use Larmias\Config\Config;
use LarmiasTest\AsyncQueue\Stub\NotAJobHandler;
use LarmiasTest\AsyncQueue\Stub\RecordingJobHandler;
use LarmiasTest\AsyncQueue\Stub\StubQueueDriver;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class QueueTest extends UnitTestCase
{
    public function testPushDelegatesToDriver(): void
    {
        $driver = new StubQueueDriver();
        $queue = $this->makeQueue($driver);

        $message = $queue->push(RecordingJobHandler::class, ['id' => 1], 5, 'emails', 3);

        $this->assertCount(1, $driver->pushed);
        $this->assertSame(5, $driver->pushed[0]['delay']);
        $this->assertSame('emails', $message->getQueue());
        $this->assertSame(3, $message->getMaxAttempts());
        $this->assertSame(['id' => 1], $message->getData());
        $this->assertSame(RecordingJobHandler::class, $message->getHandler());
    }

    public function testDriverIsCachedByConfiguredName(): void
    {
        $queue = new Queue($this->container(), new Config(['async_queue' => ['queues' => [
            'first' => ['driver' => StubQueueDriver::class],
            'second' => ['driver' => StubQueueDriver::class],
        ]]]));
        $first = $queue->driver('first');
        $this->assertSame($first, $queue->driver('first'));
        $this->assertNotSame($first, $queue->driver('second'));
    }

    public function testPushWithoutChannelUsesDefault(): void
    {
        $driver = new StubQueueDriver();
        $queue = $this->makeQueue($driver);

        $message = $queue->push(RecordingJobHandler::class);

        $this->assertNull($message->getQueue());
        $this->assertSame(0, $message->getMaxAttempts());
    }

    public function testDriverThrowsWhenNotConfigured(): void
    {
        $container = $this->container();
        $config = new Config([
            'async_queue' => [
                'default' => 'missing',
                'queues' => [],
            ],
        ]);

        $queue = new Queue($container, $config);

        $this->expectException(QueueException::class);
        $this->expectExceptionMessage('Queue [missing] is not configured.');
        $queue->driver();
    }

    public function testDriverMustImplementInterface(): void
    {
        $container = $this->container();
        $container->bind(NotAJobHandler::class, new NotAJobHandler());
        $config = new Config([
            'async_queue' => [
                'default' => 'bad',
                'queues' => [
                    'bad' => ['driver' => NotAJobHandler::class],
                ],
            ],
        ]);
        $queue = new Queue($container, $config);

        $this->expectException(QueueException::class);
        $this->expectExceptionMessage('must implement');
        $queue->driver();
    }

    public function testGetConfig(): void
    {
        $queue = $this->makeQueue();

        $this->assertSame('redis', $queue->getConfig('default'));
        $this->assertSame('fallback', $queue->getConfig('not_exists', 'fallback'));
        $this->assertIsArray($queue->getConfig());
    }

    protected function makeQueue(?StubQueueDriver $driver = null): Queue
    {
        $driver ??= new StubQueueDriver();
        $container = $this->container();
        $container->bind(StubQueueDriver::class, static fn () => $driver);

        $config = new Config([
            'async_queue' => [
                'default' => 'redis',
                'queues' => [
                    'redis' => [
                        'driver' => StubQueueDriver::class,
                        'name' => 'default',
                    ],
                ],
            ],
        ]);

        return new Queue($container, $config);
    }
}
