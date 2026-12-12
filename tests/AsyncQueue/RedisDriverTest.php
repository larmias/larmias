<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue;

use Larmias\AsyncQueue\Exceptions\QueueException;
use LarmiasTest\AsyncQueue\Stub\ExampleJobHandler;
use LarmiasTest\AsyncQueue\Stub\ExampleTimeoutJobHandler;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class RedisDriverTest extends TestCase
{
    public function testPush(): void
    {
        $id = session_create_id();
        $queue = $this->queue;
        $this->assertNotEmpty($queue->push(ExampleJobHandler::class, ['id' => $id])->getMessageId());
    }

    public function testTimeoutPush(): void
    {
        $id = session_create_id();
        $queue = $this->queue;
        $this->assertNotEmpty($queue->push(ExampleTimeoutJobHandler::class, ['id' => $id])->getMessageId());
    }

    public function testDelay(): void
    {
        $id = session_create_id();
        $queue = $this->queue;
        $this->assertNotEmpty($queue->push(ExampleJobHandler::class, ['id' => $id], 3)->getMessageId());
    }

    public function testPop(): void
    {
        $this->queue->push(ExampleTimeoutJobHandler::class);
        $driver = $this->queue->driver();
        $this->assertNotNull($driver->pop());
    }

    public function testConsumerRecoversInterruptedBlockingPop(): void
    {
        $job = $this->queue->push(ExampleJobHandler::class);
        $payload = $this->redis->brPoplPush($this->key . ':waiting', $this->key . ':processing', 1);
        self::assertIsString($payload);

        $driver = $this->queue->driver();
        self::assertSame(1, $driver->info()->getWaiting());
        $recovered = $driver->pop(1);
        self::assertSame($job->getMessageId(), $recovered->getMessageId());
        self::assertSame(1, $this->redis->zCard($this->key . ':reserved'));
        self::assertTrue($driver->ack($recovered));
        self::assertSame(0, $driver->info()->getWaiting());
    }

    public function testWaitPop(): void
    {
        $this->queue->push(ExampleTimeoutJobHandler::class);
        $driver = $this->queue->driver();
        $this->assertNotNull($driver->pop(3));
    }

    public function testAck(): void
    {
        $this->queue->push(ExampleTimeoutJobHandler::class);
        $driver = $this->queue->driver();
        $this->assertTrue($driver->ack($driver->pop()));
    }

    public function testFail(): void
    {
        $this->queue->push(ExampleTimeoutJobHandler::class);
        $driver = $this->queue->driver();
        $this->assertTrue($driver->fail($driver->pop()));
    }

    public function testStatus(): void
    {
        $driver = $this->queue->driver();
        $this->assertSame(0, $driver->info()->getWaiting());
    }

    public function testRestoreFail(): void
    {
        $driver = $this->queue->driver();
        $this->queue->push(ExampleJobHandler::class);
        $this->assertTrue($driver->fail($driver->pop(1)));
        $this->assertSame(1, $driver->reloadFailMessage());
        $this->assertSame(1, $driver->info()->getWaiting());
    }

    public function testFlush(): void
    {
        $driver = $this->queue->driver();
        $this->queue->push(ExampleJobHandler::class);
        $this->assertTrue($driver->fail($driver->pop(1)));
        $this->assertTrue($driver->flush());
        $this->assertSame(0, $driver->info()->getFailed());
    }

    public function testFailedWritePreservesReservedMessage(): void
    {
        $driver = $this->queue->driver();
        $this->queue->push(ExampleJobHandler::class);
        $message = $driver->pop(1);
        $this->redis->set($this->key . ':failed', 'wrong-type');
        self::assertFalse($driver->fail($message));
        self::assertSame(1, $this->redis->zCard($this->key . ':reserved'));
        $this->redis->del($this->key . ':failed');
        self::assertTrue($driver->fail($message));
        self::assertFalse($driver->fail($message));
        self::assertSame(1, $driver->info()->getFailed());
    }

    public function testRetryAndExpiredMovePreserveTheSourceOnWriteFailure(): void
    {
        $driver = $this->queue->driver();
        $this->queue->push(ExampleJobHandler::class);
        $message = $driver->pop(1);
        $this->redis->set($this->key . ':delayed', 'wrong-type');
        self::assertNull($driver->retry($message, 1));
        self::assertSame(1, $this->redis->zCard($this->key . ':reserved'));
        $this->redis->del($this->key . ':delayed');
        self::assertNotNull($driver->retry($message, 1));
        self::assertNull($driver->retry($message, 1));

        $payload = $this->redis->zRange($this->key . ':delayed', 0, 0)[0];
        $this->redis->zAdd($this->key . ':delayed', time() - 1, $payload);
        $this->redis->set($this->key . ':waiting', 'wrong-type');
        try {
            $driver->pop(1);
            self::fail('Expected the move to report its failed write.');
        } catch (QueueException) {
            self::assertSame(1, $this->redis->zCard($this->key . ':delayed'));
        }
        $this->redis->del($this->key . ':waiting');
        self::assertSame(2, $driver->pop(1)->getAttempts());
    }

    public function testMixed(): void
    {
        $queue = $this->queue;
        $driver = $queue->driver();
        $id = session_create_id();
        $this->assertNotEmpty($queue->push(ExampleJobHandler::class, ['id' => $id]));
        $message = $driver->pop();
        $this->assertSame($id, $message->getData()['id']);
        $this->assertTrue($driver->ack($message));
    }
}
