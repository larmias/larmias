<?php

declare(strict_types=1);

namespace Larmias\Engine\Bootstrap;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\StdoutLoggerInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Contracts\WorkerInterface;
use Larmias\Engine\Events\WorkerStop;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

class WorkerStopCallback extends BaseCallback
{
    protected ?EventDispatcherInterface $eventDispatcher = null;

    protected ?StdoutLoggerInterface $logger = null;

    /**
     * WorkerStopCallback constructor.
     *
     * @throws Throwable
     */
    public function __construct(protected ContainerInterface $container)
    {
        if ($this->container->has(EventDispatcherInterface::class)) {
            $this->eventDispatcher = $this->container->get(EventDispatcherInterface::class);
        }

        if ($this->container->has(StdoutLoggerInterface::class)) {
            $this->logger = $this->container->get(StdoutLoggerInterface::class);
        }
    }

    public function onWorkerStop(WorkerInterface $worker): void
    {
        $this->setProcessTitle($worker);
        $settings = $worker->getSettings();
        $logger = $settings['logger'] ?? true;
        $workerId = $worker->getWorkerId();
        $logger && $this->logger?->info("{$worker->getWorkerConfig()->getName()} Worker#{$workerId} stop.");
        $this->eventDispatcher && $this->eventDispatcher->dispatch(new WorkerStop($workerId));
        if ($this->container->has(TimerInterface::class)) {
            $this->container->get(TimerInterface::class)->clear();
        }
        $worker->trigger(Event::ON_WORKER_STOP, [$worker]);
    }
}
