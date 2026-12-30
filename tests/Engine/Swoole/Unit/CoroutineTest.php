<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Larmias\Engine\Swoole\Coroutine;
use Larmias\Engine\Swoole\Coroutine\Channel;
use Larmias\Engine\Swoole\Coroutine\CoroutineCallable;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class CoroutineTest extends TestCase
{
    public function testIdAndIsCoroutineOutsideCoroutine(): void
    {
        $coroutine = new Coroutine();
        // 非协程环境下 getCid() 返回 -1
        self::assertSame(-1, $coroutine->id());
        self::assertFalse($coroutine->isCoroutine());
        self::assertFalse($coroutine->isFiber());
        self::assertFalse($coroutine->isTrueAsync());
    }

    public function testIdAndIsCoroutineInsideCoroutine(): void
    {
        \Swoole\Coroutine\run(function () {
            $coroutine = new Coroutine();
            self::assertGreaterThan(0, $coroutine->id());
            self::assertTrue($coroutine->isCoroutine());
            self::assertFalse($coroutine->isFiber());
            self::assertTrue($coroutine->isTrueAsync());
        });
    }

    public function testCreateReturnsCoroutineCallable(): void
    {
        \Swoole\Coroutine\run(function () {
            $coroutine = new Coroutine();
            $callable = $coroutine->create(function ($value) {
                return $value;
            }, 'arg');
            self::assertInstanceOf(CoroutineCallable::class, $callable);
            self::assertGreaterThan(0, $callable->getId());
            \Swoole\Coroutine::sleep(0.01);
        });
    }

    public function testDeferRunsCallback(): void
    {
        $ran = false;
        \Swoole\Coroutine\run(function () use (&$ran) {
            $coroutine = new Coroutine();
            $coroutine->defer(function () use (&$ran) {
                $ran = true;
            });
        });
        self::assertTrue($ran);
    }

    public function testPidThrowsForNonCoroutine(): void
    {
        $coroutine = new Coroutine();
        try {
            $coroutine->pid();
            self::fail('pid() should throw in non-coroutine environment.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Non-Coroutine', $e->getMessage());
        }
    }

    public function testPidThrowsForDestroyedCoroutine(): void
    {
        \Swoole\Coroutine\run(function () {
            $coroutine = new Coroutine();
            try {
                $coroutine->pid(999999);
                self::fail('pid() should throw for destroyed coroutine.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('has been destroyed', $e->getMessage());
            }
        });
    }

    public function testCoroutineCallableGetIdThrowsBeforeExecute(): void
    {
        $callable = new CoroutineCallable();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Coroutine was not be executed');
        $callable->getId();
    }

    public function testChannelCapacityAndPushPop(): void
    {
        \Swoole\Coroutine\run(function () {
            $channel = new Channel(2);
            self::assertSame(2, $channel->capacity());
            self::assertTrue($channel->isEmpty());
            self::assertTrue($channel->push('a'));
            self::assertSame(1, $channel->length());
            self::assertFalse($channel->isEmpty());
            self::assertSame('a', $channel->pop());
            self::assertTrue($channel->isEmpty());
        });
    }

    public function testChannelMinCapacityIsOne(): void
    {
        \Swoole\Coroutine\run(function () {
            $channel = new Channel(0);
            self::assertSame(1, $channel->capacity());
        });
    }

    public function testChannelCloseAndIsClosing(): void
    {
        \Swoole\Coroutine\run(function () {
            $channel = new Channel(1);
            self::assertTrue($channel->isAvailable());
            self::assertFalse($channel->isClosing());
            self::assertTrue($channel->close());
            self::assertTrue($channel->isClosing());
            self::assertFalse($channel->isAvailable());
        });
    }

    public function testChannelUnsupportedMethodsThrow(): void
    {
        \Swoole\Coroutine\run(function () {
            $channel = new Channel(1);
            foreach (['isReadable', 'isWritable'] as $method) {
                try {
                    $channel->{$method}();
                    self::fail($method . ' should throw.');
                } catch (RuntimeException $e) {
                    self::assertSame('Not supported.', $e->getMessage());
                }
            }
        });
    }
}
