<?php

declare(strict_types=1);

namespace LarmiasTest\SharedMemory;

use Larmias\SharedMemory\Contracts\QueueInterface;
use Larmias\SharedMemory\Store\Channel;
use Larmias\SharedMemory\Store\Queue;
use Larmias\SharedMemory\Store\Str;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class StoreTest extends TestCase
{
    public function testStrIncrPersists(): void
    {
        $str = new Str();

        $this->assertSame('1', $str->incr('counter', 1));
        $this->assertSame('1', $str->get('counter'));

        $this->assertSame('3', $str->incr('counter', 2));
        $this->assertSame('3', $str->get('counter'));

        $this->assertSame('2', $str->decr('counter', 1));
        $this->assertSame('2', $str->get('counter'));
    }

    public function testStrSetexAndTtl(): void
    {
        $str = new Str();

        $this->assertSame(-2, $str->ttl('missing'));
        $this->assertTrue($str->set('plain', 'value'));
        $this->assertSame(-1, $str->ttl('plain'));

        $this->assertTrue($str->setex('key', 'value', 10));
        $this->assertSame('value', $str->get('key'));
        $ttl = $str->ttl('key');
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(10, $ttl);

        // SET 会清除已有 TTL
        $this->assertTrue($str->set('key', 'value2'));
        $this->assertSame(-1, $str->ttl('key'));
    }

    public function testStrExpire(): void
    {
        $str = new Str();
        $str->set('key', 'value');

        $this->assertTrue($str->expire('key', 5));
        $this->assertGreaterThan(0, $str->ttl('key'));
        $this->assertFalse($str->expire('missing', 5));

        // ttl <= 0 删除键
        $this->assertTrue($str->expire('key', 0));
        $this->assertFalse($str->exists('key'));
        $this->assertSame(-2, $str->ttl('key'));

        $str->set('key', 'value');
        $this->assertTrue($str->setex('key', 'value', 0));
        $this->assertFalse($str->exists('key'));
    }

    public function testStrKeyExpires(): void
    {
        $str = new Str();
        $str->setex('temp', 'value', 1);
        $this->assertSame('value', $str->get('temp'));
        $this->assertSame(1, $str->count());

        sleep(1);

        $this->assertNull($str->get('temp'));
        $this->assertFalse($str->exists('temp'));
        $this->assertSame(0, $str->count());
    }

    public function testStrIncrKeepsTtl(): void
    {
        $str = new Str();
        $str->setex('counter', '1', 10);

        $this->assertSame('2', $str->incr('counter', 1));
        $this->assertSame('2', $str->get('counter'));
        $this->assertGreaterThan(0, $str->ttl('counter'));
    }

    public function testStrBasicOperations(): void
    {
        $str = new Str();

        $this->assertNull($str->get('missing'));
        $this->assertTrue($str->set('key', 'value'));
        $this->assertTrue($str->exists('key'));
        $this->assertSame('value', $str->get('key'));
        $this->assertSame(1, $str->count());
        $this->assertTrue($str->del('key'));
        $this->assertFalse($str->exists('key'));
        $this->assertTrue($str->clear());
        $this->assertSame(0, $str->count());
    }

    public function testQueueDoesNotCreateOnRead(): void
    {
        $queue = new Queue();

        $this->assertTrue($queue->isEmpty('missing'));
        $this->assertSame(0, $queue->count('missing'));
        $this->assertNull($queue->dequeue('missing'));
    }

    public function testQueueOperations(): void
    {
        $queue = new Queue();

        $this->assertTrue($queue->enqueue('tasks', 'first'));
        $this->assertTrue($queue->enqueue('tasks', 'second'));
        $this->assertFalse($queue->isEmpty('tasks'));
        $this->assertSame(2, $queue->count('tasks'));
        $this->assertSame('first', $queue->dequeue('tasks'));
        $this->assertSame('second', $queue->dequeue('tasks'));
        $this->assertSame(0, $queue->count('tasks'));
    }

    public function testQueueConsumerRoundRobin(): void
    {
        $queue = new Queue();
        $queue->addConsumer('tasks', 1);
        $queue->addConsumer('tasks', 2);

        $this->assertTrue($queue->hasConsumer('tasks', 1));
        $this->assertSame(1, $queue->dispatchConsumer('tasks'));
        $this->assertSame(2, $queue->dispatchConsumer('tasks'));
        $this->assertTrue($queue->unWatch(1));
        $this->assertFalse($queue->hasConsumer('tasks', 1));
    }

    public function testQueueTtl(): void
    {
        $queue = new Queue();

        $this->assertSame(-2, $queue->ttl('tasks'));
        $queue->enqueue('tasks', 'data');
        $this->assertSame(-1, $queue->ttl('tasks'));

        $this->assertTrue($queue->expire('tasks', 5));
        $this->assertGreaterThan(0, $queue->ttl('tasks'));

        $this->assertTrue($queue->expire('tasks', 0));
        $this->assertSame(-2, $queue->ttl('tasks'));
        $this->assertTrue($queue->isEmpty('tasks'));
    }

    public function testQueueAckAndNack(): void
    {
        $queue = new Queue();
        $queue->enqueue('tasks', 'ack-me');
        $item = $queue->dequeue('tasks');
        $token = $queue->addInFlight('tasks', (string)$item);

        $this->assertTrue($queue->ack($token));
        $this->assertFalse($queue->ack($token));

        $queue->enqueue('tasks', 'nack-me');
        $item = $queue->dequeue('tasks');
        $token = $queue->addInFlight('tasks', (string)$item);
        $this->assertSame('tasks', $queue->nack($token));
        $this->assertSame(1, $queue->count('tasks'));
        $this->assertSame('nack-me', $queue->dequeue('tasks'));
    }

    public function testQueueDeadLetter(): void
    {
        $queue = new Queue();
        $queue->enqueue('tasks', 'poison');
        for ($i = 0; $i < QueueInterface::MAX_ATTEMPTS; $i++) {
            $queue->addAttempt('tasks', 'poison');
        }
        $queue->fail('tasks', 'poison');

        $this->assertSame(['poison'], $queue->failed('tasks'));
        $this->assertTrue($queue->clearFailed('tasks'));
        $this->assertSame([], $queue->failed('tasks'));
    }

    public function testChannelTtl(): void
    {
        $channel = new Channel();

        $this->assertSame(-2, $channel->ttl('news'));
        $channel->subscribe('news', 1);
        $this->assertSame(-1, $channel->ttl('news'));

        $this->assertTrue($channel->expire('news', 5));
        $this->assertGreaterThan(0, $channel->ttl('news'));

        $this->assertTrue($channel->expire('news', 0));
        $this->assertSame(-2, $channel->ttl('news'));
        $this->assertSame([], $channel->channels(1));
    }

    public function testChannelOperations(): void
    {
        $channel = new Channel();

        $this->assertSame(['news'], $channel->subscribe('news', 1));
        $this->assertSame(['news'], $channel->channels(1));

        $this->assertTrue($channel->subscribe('updates', 2) !== []);
        $this->assertSame(['updates'], $channel->channels(2));

        $result = $channel->publish('news');
        $this->assertSame([['id' => [1 => 1], 'channel' => 'news']], $result);

        $this->assertSame([], $channel->unsubscribe('news', 1));
        $this->assertTrue($channel->unsubscribeAll(2));
        $this->assertSame([], $channel->channels(2));
    }
}
