<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole;

use Larmias\Engine\Constants;
use Larmias\Engine\Swoole\Scheduler\CoWorkerScheduler;
use Larmias\Engine\Swoole\Scheduler\Factory;
use Larmias\Engine\Swoole\Scheduler\WorkerPoolScheduler;
use Larmias\Support\System;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class SchedulerFactoryTest extends TestCase
{
    public function testMakeWorkerPoolSchedulerForBaseMode(): void
    {
        // Windows 下基础模式退化为协程调度器
        $expected = System::isWindows() ? CoWorkerScheduler::class : WorkerPoolScheduler::class;
        self::assertInstanceOf($expected, Factory::make(Constants::MODE_BASE));
    }

    public function testMakeCoroutineWorkerSchedulerForWorkerMode(): void
    {
        self::assertInstanceOf(CoWorkerScheduler::class, Factory::make(Constants::MODE_WORKER));
    }

    public function testMakeThrowsForUnsupportedMode(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Mode not supported:999');

        Factory::make(999);
    }
}
