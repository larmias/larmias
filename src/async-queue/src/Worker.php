<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue;

use Larmias\AsyncQueue\Contracts\QueueInterface;
use Larmias\AsyncQueue\Contracts\WorkerInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TimerInterface;

class Worker implements WorkerInterface
{
    protected bool $running = true;

    protected ?CoroutineInterface $coroutine = null;

    public function __construct(
        protected ContainerInterface      $container,
        protected QueueInterface          $queue,
        protected ContextInterface        $context,
        protected TimerInterface          $timer,
    )
    {
        if ($this->context->inCoroutine()) {
            $this->coroutine = $this->container->get(CoroutineInterface::class);
        }
    }

    public function run(?string $name = null, ?string $queue = null): void
    {
        $driver = $this->queue->driver($name);
        if ($this->isTrueAsync()) {
            while ($this->running) {
                $driver->consumer($queue);
            }
        } else {
            $this->timer->tick(1, function () use ($driver, $queue) {
                $driver->consumer($queue);
            });
        }
    }

    protected function isTrueAsync(): bool
    {
        return $this->context->inCoroutine() && !$this->context->inFiber();
    }
}