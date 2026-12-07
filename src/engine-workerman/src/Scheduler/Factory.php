<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan\Scheduler;

use Larmias\Engine\WorkerMan\Contracts\SchedulerInterface;
use Larmias\Engine\Constants;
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
            Constants::MODE_BASE => WorkerPoolScheduler::class,
            Constants::MODE_WORKER => WorkerScheduler::class,
            default => throw new RuntimeException('Mode not supported:' . $mode),
        };

        return new $class();
    }
}