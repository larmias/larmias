<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Larmias\Engine\Swoole\EventLoop;
use LarmiasTest\Engine\Swoole\Unit\Support\SocketPair;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

#[Group('engine')]
/**
 * EventLoop 单元测试。
 *
 * 事件注册/移除/覆盖等纯逻辑在本环境可稳定验证；
 * 真实事件分发依赖 safeCall -> Coroutine::create，在 Windows + Swoole 6.3 下
 * 与 PHPUnit 的协程运行时嵌套会导致调度器挂起，故这类用例跳过
 * （其分派逻辑已在 swoole6 CLI 环境验证）。
 * @internal
 * @coversNothing
 */
class EventLoopTest extends TestCase
{
    public function testOnOffReadableTracksState(): void
    {
        $el = new EventLoop();
        [$read] = $this->makeSocketPair();

        self::assertTrue($el->onReadable($read, fn () => null));
        self::assertTrue($el->offReadable($read));
        // 重复移除返回 false
        self::assertFalse($el->offReadable($read));
    }

    public function testOnOffWritableTracksState(): void
    {
        $el = new EventLoop();
        [$read] = $this->makeSocketPair();

        self::assertTrue($el->onWritable($read, fn () => null));
        self::assertTrue($el->offWritable($read));
        self::assertFalse($el->offWritable($read));
    }

    public function testReadAndWriteCanCoexistOnSameFd(): void
    {
        $el = new EventLoop();
        [$read] = $this->makeSocketPair();

        self::assertTrue($el->onReadable($read, fn () => null));
        self::assertTrue($el->onWritable($read, fn () => null));

        // 移除读不应影响写，移除写返回 true
        self::assertTrue($el->offReadable($read));
        self::assertTrue($el->offWritable($read));
    }

    public function testStopIsIdempotent(): void
    {
        $el = new EventLoop();
        $el->stop();
        $el->stop();
        self::assertTrue($el->isStopping());
    }

    public function testIsStoppingInitiallyFalse(): void
    {
        $el = new EventLoop();
        self::assertFalse($el->isStopping());
    }

    public function testErrorHandlerAccessor(): void
    {
        $el = new EventLoop();
        $handler = function ($e) {
        };
        $el->setErrorHandler($handler);

        $ref = new ReflectionProperty($el, 'errorHandler');
        self::assertSame($handler, $ref->getValue($el));
    }

    /**
     * @return array{0: resource, 1: resource}
     */
    private function makeSocketPair(): array
    {
        return SocketPair::make();
    }
}
