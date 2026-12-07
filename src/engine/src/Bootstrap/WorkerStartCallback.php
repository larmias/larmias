<?php

declare(strict_types=1);

namespace Larmias\Engine\Bootstrap;

use Larmias\Engine\Contracts\WorkerInterface;
use Larmias\Engine\Constants\Event;
use Larmias\Engine\Events\WorkerStart;
use Larmias\Engine\Events\AfterWorkerStart;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\StdoutLoggerInterface;
use Larmias\Engine\Constants\WorkerType;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

class WorkerStartCallback extends BaseCallback
{
    /**
     * @var EventDispatcherInterface|null
     */
    protected ?EventDispatcherInterface $eventDispatcher = null;

    /**
     * @var StdoutLoggerInterface|null
     */
    protected ?StdoutLoggerInterface $logger = null;

    /**
     * WorkerStartCallback constructor.
     * @param ContainerInterface $container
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

    /**
     * @param WorkerInterface $worker
     * @return void
     */
    public function onWorkerStart(WorkerInterface $worker): void
    {
        $this->setProcessTitle($worker);
        $settings = $worker->getSettings();
        $logger = $settings['logger'] ?? true;
        $workerId = $worker->getWorkerId();
        if ($logger) {
            $this->logger?->info("Worker#$workerId started.");
            $workerTypeText = WorkerType::getText($worker->getWorkerConfig()->getType());
            $workerName = $worker->getWorkerConfig()->getName();
            if (!empty($workerName)) {
                $workerName .= '.' . $workerId;
            } else {
                $workerName = $workerId;
            }
            $workerStartMessage = "[$workerName]" . ' start';
            if (in_array($worker->getWorkerConfig()->getType(), [WorkerType::TCP_SERVER, WorkerType::UDP_SERVER, WorkerType::HTTP_SERVER, WorkerType::WEBSOCKET_SERVER])) {
                $workerStartMessage = "[$workerName]" . ' listening at ' . $worker->getWorkerConfig()->getHost() . ':' . $worker->getWorkerConfig()->getPort();
            }
            $this->logger?->info("$workerTypeText $workerStartMessage");
        }
        $this->eventDispatcher && $this->eventDispatcher->dispatch(new WorkerStart($workerId));
        $worker->trigger(Event::ON_WORKER_START, [$worker]);
        $this->eventDispatcher?->dispatch(new AfterWorkerStart($workerId));
    }
}