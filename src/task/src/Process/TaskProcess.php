<?php

declare(strict_types=1);

namespace Larmias\Task\Process;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Worker\OnWorkerStartInterface;
use Larmias\Contracts\Worker\OnWorkerStopInterface;
use Larmias\Contracts\Worker\WorkerInterface;
use Larmias\Task\TaskWorker;
use Throwable;

use function is_array;

class TaskProcess implements OnWorkerStartInterface, OnWorkerStopInterface
{
    protected TaskWorker $taskWorker;

    /**
     * @throws Throwable
     */
    public function __construct(protected ContainerInterface $container, protected WorkerInterface $worker, protected ConfigInterface $config)
    {
        $options = $this->config->get('task', []);
        $this->taskWorker = new TaskWorker($this->container, is_array($options) ? $options : []);
        $this->taskWorker->setName('task_worker.' . $this->worker->getWorkerId());
    }

    /**
     * @throws Throwable
     */
    public function onWorkerStart(WorkerInterface $worker): void
    {
        $this->taskWorker->run();
    }

    public function onWorkerStop(WorkerInterface $worker): void
    {
        $this->taskWorker->stop();
    }
}
