<?php

declare(strict_types=1);

namespace LarmiasTest\Coroutine;

use Larmias\Contracts\Concurrent\ParallelExecutionException;
use Larmias\Coroutine\Concurrent\Concurrent;
use Larmias\Coroutine\Concurrent\Parallel;
use Larmias\Coroutine\Sync\WaitGroup;
use Larmias\Engine\Timer;
use Larmias\Engine\WorkerMan\Worker;
use Larmias\Testing\Engine;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Workerman\Events\Fiber;

use function Larmias\Coroutine\channel;
use function Larmias\Coroutine\go;
use function Larmias\Coroutine\parallel;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class ConcurrentTest extends TestCase
{
    public function testConcurrentWithoutLimitRunsInParallel(): void
    {
        $this->skipIfWorkermanSelectLoop();

        $this->runInCoroutine(function (): void {
            $concurrent = new Concurrent();
            $started = channel(3);
            $release = channel(3);
            $wg = new WaitGroup();
            $wg->add(3);

            $running = 0;
            $maxRunning = 0;
            for ($i = 0; $i < 3; ++$i) {
                $concurrent->create(function () use (&$running, &$maxRunning, $started, $release, $wg): void {
                    ++$running;
                    $maxRunning = max($maxRunning, $running);
                    $started->push(true);
                    $release->pop();
                    --$running;
                    $wg->done();
                });
            }

            for ($i = 0; $i < 3; ++$i) {
                $started->pop();
            }
            self::assertSame(3, $maxRunning);

            for ($i = 0; $i < 3; ++$i) {
                $release->push(true);
            }
            self::assertTrue($wg->wait(1.0));
        });
    }

    public function testConcurrentLimit(): void
    {
        $this->skipIfWorkermanSelectLoop();

        $this->runInCoroutine(function (): void {
            $concurrent = new Concurrent(2);
            $release = channel(2);
            $thirdStarted = channel(1);
            $wg = new WaitGroup();
            $wg->add(3);

            $started = 0;
            $task = function () use (&$started, $release, $wg): void {
                ++$started;
                $release->pop();
                $wg->done();
            };

            $concurrent->create($task);
            $concurrent->create($task);
            self::assertSame(2, $started);

            go(function () use ($concurrent, $thirdStarted, $wg): void {
                $concurrent->create(function () use ($thirdStarted, $wg): void {
                    $thirdStarted->push(true);
                    $wg->done();
                });
            });

            // 释放一个槽位后第三个任务才允许启动
            $release->push(true);
            self::assertTrue($thirdStarted->pop(1.0));
            $release->push(true);
            self::assertTrue($wg->wait(1.0));
        });
    }

    public function testParallelKeepsKeys(): void
    {
        $this->runInCoroutine(function (): void {
            $results = parallel([
                'a' => static fn (): int => 1,
                'b' => static function (): int {
                    Timer::sleep(0.01);
                    return 2;
                },
            ]);

            self::assertSame(['a' => 1, 'b' => 2], $results);
        });
    }

    public function testParallelThrowsAndCanBeReused(): void
    {
        $this->runInCoroutine(function (): void {
            $parallel = new Parallel();
            $fail = true;
            $parallel->add(static function () use (&$fail): string {
                if ($fail) {
                    throw new RuntimeException('boom');
                }
                return 'ok';
            }, 'task');

            try {
                $parallel->wait();
                self::fail('Expected ParallelExecutionException.');
            } catch (ParallelExecutionException $e) {
                self::assertSame(['task'], array_keys($e->getThrowable()));
            }

            $fail = false;
            self::assertSame(['task' => 'ok'], $parallel->wait(false));
            self::assertSame(['task' => 'ok'], $parallel->wait());
        });
    }

    /**
     * Workerman 测试进程使用 Select 事件循环且未设置 Worker::$eventLoopClass，
     * 通道会退化为非阻塞的内存队列，无法验证协程挂起与并发度。
     */
    private function skipIfWorkermanSelectLoop(): void
    {
        if (Engine::name() !== 'workerman') {
            return;
        }

        $eventLoopClass = Worker::$eventLoopClass;
        if (! is_a($eventLoopClass, Fiber::class, true)) {
            $this->markTestSkipped('Workerman test harness runs on a non-Fiber event loop.');
        }
    }
}
