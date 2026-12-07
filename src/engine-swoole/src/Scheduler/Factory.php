<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Scheduler;

use Larmias\Engine\Constants;
use Larmias\Engine\Swoole\Contracts\SchedulerInterface;
use Larmias\Support\System;
use RuntimeException;

class Factory
{
    /**
     * @param int $mode
     * @return SchedulerInterface
     */
    public static function make(int $mode): SchedulerInterface
    {
        $class = match ($mode) {
            Constants::MODE_BASE => System::isWindows() ? CoWorkerScheduler::class : WorkerPoolScheduler::class,
            Constants::MODE_WORKER => CoWorkerScheduler::class,
            default => throw new RuntimeException('Mode not supported:' . $mode),
        };

        return new $class();
    }
}