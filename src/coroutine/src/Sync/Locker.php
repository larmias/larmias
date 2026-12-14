<?php

declare(strict_types=1);

namespace Larmias\Coroutine\Sync;

use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\ChannelInterface;
use Larmias\Contracts\Sync\LockerInterface;
use Larmias\Coroutine\Coroutine;
use RuntimeException;
use Throwable;

use function sprintf;

class Locker implements LockerInterface
{
    /** @var string */
    public const LOCK_KEY = 'larmias_co_lock';

    /**
     * @var array<string, ChannelInterface>
     */
    protected array $channels = [];

    /**
     * Holders and pending acquisitions per key.
     *
     * @var array<string, int>
     */
    private array $users = [];

    /**
     * Current lock owner coroutine id per key.
     *
     * @var array<string, int>
     */
    private array $owners = [];

    public function __construct(protected ChannelFactoryInterface $factory)
    {
    }

    /**
     * 加锁
     */
    public function lock(?string $key = null): bool
    {
        $key = $this->normalizeKey($key);
        $owner = $this->currentCoroutineId();

        // 只有同一协程重复加锁才视为误用；非协程上下文无法区分持有者，走通道语义
        if ($owner !== null && isset($this->owners[$key]) && $this->owners[$key] === $owner) {
            throw new RuntimeException(sprintf('Coroutine lock "%s" is not reentrant.', $key));
        }

        $channel = $this->channels[$key] ??= $this->factory->make(1);
        $this->users[$key] = ($this->users[$key] ?? 0) + 1;
        $acquired = false;
        try {
            $acquired = $channel->push(true);
            if ($acquired && $owner !== null) {
                $this->owners[$key] = $owner;
            }
            return $acquired;
        } finally {
            if (! $acquired) {
                $this->releaseReference($key);
            }
        }
    }

    /**
     * 解锁
     */
    public function unlock(?string $key = null): bool
    {
        $key = $this->normalizeKey($key);

        if (! isset($this->channels[$key])) {
            return false;
        }

        $owner = $this->currentCoroutineId();
        // 协程内解锁必须与持锁协程一致；非协程上下文或持锁方未记录 owner 时放行
        if ($owner !== null && isset($this->owners[$key]) && $this->owners[$key] !== $owner) {
            return false;
        }

        unset($this->owners[$key]);
        $this->channels[$key]->pop();
        $this->releaseReference($key);

        return true;
    }

    private function releaseReference(string $key): void
    {
        if (! isset($this->users[$key])) {
            return;
        }
        if (--$this->users[$key] <= 0) {
            unset($this->users[$key], $this->channels[$key], $this->owners[$key]);
        }
    }

    private function normalizeKey(?string $key): string
    {
        return $key === null || $key === '' ? self::LOCK_KEY : $key;
    }

    private function currentCoroutineId(): ?int
    {
        try {
            return Coroutine::isCoroutine() ? Coroutine::id() : null;
        } catch (Throwable) {
            return null;
        }
    }
}
