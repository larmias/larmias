<?php

declare(strict_types=1);

namespace LarmiasTest\Crontab;

use InvalidArgumentException;
use Larmias\Contracts\LockerFactoryInterface;
use Larmias\Contracts\LockerInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Crontab\Crontab;
use Larmias\Crontab\Executor\WorkerExecutor;
use Larmias\Di\Container;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ExecutorTest extends TestCase
{
    protected function setUp(): void
    {
        CrontabExecutorTestHandler::reset();
    }

    public function testHandlerArgsArePassedToMethod(): void
    {
        $executor = $this->makeExecutor();
        $crontab = new Crontab('* * * * *', [CrontabExecutorTestHandler::class, 'handle', ['passed']], 'args');

        $executor->invoke($crontab);

        self::assertSame('passed', CrontabExecutorTestHandler::$result);
        self::assertTrue(CrontabExecutorTestHandler::$finished);
    }

    public function testExceptionIsForwardedToOnException(): void
    {
        $executor = $this->makeExecutor();
        $crontab = new Crontab('* * * * *', [CrontabExecutorTestHandler::class, 'fail'], 'fails');

        $executor->invoke($crontab);

        self::assertInstanceOf(RuntimeException::class, CrontabExecutorTestHandler::$error);
    }

    public function testClassAtMethodHandler(): void
    {
        $executor = $this->makeExecutor();
        $crontab = new Crontab('* * * * *', CrontabExecutorTestHandler::class . '@handle', 'at-method');

        $executor->invoke($crontab);

        self::assertSame('', CrontabExecutorTestHandler::$result);
    }

    public function testClassStringWithoutMethodIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->makeExecutor()->parseHandler(CrontabExecutorTestHandler::class);
    }

    public function testMutexExpiresIsConvertedToMilliseconds(): void
    {
        $executor = $this->makeExecutor();
        $crontab = new Crontab('* * * * *', static fn () => null, 'ttl');

        self::assertSame(3600000, $executor->lockerTtlOf($crontab));
    }

    protected function makeExecutor(): TestableWorkerExecutor
    {
        return new TestableWorkerExecutor(
            new Container(),
            new NullLockerFactory(),
            new NullTimer(),
        );
    }
}

class TestableWorkerExecutor extends WorkerExecutor
{
    public function invoke(Crontab $crontab): void
    {
        ($this->getCallback($crontab))();
    }

    /**
     * @return array{0: object|string, 1: string, 2: array<int|string, mixed>}
     */
    public function parseHandler(mixed $handler): array
    {
        return parent::parseHandler($handler);
    }

    public function lockerTtlOf(Crontab $crontab): int
    {
        return $this->lockerTtl($crontab);
    }
}

class CrontabExecutorTestHandler
{
    public static mixed $result = null;

    public static bool $finished = false;

    public static ?Throwable $error = null;

    public static function reset(): void
    {
        self::$result = null;
        self::$finished = false;
        self::$error = null;
    }

    public function handle(string $value = ''): string
    {
        return $value;
    }

    public function fail(): void
    {
        throw new RuntimeException('boom');
    }

    public function onFinish(Crontab $crontab, mixed $result): void
    {
        self::$result = $result;
        self::$finished = true;
    }

    public function onException(Crontab $crontab, Throwable $e): void
    {
        self::$error = $e;
    }
}

class NullLockerFactory implements LockerFactoryInterface
{
    public function create(string $name, int $ttl): LockerInterface
    {
        return new NullLocker();
    }
}

class NullLocker implements LockerInterface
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

class NullTimer implements TimerInterface
{
    /**
     * @param array<int|string, mixed> $args
     */
    public function tick(int $duration, callable $func, array $args = []): int
    {
        return 1;
    }

    /**
     * @param array<int|string, mixed> $args
     */
    public function after(int $duration, callable $func, array $args = []): int
    {
        return 1;
    }

    public function sleep(float $seconds): void
    {
    }

    public function del(int $timerId): bool
    {
        return true;
    }

    public function clear(): bool
    {
        return true;
    }
}
