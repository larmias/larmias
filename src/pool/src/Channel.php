<?php

declare(strict_types=1);

namespace Larmias\Pool;

use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\ChannelInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Contracts\Pool\PoolException;
use SplQueue;

class Channel
{
    protected ?ChannelInterface $channel = null;

    /**
     * @var null|SplQueue<ConnectionInterface>
     */
    protected ?SplQueue $queue = null;

    public function __construct(protected ContextInterface $context, protected ?ChannelFactoryInterface $channelFactory, protected int $size)
    {
        if ($this->context->inCoroutine() && ! $this->context->inFiber()) {
            if ($this->channelFactory === null) {
                throw new PoolException('ChannelFactoryInterface is required in coroutine mode.');
            }
            $this->channel = $this->channelFactory->make($this->size);
        } else {
            $this->queue = new SplQueue();
        }
    }

    public function push(ConnectionInterface $connection): bool
    {
        if ($this->channel) {
            return $this->channel->push($connection, 0.001);
        }
        $this->queue->push($connection);
        return true;
    }

    public function pop(float $timeout = -1): ?ConnectionInterface
    {
        if ($this->channel) {
            $connection = $this->channel->pop($timeout);
            return $connection ?: null;
        }
        // SplQueue 空队列 shift() 会抛 RuntimeException；同步环境无法等待，返回 null 交给 Pool 抛 PoolException
        if ($this->queue->isEmpty()) {
            return null;
        }
        return $this->queue->shift();
    }

    /**
     * 是否协程通道：Swoole 的协程 Channel 只能在协程内 pop/push。
     */
    public function isCoroutine(): bool
    {
        return $this->channel !== null;
    }

    public function isEmpty(): bool
    {
        return $this->channel ? $this->channel->isEmpty() : $this->queue->isEmpty();
    }

    public function isFull(): bool
    {
        return $this->channel ? $this->channel->isFull() : $this->queue->count() >= $this->size;
    }

    public function length(): int
    {
        return $this->channel ? $this->channel->length() : $this->queue->count();
    }

    public function close(): bool
    {
        $this->channel?->close();
        return true;
    }
}
