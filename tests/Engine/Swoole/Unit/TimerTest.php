<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Larmias\Engine\Swoole\Timer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class TimerTest extends TestCase
{
    public function testAfterCreatesTimerAndClearRemovesIt(): void
    {
        $result = [];
        \Swoole\Coroutine\run(function () use (&$result) {
            $timer = new Timer();
            $id = $timer->after(60000, fn () => null);
            $result['id'] = $id;
            $result['exists'] = \Swoole\Timer::exists($id);
            $result['del'] = $timer->del($id);
            $result['existsAfterDel'] = \Swoole\Timer::exists($id);
        });

        self::assertGreaterThan(0, $result['id']);
        self::assertTrue($result['exists']);
        self::assertTrue($result['del']);
        self::assertFalse($result['existsAfterDel']);
    }

    public function testTickCreatesRepeatingTimer(): void
    {
        $result = [];
        \Swoole\Coroutine\run(function () use (&$result) {
            $timer = new Timer();
            $id = $timer->tick(60000, fn () => null);
            $result['id'] = $id;
            $result['exists'] = \Swoole\Timer::exists($id);
            $timer->del($id);
        });

        self::assertGreaterThan(0, $result['id']);
        self::assertTrue($result['exists']);
    }

    public function testDelRemovesTimerIdFromTracking(): void
    {
        $tracked = null;
        $id = null;
        \Swoole\Coroutine\run(function () use (&$tracked, &$id) {
            $timer = new Timer();
            $id = $timer->after(60000, fn () => null);
            $timer->del($id);
            $ref = new ReflectionProperty($timer, 'timeIds');
            $tracked = $ref->getValue($timer);
        });

        // del() 后不应继续追踪已删除的 timer id（避免内存泄漏与重复删除）
        self::assertNotContains($id, $tracked);
    }

    public function testClearRemovesAllTrackedTimers(): void
    {
        $result = [];
        \Swoole\Coroutine\run(function () use (&$result) {
            $timer = new Timer();
            $id1 = $timer->after(60000, fn () => null);
            $id2 = $timer->after(60000, fn () => null);

            $result['clear'] = $timer->clear();
            $result['exists1'] = \Swoole\Timer::exists($id1);
            $result['exists2'] = \Swoole\Timer::exists($id2);
            $ref = new ReflectionProperty($timer, 'timeIds');
            $result['tracked'] = $ref->getValue($timer);
        });

        self::assertTrue($result['clear']);
        self::assertFalse($result['exists1']);
        self::assertFalse($result['exists2']);
        // clear() 后追踪列表应清空
        self::assertSame([], $result['tracked']);
    }

    public function testSleepDoesNotThrow(): void
    {
        $elapsed = 0.0;
        \Swoole\Coroutine\run(function () use (&$elapsed) {
            $timer = new Timer();
            $start = microtime(true);
            $timer->sleep(0.01);
            $elapsed = microtime(true) - $start;
        });
        self::assertGreaterThanOrEqual(0.008, $elapsed);
    }

    public function testActiveCountTracksTickUntilDeleted(): void
    {
        $before = Timer::getActiveCount();
        $counts = [];

        \Swoole\Coroutine\run(function () use (&$counts) {
            $timer = new Timer();
            $timerId = $timer->tick(60000, fn () => null);
            $counts['created'] = Timer::getActiveCount();
            $timer->del($timerId);
            $counts['deleted'] = Timer::getActiveCount();
        });

        self::assertSame($before + 1, $counts['created']);
        self::assertSame($before, $counts['deleted']);
    }

    public function testActiveCountReleasesAfterOneShotFires(): void
    {
        $before = Timer::getActiveCount();
        $fired = false;
        $counts = [];

        \Swoole\Coroutine\run(function () use (&$fired, &$counts) {
            $timer = new Timer();
            $timer->after(10, function () use (&$fired) {
                $fired = true;
            });
            $counts['created'] = Timer::getActiveCount();
            \Swoole\Coroutine::sleep(0.03);
            $counts['fired'] = Timer::getActiveCount();
        });

        self::assertTrue($fired);
        self::assertSame($before + 1, $counts['created']);
        self::assertSame($before, $counts['fired']);
    }

    public function testSleepFallsBackOutsideCoroutine(): void
    {
        $timer = new Timer();
        $start = microtime(true);
        $timer->sleep(0.01);
        self::assertGreaterThanOrEqual(0.005, microtime(true) - $start);
    }
}
