<?php

declare(strict_types=1);

namespace Larmias\Client\Providers;

use Larmias\Client\Runtime;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Framework\ServiceProvider;
use Larmias\Contracts\TimerInterface;
use Larmias\Contracts\EventLoopInterface;
use Throwable;

class ClientServiceProvider extends ServiceProvider
{
    /**
     * @return void
     * @throws Throwable
     */
    public function register(): void
    {
        if ($this->container->has(TimerInterface::class)) {
            Runtime::setTimer($this->container->get(TimerInterface::class));
        }

        if ($this->container->has(EventLoopInterface::class)) {
            Runtime::setEventLoop($this->container->get(EventLoopInterface::class));
        }

        if ($this->container->has(CoroutineInterface::class)) {
            Runtime::setCoroutine($this->container->get(CoroutineInterface::class));
        }
    }
}