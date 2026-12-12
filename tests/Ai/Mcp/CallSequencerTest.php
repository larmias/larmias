<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Mcp\Client\Support\CallSequencer;
use Larmias\Client\Runtime;
use LarmiasTest\Ai\Fixtures\FakeLocker;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

#[Group('unit')]
/**
 * 同一 MCP 会话的请求串行器。
 *
 * @internal
 * @coversNothing
 */
class CallSequencerTest extends TestCase
{
    public function testRunsCallbackWithoutLocker(): void
    {
        $this->runInCoroutine(function (): void {
            $this->assertSame('ok', (new CallSequencer())->run('server', static fn (): string => 'ok'));
        });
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

    /**
     * 串行器只在协程内启用，非协程上下文（--engine=none）没有并发可言。
     */
    protected function requireCoroutine(): void
    {
        if (! Runtime::isCo()) {
            $this->markTestSkipped('This test requires a coroutine context, run it with --engine=swoole.');
        }
    }
}
