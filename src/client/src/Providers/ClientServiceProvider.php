<?php

declare(strict_types=1);

namespace Larmias\Client\Providers;

use Larmias\Client\Runtime;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Framework\ServiceProvider;

class ClientServiceProvider extends ServiceProvider
{
    public function register(): void
    {
    }

    public function boot(): void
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
