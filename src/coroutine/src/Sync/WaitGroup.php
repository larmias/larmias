<?php

declare(strict_types=1);

namespace Larmias\Coroutine\Sync;

use BadMethodCallException;
use InvalidArgumentException;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\ChannelInterface;
use Larmias\Contracts\Sync\WaitGroupInterface;
use Larmias\Coroutine\ChannelFactory;

class WaitGroup implements WaitGroupInterface
{
    protected int $count = 0;

    protected bool $waiting = false;

    protected ?ChannelInterface $channel = null;

    public function __construct(protected ?ChannelFactoryInterface $factory = null)
    {
    }

    public function add(int $delta = 1): void
    {
        if ($this->waiting) {
            throw new BadMethodCallException('WaitGroup misuse: add called concurrently with wait');
        }
        $count = $this->count + $delta;
        if ($count < 0) {
            throw new InvalidArgumentException('WaitGroup misuse: negative counter');
        }
        $this->count = $count;
    }

    public function done(): void
    {
        $count = $this->count - 1;
        if ($count < 0) {
            throw new BadMethodCallException('WaitGroup misuse: negative counter');
        }
        $this->count = $count;
        if ($count === 0 && $this->waiting) {
            $this->channel()->push(true);
        }
    }

    public function wait(float $timeout = -1): bool
    {
        if ($this->waiting) {
            throw new BadMethodCallException('WaitGroup misuse: reused before previous wait has returned');
        }

        if ($this->count === 0) {
            return true;
        }

        $this->waiting = true;
        try {
            return $this->channel()->pop($timeout) === true;
        } finally {
            $this->waiting = false;
        }
    }

    public function count(): int
    {
        return $this->count;
    }

    private function channel(): ChannelInterface
    {
        return $this->channel ??= ($this->factory !== null ? $this->factory->make(1) : ChannelFactory::make(1));
    }
}
