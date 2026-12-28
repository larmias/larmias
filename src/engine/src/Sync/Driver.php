<?php

declare(strict_types=1);

namespace Larmias\Engine\Sync;

use Larmias\Context\ArrayContext;
use Larmias\Engine\AbstractDriver;
use Larmias\Engine\Contracts\KernelInterface;
use RuntimeException;

/**
 * 同步运行时驱动：用于 CLI 命令、迁移等没有常驻事件循环与协程调度的场景。
 */
class Driver extends AbstractDriver
{
    /**
     * @param KernelInterface $kernel
     * @return void
     */
    public function run(KernelInterface $kernel): void
    {
        throw new RuntimeException('Sync driver does not support running engine workers.');
    }

    /**
     * @param bool $force
     * @return void
     */
    public function stop(bool $force = true): void
    {
    }

    /**
     * @param bool $force
     * @return void
     */
    public function reload(bool $force = true): void
    {
    }

    /**
     * @return string|null
     */
    public function getTcpServerClass(): ?string
    {
        return null;
    }

    /**
     * @return string|null
     */
    public function getUdpServerClass(): ?string
    {
        return null;
    }

    /**
     * @return string|null
     */
    public function getHttpServerClass(): ?string
    {
        return null;
    }

    /**
     * @return string|null
     */
    public function getWebSocketServerClass(): ?string
    {
        return null;
    }

    /**
     * @return string|null
     */
    public function getProcessClass(): ?string
    {
        return null;
    }

    /**
     * @return string|null
     */
    public function getEventLoopClass(): ?string
    {
        return null;
    }

    /**
     * @return string|null
     */
    public function getTimerClass(): ?string
    {
        return Timer::class;
    }

    /**
     * @return string|null
     */
    public function getSignalClass(): ?string
    {
        return null;
    }

    /**
     * @return string|null
     */
    public function getContextClass(): ?string
    {
        return ArrayContext::class;
    }

    /**
     * @return string|null
     */
    public function getCoroutineClass(): ?string
    {
        return Coroutine::class;
    }

    /**
     * @return string|null
     */
    public function getChannelClass(): ?string
    {
        return Channel::class;
    }
}
