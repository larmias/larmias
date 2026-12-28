<?php

declare(strict_types=1);

namespace Larmias\Engine\Sync;

use Larmias\Contracts\Coroutine\ChannelInterface;
use RuntimeException;
use function array_shift;
use function count;
use function max;

/**
 * 同步运行时通道：基于内存队列，不支持阻塞等待。
 */
class Channel implements ChannelInterface
{
    /**
     * @var array<int, mixed>
     */
    protected array $queue = [];

    protected int $capacity;

    protected bool $closed = false;

    protected bool $timeout = false;

    /**
     * @param int $size
     */
    public function __construct(int $size = 1)
    {
        $this->capacity = max(1, $size);
    }

    /**
     * @param mixed $data
     * @param float $timeout
     * @return bool
     */
    public function push(mixed $data, float $timeout = -1): bool
    {
        if ($this->closed || $this->isFull()) {
            return false;
        }
        $this->queue[] = $data;
        return true;
    }

    /**
     * @param float $timeout
     * @return mixed
     */
    public function pop(float $timeout = -1): mixed
    {
        if ($this->closed || $this->queue === []) {
            $this->timeout = !$this->closed;
            return false;
        }
        $this->timeout = false;
        return array_shift($this->queue);
    }

    /**
     * @return int
     */
    public function capacity(): int
    {
        return $this->capacity;
    }

    /**
     * @return int
     */
    public function length(): int
    {
        return count($this->queue);
    }

    /**
     * @return bool
     */
    public function isAvailable(): bool
    {
        return !$this->closed;
    }

    /**
     * @return bool
     */
    public function close(): bool
    {
        $this->closed = true;
        return true;
    }

    /**
     * @return bool
     */
    public function hasProducers(): bool
    {
        return false;
    }

    /**
     * @return bool
     */
    public function hasConsumers(): bool
    {
        return false;
    }

    /**
     * @return bool
     */
    public function isReadable(): bool
    {
        throw new RuntimeException('Not supported.');
    }

    /**
     * @return bool
     */
    public function isWritable(): bool
    {
        throw new RuntimeException('Not supported.');
    }

    /**
     * @return bool
     */
    public function isClosing(): bool
    {
        return $this->closed;
    }

    /**
     * @return bool
     */
    public function isTimeout(): bool
    {
        return !$this->closed && $this->timeout;
    }

    /**
     * @return bool
     */
    public function isEmpty(): bool
    {
        return $this->queue === [];
    }

    /**
     * @return bool
     */
    public function isFull(): bool
    {
        return $this->length() >= $this->capacity;
    }
}
