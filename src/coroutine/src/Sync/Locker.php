<?php

declare(strict_types=1);

namespace Larmias\Coroutine\Sync;

use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Sync\LockerInterface;

class Locker implements LockerInterface
{
    /** @var string */
    public const LOCK_KEY = 'larmias_co_lock';

    /**
     * @var array
     */
    protected array $channels = [];

    /** Holders and pending acquisitions per key. */
    private array $users = [];

    public function __construct(protected ChannelFactoryInterface $factory)
    {
    }

    /**
     * 加锁
     * @param string|null $key
     * @return bool
     */
    public function lock(?string $key = null): bool
    {
        if (!$key) {
            $key = self::LOCK_KEY;
        }

        $channel = $this->channels[$key] ??= $this->factory->make(1);
        $this->users[$key] = ($this->users[$key] ?? 0) + 1;
        $acquired = false;
        try {
            $acquired = $channel->push(true);
            return $acquired;
        } finally {
            if (!$acquired) {
                $this->releaseReference($key);
            }
        }
    }

    /**
     * 解锁
     * @param string|null $key
     * @return bool
     */
    public function unlock(?string $key = null): bool
    {
        if (!$key) {
            $key = self::LOCK_KEY;
        }

        if (isset($this->channels[$key])) {
            $this->channels[$key]->pop();
            $this->releaseReference($key);
        }

        return true;
    }

    private function releaseReference(string $key): void
    {
        if (--$this->users[$key] === 0) {
            unset($this->users[$key], $this->channels[$key]);
        }
    }
}
