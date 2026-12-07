<?php

declare(strict_types=1);

namespace LarmiasTest\Engine;

use Larmias\Engine\AbstractDriver;
use Larmias\Engine\Contracts\KernelInterface;

class TestDriver extends AbstractDriver
{
    public function run(KernelInterface $kernel): void
    {
    }

    public function stop(bool $force = true): void
    {
    }

    public function reload(bool $force = true): void
    {
    }

    public function getTcpServerClass(): ?string
    {
        return null;
    }

    public function getUdpServerClass(): ?string
    {
        return null;
    }

    public function getHttpServerClass(): ?string
    {
        return null;
    }

    public function getWebSocketServerClass(): ?string
    {
        return null;
    }

    public function getProcessClass(): ?string
    {
        return null;
    }

    public function getEventLoopClass(): ?string
    {
        return null;
    }

    public function getTimerClass(): ?string
    {
        return null;
    }

    public function getSignalClass(): ?string
    {
        return null;
    }

    public function getContextClass(): ?string
    {
        return null;
    }

    public function getCoroutineClass(): ?string
    {
        return null;
    }

    public function getChannelClass(): ?string
    {
        return null;
    }
}
