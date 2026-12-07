<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan;

use Larmias\Engine\WorkerMan\Contracts\WorkerInterface;
use Throwable;

class Process extends EngineWorker implements WorkerInterface
{
    /**
     * @return void
     * @throws Throwable
     */
    public function process(): void
    {
        $worker = Worker::getProcessWorker($this);
        $loop = Worker::getEventLoop();
        \Workerman\Timer::delay(0.000001, function () use ($worker) {
            $this->onWorkerStart($worker);
        });
        $loop->run();
        $this->onWorkerStop();
    }
}