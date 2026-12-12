<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Unit;

use Larmias\AsyncQueue\Exceptions\QueueException;
use Larmias\AsyncQueue\Message\Message;
use LarmiasTest\AsyncQueue\Stub\FakeRedis;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class RedisDriverUnitTest extends UnitTestCase
{
    public function testPushToWaitingList(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis);

        $message = $driver->push(new Message('Handler', ['id' => 1]));

        $this->assertNotEmpty($message->getMessageId());
        $this->assertSame(1, $message->getAttempts());
        $this->assertCount(1, $redis->lists['queues:default:waiting']);
    }

    public function testPushWithDelayGoesToDelayedSet(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis);

        $driver->push(new Message('Handler'), 10);

        $this->assertArrayNotHasKey('queues:default:waiting', $redis->lists);
        $this->assertCount(1, $redis->zsets['queues:default:delayed']);
    }

    public function testPushToNamedChannel(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis);

        $driver->push(new Message('Handler', [], '', 0, 0, 'emails'));

        $this->assertCount(1, $redis->lists['queues:emails:waiting']);
    }

    public function testPopReturnsMessage(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis);
        $message = $driver->push(new Message('Handler', ['id' => 1]));

        $popped = $driver->pop(0.1);

        $this->assertNotNull($popped);
        $this->assertSame($message->getMessageId(), $popped->getMessageId());
        $this->assertSame(['id' => 1], $popped->getData());
        $this->assertNull($redis->lastBrPopTimeout);
    }

    public function testPopTimeoutIsRoundedUp(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis);

        $driver->pop(0.2);
        $this->assertSame(1, $redis->lastBrPopTimeout);

        $driver->pop(0);
        $this->assertSame(0, $redis->lastBrPopTimeout);
    }

    public function testPopMovesExpiredDelayedMessage(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis);
        $message = $driver->push(new Message('Handler', ['id' => 2]), 10);
        // 手动把延迟时间改成已过期
        $member = array_key_first($redis->zsets['queues:default:delayed']);
        $redis->zsets['queues:default:delayed'][$member] = time() - 1;

        $popped = $driver->pop(0.1);

        $this->assertNotNull($popped);
        $this->assertSame($message->getMessageId(), $popped->getMessageId());
        $this->assertSame([], $redis->zsets['queues:default:delayed']);
    }

    public function testAckWorksWithoutHandleTimeout(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis, ['handle_timeout' => 0]);
        $driver->push(new Message('Handler'));
        $message = $driver->pop(0.1);

        $this->assertTrue($driver->ack($message));
    }

    public function testAckRemovesReservedMessage(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis, ['handle_timeout' => 10]);
        $driver->push(new Message('Handler'));
        $message = $driver->pop(0.1);

        $this->assertCount(1, $redis->zsets['queues:default:reserved']);
        $this->assertTrue($driver->ack($message));
        $this->assertCount(0, $redis->zsets['queues:default:reserved']);
    }

    public function testAckRemovesMessageMovedToTimeout(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis, ['handle_timeout' => 10]);
        $driver->push(new Message('Handler'));
        $message = $driver->pop(0.1);

        // 处理超时后 reserved 中的消息会被 move() 搬到 timeout 列表
        $member = array_key_first($redis->zsets['queues:default:reserved']);
        $redis->zsets['queues:default:reserved'][$member] = time() - 1;
        $driver->pop(0.1);
        $this->assertCount(1, $redis->lists['queues:default:timeout']);

        $this->assertTrue($driver->ack($message));
        $this->assertSame(0, $driver->info()->getTimeout());
    }

    public function testFailMovesTimedOutMessageToFailedList(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis, ['handle_timeout' => 10]);
        $driver->push(new Message('Handler'));
        $message = $driver->pop(0.1);

        $member = array_key_first($redis->zsets['queues:default:reserved']);
        $redis->zsets['queues:default:reserved'][$member] = time() - 1;
        $driver->pop(0.1);

        $this->assertTrue($driver->fail($message));
        $this->assertCount(1, $redis->lists['queues:default:failed']);
        $this->assertSame(0, $driver->info()->getTimeout());
    }

    public function testFailIgnoresMessageThatWasNeverConsumed(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis, ['handle_timeout' => 10]);

        $this->assertFalse($driver->fail(new Message('Handler')));
        $this->assertArrayNotHasKey('queues:default:failed', $redis->lists);
    }

    public function testDeleteRemovesWaitingMessageWithoutHandleTimeout(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis, ['handle_timeout' => 0]);
        $message = $driver->push(new Message('Handler'));

        $this->assertTrue($driver->delete($message));
        $this->assertSame(0, $driver->info()->getWaiting());
    }

    public function testDeleteReturnsFalseWhenMessageIsNotQueued(): void
    {
        $message = new Message('Handler');

        $this->assertFalse($this->makeRedis(new FakeRedis(), ['handle_timeout' => 10])->delete($message));
        $this->assertFalse($this->makeRedis(new FakeRedis(), ['handle_timeout' => 0])->delete($message));
    }

    public function testPopMovesCorruptPayloadToFailedList(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis);
        $payload = serialize('not-an-array');
        $redis->lists['queues:default:waiting'] = [$payload];

        $this->assertNull($driver->pop(0.1));
        $this->assertSame([$payload], $redis->lists['queues:default:failed']);
        $this->assertSame(0, $redis->zCard('queues:default:reserved'));
    }

    public function testFailMovesMessageToFailedList(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis, ['handle_timeout' => 10]);
        $driver->push(new Message('Handler'));
        $message = $driver->pop(0.1);

        $this->assertTrue($driver->fail($message));
        $this->assertCount(1, $redis->lists['queues:default:failed']);
        $this->assertCount(0, $redis->zsets['queues:default:reserved']);
    }

    public function testRetryPushesNewMessage(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis, ['handle_timeout' => 10]);
        $message = $driver->push(new Message('Handler', ['id' => 1]));
        $popped = $driver->pop(0.1);

        $retried = $driver->retry($popped);

        $this->assertNotNull($retried);
        $this->assertNotSame($message->getMessageId(), $retried->getMessageId());
        $this->assertSame(2, $retried->getAttempts());
        $this->assertCount(1, $redis->lists['queues:default:waiting']);
        $this->assertCount(0, $redis->zsets['queues:default:reserved']);
    }

    public function testInfo(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis);
        $driver->push(new Message('Handler'));
        $driver->push(new Message('Handler'));
        $driver->push(new Message('Handler'), 10);
        $message = $driver->pop(0.1);
        $driver->fail($message);

        $info = $driver->info();

        $this->assertSame(1, $info->getWaiting());
        $this->assertSame(1, $info->getDelayed());
        $this->assertSame(1, $info->getFailed());
        $this->assertSame(0, $info->getTimeout());
    }

    public function testFlushFailedMessages(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis);
        $driver->push(new Message('Handler'));
        $driver->fail($driver->pop(0.1));

        $this->assertTrue($driver->flush());
        $this->assertSame(0, $driver->info()->getFailed());
    }

    public function testFlushInvalidTypeThrows(): void
    {
        $driver = $this->makeRedis(new FakeRedis());

        $this->expectException(QueueException::class);
        $driver->flush(null, 'invalid');
    }

    public function testReloadFailMessage(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis);
        $driver->push(new Message('Handler'));
        $driver->fail($driver->pop(0.1));

        $this->assertSame(1, $driver->reloadFailMessage());
        $this->assertSame(1, $driver->info()->getWaiting());
        $this->assertSame(0, $driver->info()->getFailed());
    }

    public function testReloadTimeoutMessage(): void
    {
        $redis = new FakeRedis();
        $driver = $this->makeRedis($redis, ['handle_timeout' => 10]);
        $driver->push(new Message('Handler'));
        $driver->pop(0.1);

        $member = array_key_first($redis->zsets['queues:default:reserved']);
        $redis->zsets['queues:default:reserved'][$member] = time() - 1;

        // 触发 move：reserved 中已过期的消息会被移动到 timeout
        $driver->pop(0.1);
        $this->assertCount(1, $redis->lists['queues:default:timeout']);

        $this->assertSame(1, $driver->reloadTimeoutMessage());
        $this->assertSame(1, $driver->info()->getWaiting());
    }
}
