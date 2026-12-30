<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot\Stub;

use Larmias\Contracts\Coroutine\CoroutineCallableInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;

/**
 * 协程桩：create() 立即同步执行回调，便于在没有协程运行时的环境下测试 start()。
 */
class FakeCoroutine implements CoroutineInterface
{
    public static int $created = 0;

    public function __construct(private readonly bool $coroutine = true)
    {
    }

    public function create(callable $callable, ...$params): CoroutineCallableInterface
    {
        ++self::$created;

        $callable(...$params);

        return new FakeCoroutineCallable();
    }

    public function id(): int
    {
        return 1;
    }

    public function pid(?int $id = null): int
    {
        return 1;
    }

    public function set(array $config): void
    {
    }

    public function defer(callable $callable): void
    {
    }

    public function yield(mixed $value = null): mixed
    {
        return $value;
    }

    public function resume(int $id, mixed ...$params): mixed
    {
        return null;
    }

    public function isCoroutine(): bool
    {
        return $this->coroutine;
    }

    public function isFiber(): bool
    {
        return false;
    }

    public function isTrueAsync(): bool
    {
        return $this->isCoroutine() && ! $this->isFiber();
    }
}
