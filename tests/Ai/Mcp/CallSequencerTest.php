<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Client\Support\CallSequencer;
use Larmias\Client\Runtime;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\EventLoopInterface;
use Larmias\Contracts\Sync\LockerInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Engine\Swoole\Coroutine as SwooleCoroutine;
use LarmiasTest\Ai\Fixtures\FakeLocker;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Throwable;

#[Group('unit')]
/**
 * 同一 MCP 会话的请求串行器。
 *
 * @internal
 * @coversNothing
 */
class CallSequencerTest extends TestCase
{
    protected ?CoroutineInterface $previousCoroutine = null;

    protected ?EventLoopInterface $previousEventLoop = null;

    protected ?TimerInterface $previousTimer = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousCoroutine = Runtime::getCoroutine();
        $this->previousEventLoop = Runtime::getEventLoop();
        $this->previousTimer = Runtime::getTimer();
    }

    protected function tearDown(): void
    {
        // Runtime 是进程级静态状态：协程用例会绑定 Swoole 运行时，不还原会污染后续用例
        Runtime::setCoroutine($this->previousCoroutine);
        Runtime::setEventLoop($this->previousEventLoop);
        Runtime::setTimer($this->previousTimer);

        parent::tearDown();
    }

    public function testRunsCallbackDirectlyOutsideCoroutine(): void
    {
        Runtime::setCoroutine(null);

        $this->assertSame('ok', (new CallSequencer())->run('server', static fn (): string => 'ok'));
    }

    public function testThrowsWithoutLockerInsideCoroutine(): void
    {
        $thrown = null;

        $this->runInCoroutine(function () use (&$thrown): void {
            $this->requireCoroutine();

            try {
                (new CallSequencer())->run('server', static fn (): string => 'ok');
            } catch (Throwable $e) {
                $thrown = $e;
            }
        });

        $this->assertInstanceOf(AiException::class, $thrown);
    }

    public function testLocksAndUnlocksAroundCallback(): void
    {
        $this->runInCoroutine(function (): void {
            $this->requireCoroutine();

            $locker = new FakeLocker();

            $result = (new CallSequencer($locker))->run('server', static fn (): string => 'ok');

            $this->assertSame('ok', $result);
            $this->assertSame([['lock', 'server'], ['unlock', 'server']], $locker->events);
        });
    }

    public function testUnlocksWhenCallbackThrows(): void
    {
        $this->runInCoroutine(function (): void {
            $this->requireCoroutine();

            $locker = new FakeLocker();
            $thrown = false;

            try {
                (new CallSequencer($locker))->run('server', static function (): void {
                    throw new RuntimeException('boom');
                });
            } catch (RuntimeException) {
                $thrown = true;
            }

            $this->assertTrue($thrown);
            $this->assertSame([['lock', 'server'], ['unlock', 'server']], $locker->events);
        });
    }

    public function testThrowsWhenLockCannotBeAcquired(): void
    {
        $locker = new class implements LockerInterface {
            public int $unlocks = 0;

            public function lock(?string $key = null): bool
            {
                return false;
            }

            public function unlock(?string $key = null): bool
            {
                ++$this->unlocks;

                return true;
            }
        };

        $thrown = null;

        $this->runInCoroutine(function () use (&$thrown, $locker): void {
            $this->requireCoroutine();

            try {
                (new CallSequencer($locker))->run('server', static fn (): string => 'ok');
            } catch (Throwable $e) {
                $thrown = $e;
            }
        });

        $this->assertInstanceOf(AiException::class, $thrown);
        // 没拿到锁就不能解锁，否则会把别的协程持有的锁放掉
        $this->assertSame(0, $locker->unlocks);
    }

    /**
     * 串行器只在协程内启用：先把框架协程运行时绑定到 Runtime，否则协程分支永远测不到.
     * engine=none 下容器没有绑定协程实现，这里直接补上 Swoole 实现.
     */
    protected function requireCoroutine(): void
    {
        if (! Runtime::isCo()) {
            $this->bindSwooleEventLoop();
        }

        if (! Runtime::isCo() && Runtime::getCoroutine() === null) {
            Runtime::setCoroutine(new SwooleCoroutine());
        }

        if (! Runtime::isCo()) {
            $this->markTestSkipped('This test requires a coroutine context, run it with --engine=swoole.');
        }
    }
}
