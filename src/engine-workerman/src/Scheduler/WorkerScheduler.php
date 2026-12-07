<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan\Scheduler;

use Larmias\Engine\WorkerMan\Contracts\SchedulerInterface;
use Larmias\Engine\WorkerMan\Contracts\WorkerInterface;
use Larmias\Engine\WorkerMan\Worker;
use RuntimeException;

class WorkerScheduler extends AbstractScheduler
{
    /**
     * @var WorkerInterface[]
     */
    protected array $workers = [];

    /**
     * @param WorkerInterface $worker
     * @return SchedulerInterface
     */
    public function addWorker(WorkerInterface $worker): SchedulerInterface
    {
        $this->workers[] = $worker;
        return $this;
    }

    /**
     * @return void
     */
    public function start(): void
    {
        foreach ($this->workers as $worker) {
            $worker->process();
        }
    }

    public function stop(bool $force = true): void
    {
        Worker::getEventLoop()->stop();
    }

    public function reload(bool $force = true): void
    {
        throw new RuntimeException('Cannot support reloading.');
    }
}