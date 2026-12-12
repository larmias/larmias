<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue;

use Larmias\AsyncQueue\Message\Message;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class RedisStreamDriverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (version_compare($this->redis->info('server')['redis_version'], '5.0', '<')) {
            self::markTestSkipped('Redis Streams requires Redis 5 or later.');
        }
    }

    public function testLagAndReloadThroughConsumerGroup(): void
    {
        $driver = $this->queue->driver('redisStream');
        $driver->push(new Message('Handler'));
        $driver->push(new Message('Handler'));
        self::assertSame(2, $driver->info()->getWaiting());
        $first = $driver->pop(0.1);
        self::assertSame(1, $driver->info()->getWaiting());
        self::assertSame(1, $driver->info()->toArray()['processing']);
        self::assertTrue($driver->fail($first));
        self::assertSame(1, $driver->info()->getFailed());
        self::assertSame(1, $driver->reloadFailMessage());
        self::assertSame(0, $driver->reloadFailMessage());
        self::assertSame(2, $driver->info()->getWaiting());

        $message = $driver->pop(0.1);
        $next = $driver->retry($message);
        self::assertNotNull($next);
        self::assertNotSame($message->getMessageId(), $next->getMessageId());
        self::assertSame(2, $next->getAttempts());
        self::assertNull($driver->retry($message));
    }

    public function testDelayedEntryIsDeliveredOnceWithoutGrowingTheStream(): void
    {
        $driver = $this->queue->driver('redisStream');
        $message = $driver->push(new Message('Handler'), 60);
        $ready = $driver->push(new Message('Immediate'));
        self::assertNull($driver->pop());
        self::assertSame($ready->getMessageId(), $driver->pop()->getMessageId());
        for ($i = 0; $i < 5; ++$i) {
            self::assertNull($driver->pop());
        }
        self::assertSame(2, $this->redis->xLen($this->key));
        self::assertSame(1, $driver->info()->getDelayed());
        $this->redis->zAdd($this->key . ':stream-delay:streamGroup', microtime(true) - 1, $message->getMessageId());
        $delivered = $driver->pop();
        self::assertSame($message->getMessageId(), $delivered->getMessageId());
        self::assertNull($driver->pop());
        self::assertTrue($driver->ack($delivered));
        self::assertSame(0, $driver->info()->getDelayed());
    }

    public function testInterruptedReadAndBlockingDeliveryAtDeadline(): void
    {
        $driver = $this->queue->driver('redisStream');
        $job = $driver->push(new Message('Handler'), 1);
        $this->redis->xGroup('CREATE', $this->key, 'streamGroup', '0');
        $this->redis->xReadGroup('streamGroup', '__larmias_staging__', [$this->key => '>'], 1);
        self::assertNull($driver->pop());
        self::assertSame(1, $driver->info()->getDelayed());
        $delivered = $driver->pop(2);
        self::assertSame($job->getMessageId(), $delivered->getMessageId());
        self::assertTrue($driver->ack($delivered));
        self::assertNull($driver->pop());
    }

    public function testXaddFailureKeepsOriginalInFailedPel(): void
    {
        $driver = $this->queue->driver('redisStream');
        // The largest legal ID leaves no ID available for the next XADD *.
        $driver->push(new Message('Handler', messageId: '18446744073709551615-18446744073709551615'));
        self::assertTrue($driver->fail($driver->pop(0.1)));
        self::assertSame(0, $driver->reloadFailMessage());
        self::assertSame(1, $driver->info()->getFailed());
    }
}
