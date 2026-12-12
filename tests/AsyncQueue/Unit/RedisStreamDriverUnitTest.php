<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Unit;

use Larmias\AsyncQueue\Exceptions\QueueException;
use Larmias\AsyncQueue\Message\Message;
use LarmiasTest\AsyncQueue\Stub\FakeStreamRedis;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class RedisStreamDriverUnitTest extends UnitTestCase
{
    public function testPushStoresMessageAndDelay(): void
    {
        $redis = new FakeStreamRedis();
        $driver = $this->makeStream($redis);

        $message = $driver->push($this->makeMessage(), 5);

        $this->assertSame('1-0', $message->getMessageId());
        $this->assertSame(1, $message->getAttempts());
        $calls = $redis->calls('xAdd');
        $this->assertCount(1, $calls);
        $this->assertSame('queues:default', $calls[0]['args'][0]);
        $this->assertSame('*', $calls[0]['args'][1]);
        $this->assertSame(5, $calls[0]['args'][2]['delay']);
        $this->assertArrayHasKey('message', $calls[0]['args'][2]);
        $this->assertArrayHasKey('timestamp', $calls[0]['args'][2]);
    }

    public function testDelayedReadWaitsAtMostUntilTheNextDueEntry(): void
    {
        $redis = new FakeStreamRedis();
        $redis->willReturn('eval', ['idle', (string) (microtime(true) + 0.5)], [
            'message', '1-0', serialize($this->makeMessage()),
        ]);
        $driver = $this->makeStream($redis);
        self::assertSame('1-0', $driver->pop(10)->getMessageId());
        $wait = $redis->calls('xReadGroup')[0]['args'][4];
        self::assertGreaterThan(0, $wait);
        self::assertLessThanOrEqual(501, $wait);
    }

    public function testSchedulingFailureIsReported(): void
    {
        $redis = new FakeStreamRedis();
        $redis->willReturn('eval', false);
        $this->expectException(QueueException::class);
        $this->makeStream($redis)->pop();
    }

    public function testMalformedPendingMessageIsAcknowledged(): void
    {
        $redis = new FakeStreamRedis();
        $redis->willReturn('eval', ['message', '1-0', serialize('invalid')]);
        self::assertNull($this->makeStream($redis)->pop());
        self::assertCount(1, $redis->calls('xAck'));
    }

    public function testFailTransfersOwnership(): void
    {
        $redis = new FakeStreamRedis();
        $redis->willReturn('xClaim', ['1-0']);
        $driver = $this->makeStream($redis);
        $message = (new Message('Handler'))->setMessageId('1-0');

        $this->assertTrue($driver->fail($message));
        $calls = $redis->calls('xClaim');
        $this->assertCount(1, $calls);
        $options = $calls[0]['args'][5];
        $this->assertSame(0, $options['IDLE']);
        $this->assertTrue($options['JUSTID']);
        $this->assertArrayNotHasKey('FORCE', $options);
    }

    public function testFailReturnsFalseWhenNothingClaimed(): void
    {
        $redis = new FakeStreamRedis();
        $redis->willReturn('xClaim', []);
        $driver = $this->makeStream($redis);

        $this->assertFalse($driver->fail((new Message('Handler'))->setMessageId('1-0')));
    }

    public function testAck(): void
    {
        $redis = new FakeStreamRedis();
        $redis->willReturn('xAck', 1, 0);
        $driver = $this->makeStream($redis);
        $message = (new Message('Handler'))->setMessageId('1-0');

        $this->assertTrue($driver->ack($message));
        $this->assertFalse($driver->ack($message));
    }

    public function testDeleteAlsoClearsPending(): void
    {
        $redis = new FakeStreamRedis();
        $redis->willReturn('xDel', 1);
        $redis->willReturn('xAck', 1);
        $driver = $this->makeStream($redis);

        $this->assertTrue($driver->delete((new Message('Handler'))->setMessageId('1-0')));
        $this->assertCount(1, $redis->calls('xAck'));
    }

    public function testReloadFailMessage(): void
    {
        $redis = new FakeStreamRedis();
        $redis->willReturn('xReadGroup', [
            'queues:default' => [
                '1-0' => [
                    'message' => serialize($this->makeMessage()),
                    'delay' => 0,
                    'timestamp' => microtime(true),
                ],
            ],
        ], null);
        $driver = $this->makeStream($redis);

        $this->assertSame(1, $driver->reloadFailMessage());
        $args = $redis->calls('eval')[0]['args'][1];
        $this->assertSame(['queues:default', 'streamGroup', '1-0', 'streamFailConsumer'], array_slice($args, 0, 4));
    }

    public function testReloadFailMessageSkipsDeletedEntries(): void
    {
        $redis = new FakeStreamRedis();
        $redis->willReturn('xReadGroup', [
            'queues:default' => ['1-0' => []],
        ], null);
        $driver = $this->makeStream($redis);

        $redis->willReturn('eval', 0);
        $this->assertSame(0, $driver->reloadFailMessage());
        $this->assertCount(6, $redis->calls('eval')[0]['args'][1]);
    }

    public function testReloadFailMessageKeepsPendingWhenRequeueFails(): void
    {
        $redis = new FakeStreamRedis();
        $redis->willReturn('xReadGroup', [
            'queues:default' => ['1-0' => [
                'message' => serialize($this->makeMessage()),
                'delay' => 0,
                'timestamp' => microtime(true),
            ]],
        ]);
        $redis->willReturn('eval', false);
        $driver = $this->makeStream($redis);

        $this->assertSame(0, $driver->reloadFailMessage());
        $this->assertCount(0, $redis->calls('xAck'));
    }

    public function testInfo(): void
    {
        $redis = new FakeStreamRedis();
        $redis->willReturn('exists', 1);
        $redis->willReturn('xLen', 14);
        $redis->willReturn('xInfo', [['name' => 'streamGroup', 'lag' => 9]]);
        $redis->willReturn('xPending', [5, '1-0', '5-0', [['streamFailConsumer', 2], ['streamConsumer', 3]]]);

        $info = $this->makeStream($redis)->info();
        $this->assertSame(9, $info->getWaiting());
        $this->assertSame(3, $info->toArray()['processing']);
        $this->assertSame(2, $info->getFailed());
        $this->assertSame(0, $info->getTimeout());
        $this->assertSame(0, $info->getDelayed());
    }

    public function testFlushOnlyClearsFailedPel(): void
    {
        $redis = new FakeStreamRedis();
        $redis->willReturn('xReadGroup', [
            'queues:default' => [
                '1-0' => ['message' => serialize($this->makeMessage()), 'delay' => 0, 'timestamp' => microtime(true)],
            ],
        ], null);
        $driver = $this->makeStream($redis);

        $this->assertTrue($driver->flush());
        $this->assertCount(0, $redis->calls('del'));
        $ackCalls = $redis->calls('xAck');
        $this->assertCount(1, $ackCalls);
        $this->assertSame(['1-0'], $ackCalls[0]['args'][2]);
        $delCalls = $redis->calls('xDel');
        $this->assertCount(1, $delCalls);
        $this->assertSame(['1-0'], $delCalls[0]['args'][1]);
    }

    public function testFlushReturnsFalseWhenNothingFailed(): void
    {
        $redis = new FakeStreamRedis();
        $redis->willReturn('xReadGroup', null);
        $driver = $this->makeStream($redis);

        $this->assertFalse($driver->flush());
        $this->assertCount(0, $redis->calls('del'));
    }

    public function testFlushUnsupportedTypeThrows(): void
    {
        $driver = $this->makeStream(new FakeStreamRedis());

        $this->expectException(QueueException::class);
        $driver->flush(null, 'waiting');
    }

    protected function makeMessage(array $data = ['id' => 1]): Message
    {
        return new Message('Handler', $data);
    }
}
