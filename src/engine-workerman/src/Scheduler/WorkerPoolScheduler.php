<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan\Scheduler;

use Larmias\Engine\WorkerMan\Contracts\SchedulerInterface;
use Larmias\Engine\WorkerMan\Contracts\WorkerInterface;
use Larmias\Engine\WorkerMan\Worker;

class WorkerPoolScheduler extends AbstractScheduler
{
    public function addWorker(WorkerInterface $worker): SchedulerInterface
    {
        return $this;
    }

    public function start(): void
    {
        Worker::runAll();
    }

    public function stop(bool $force = true): void
    {
        Worker::command(__FUNCTION__, $force);
    }

    public function reload(bool $force = true): void
    {
        Worker::command(__FUNCTION__, $force);
    }
}