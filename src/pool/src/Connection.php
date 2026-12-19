<?php

declare(strict_types=1);

namespace Larmias\Pool;

use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Contracts\Pool\PoolInterface;

abstract class Connection implements ConnectionInterface
{
    protected int $connectTime = 0;

    protected int $lastActiveTime = 0;

    protected PoolInterface $pool;

    /**
     * 当前是否已在池中或已被丢弃，用于让 Pool::release() 幂等。
     */
    protected bool $inPool = false;

    /**
     * 是否在协程内创建：只有在协程内建立的 socket 才是协程化的。
     */
    protected bool $coroutineIo = false;

    public function release(): bool
    {
        return $this->pool->release($this);
    }

    public function reset(): bool
    {
        return true;
    }

    public function ping(): bool
    {
        return true;
    }

    public function getPool(): PoolInterface
    {
        return $this->pool;
    }

    public function setPool(PoolInterface $pool): void
    {
        $this->pool = $pool;
    }

    public function getConnectTime(): int
    {
        return $this->connectTime;
    }

    public function setConnectTime(int $connectTime): void
    {
        $this->connectTime = $connectTime;
    }

    public function getLastActiveTime(): int
    {
        return $this->lastActiveTime;
    }

    public function setLastActiveTime(int $lastActiveTime): void
    {
        $this->lastActiveTime = $lastActiveTime;
    }

    public function isInPool(): bool
    {
        return $this->inPool;
    }

    public function setInPool(bool $inPool): void
    {
        $this->inPool = $inPool;
    }

    public function isCoroutineIo(): bool
    {
        return $this->coroutineIo;
    }

    public function setCoroutineIo(bool $coroutineIo): void
    {
        $this->coroutineIo = $coroutineIo;
    }
}
