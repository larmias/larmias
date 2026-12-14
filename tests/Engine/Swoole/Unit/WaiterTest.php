<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Larmias\Engine\Swoole\Coroutine\Waiter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class WaiterTest extends TestCase
{
    public function testTaskExceptionGoesToErrorHandlerAndWaitCompletes(): void
    {
        $messages = [];
        $finished = false;

        \Swoole\Coroutine\run(function () use (&$messages, &$finished) {
            $waiter = new Waiter(1);
            $waiter->setErrorHandler(function (Throwable $e) use (&$messages) {
                $messages[] = $e->getMessage();
            });

            $waiter->add(function () {
                throw new RuntimeException('handler boom');
            });
            $waiter->add(function () use (&$finished) {
                $finished = true;
            });

            $waiter->done();
            $waiter->wait();
        });

        self::assertSame(['handler boom'], $messages);
        self::assertTrue($finished);
    }

    public function testSetErrorHandlerReturnsSelf(): void
    {
        $waiter = null;

        \Swoole\Coroutine\run(function () use (&$waiter) {
            $waiter = new Waiter(1);
            self::assertSame($waiter, $waiter->setErrorHandler(fn () => null));
            $waiter->done();
            $waiter->wait();
        });
    }

    public function testTrackRunsInlineAndIsAwaited(): void
    {
        $finished = false;

        \Swoole\Coroutine\run(function () use (&$finished) {
            $waiter = new Waiter(1);
            $waiter->track(function () use (&$finished) {
                $finished = true;
            });
            self::assertTrue($finished);
            $waiter->done();
            $waiter->wait();
        });

        self::assertTrue($finished);
    }

    public function testAddAfterDoneRunsInlineWithoutError(): void
    {
        $ran = false;

        \Swoole\Coroutine\run(function () use (&$ran) {
            $waiter = new Waiter(1);
            $waiter->done();
            $waiter->add(function () use (&$ran) {
                $ran = true;
            });
            $waiter->wait();
        });

        self::assertTrue($ran);
    }

    public function testTrackExceptionGoesToErrorHandler(): void
    {
        $messages = [];

        \Swoole\Coroutine\run(function () use (&$messages) {
            $waiter = new Waiter(1);
            $waiter->setErrorHandler(function (Throwable $e) use (&$messages) {
                $messages[] = $e->getMessage();
            });
            $waiter->track(function () {
                throw new RuntimeException('track boom');
            });
            $waiter->done();
            $waiter->wait();
        });

        self::assertSame(['track boom'], $messages);
    }
}
