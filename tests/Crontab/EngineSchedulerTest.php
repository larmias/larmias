<?php

declare(strict_types=1);

namespace LarmiasTest\Crontab;

use DateTimeZone;
use Larmias\Contracts\LockerFactoryInterface;
use Larmias\Contracts\LockerInterface;
use Larmias\Crontab\Crontab;
use Larmias\Crontab\Executor\WorkerExecutor;
use Larmias\Crontab\Parser;
use Larmias\Crontab\Scheduler;
use Larmias\Di\Container;
use Larmias\Engine\Swoole\Timer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine;
use Swoole\Coroutine\Scheduler as CoroutineScheduler;

use function extension_loaded;
use function time;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class EngineSchedulerTest extends TestCase
{
    protected function setUp(): void
    {
        if (! extension_loaded('swoole')) {
            self::markTestSkipped('Swoole extension is required for crontab engine test.');
        }
        CrontabEngineHandler::$count = 0;
    }

    public function testTaskFiresOnceWithRealTimerAndDeduplication(): void
    {
        $coroutineScheduler = new CoroutineScheduler();
        $coroutineScheduler->add(function (): void {
            $target = time() + 1;
            $executor = new WorkerExecutor(new Container(), new EngineNullLockerFactory(), new Timer());
            $crontabScheduler = new Scheduler(new EngineTargetParser($target), $executor);
            $crontabScheduler->add(new Crontab('* * * * * *', [CrontabEngineHandler::class, 'handle'], 'engine-once'));

            $crontabScheduler->run();
            $crontabScheduler->run();

            while (time() <= $target) {
                Coroutine::sleep(0.02);
            }
            Coroutine::sleep(0.2);

            self::assertSame(1, CrontabEngineHandler::$count);

            // 到点后再次调度不应重复执行同一 occurrence
            $crontabScheduler->run();
            Coroutine::sleep(0.2);
            self::assertSame(1, CrontabEngineHandler::$count);
        });
        $coroutineScheduler->start();
    }
}

class EngineTargetParser extends Parser
{
    public function __construct(private int $target)
    {
    }

    /**
     * @return int[]
     */
    public function parse(string $rule, mixed $startTime = null, DateTimeZone|string|null $timezone = null): array
    {
        return [$this->target];
    }
}

class CrontabEngineHandler
{
    public static int $count = 0;

    public function handle(): void
    {
        ++self::$count;
    }
}

class EngineNullLockerFactory implements LockerFactoryInterface
{
    public function create(string $name, int $ttl): LockerInterface
    {
        return new EngineNullLocker();
    }
}

class EngineNullLocker implements LockerInterface
{
    public function acquire(): bool
    {
        return true;
    }

    public function block(?int $waitTimeout = null): bool
    {
        return true;
    }

    public function release(): bool
    {
        return true;
    }
}
