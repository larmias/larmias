<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Larmias\Engine\Swoole\SignalHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Swoole\Process;

#[Group('engine')]
/**
 * SignalHandler 依赖 Swoole\Process 与 POSIX 信号常量，属于多进程/信号范畴。
 * 本轮测试聚焦 CoWorkerScheduler 协程调度，且本地 Windows 环境不提供这些符号，
 * 故整类跳过。
 * @internal
 * @coversNothing
 */
class SignalHandlerTest extends TestCase
{
    protected function setUp(): void
    {
        if (! class_exists(Process::class) || ! defined('SIGUSR1')) {
            self::markTestSkipped('SignalHandler 依赖多进程/POSIX 信号，本轮不测试。');
        }
    }

    public function testIsSupportSignalReturnsBool(): void
    {
        $handler = new SignalHandler();
        self::assertIsBool($handler->isSupportSignal());
    }

    public function testZeroSecondsCancelsAlarm(): void
    {
        $handler = new SignalHandler();
        // seconds=0 => time=0 => 内部转成 -1 (取消 alarm)，应返回 true
        self::assertTrue($handler->alarm(0));
    }

    public function testNegativeSecondsCancelsAlarm(): void
    {
        $handler = new SignalHandler();
        self::assertTrue($handler->alarm(-5));
    }

    public function testOnSignalAndOffSignalReturnTrue(): void
    {
        $handler = new SignalHandler();
        self::assertTrue($handler->onSignal(SIGUSR1, fn () => null));
        self::assertTrue($handler->offSignal(SIGUSR1));
    }
}
