<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Larmias\Contracts\Coroutine\ChannelInterface;

use function array_shift;
use function count;

/**
 * 同步的通道替身，用于在不启动事件循环的情况下验证流式桥接。
 */
class FakeChannel implements ChannelInterface
{
    protected array $queue = [];

    protected bool $closed = false;

    public function push(mixed $data, float $timeout = -1): bool
    {
        if ($this->closed) {
            return false;
        }

        $this->queue[] = $data;

        return true;
    }

    public function pop(float $timeout = -1): mixed
    {
        if ($this->queue === []) {
            return false;
        }

        return array_shift($this->queue);
    }

    public function capacity(): int
    {
        return 1;
    }

    public function length(): int
    {
        return count($this->queue);
    }

    public function isAvailable(): bool
    {
        return ! $this->closed;
    }

    public function close(): bool
    {
        $this->closed = true;

        return true;
    }

    public function hasProducers(): bool
    {
        return false;
    }

    public function hasConsumers(): bool
    {
        return false;
    }

    public function isReadable(): bool
    {
        return true;
    }

    public function isWritable(): bool
    {
        return ! $this->closed;
    }

    public function isClosing(): bool
    {
        return $this->closed;
    }

    public function isTimeout(): bool
    {
        return false;
    }

    public function isEmpty(): bool
    {
        return $this->queue === [];
    }

    public function isFull(): bool
    {
        return false;
    }
}
