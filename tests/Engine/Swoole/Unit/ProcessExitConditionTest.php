<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Larmias\Engine\Swoole\Process;
use Larmias\Engine\Swoole\Timer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class ProcessExitConditionTest extends TestCase
{
    protected function setUp(): void
    {
        $ref = new ReflectionProperty(Timer::class, 'activeCount');
        $ref->setValue(null, 0);
    }

    public function testWorkerLoopCoroutineIsNotCountedAsWork(): void
    {
        \Swoole\Coroutine\run(function () {
            $process = $this->makeProcess();
            self::assertFalse($process->isWorkRunning());

            \Swoole\Coroutine::create(function () {
                \Swoole\Coroutine::sleep(0.03);
            });
            self::assertTrue($process->isWorkRunning());

            \Swoole\Coroutine::sleep(0.05);
            self::assertFalse($process->isWorkRunning());
        });
    }

    public function testUserTimersAreCountedAsWork(): void
    {
        \Swoole\Coroutine\run(function () {
            $process = $this->makeProcess();
            $timer = new Timer();
            $timerId = $timer->tick(60000, fn () => null);
            self::assertTrue($process->isWorkRunning());

            $timer->del($timerId);
            self::assertFalse($process->isWorkRunning());
        });
    }

    protected function makeProcess(): Process
    {
        return new class extends Process {
            public function __construct()
            {
            }

            public function process(): void
            {
            }
        };
    }
}
