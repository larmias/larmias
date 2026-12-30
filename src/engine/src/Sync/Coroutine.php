<?php

declare(strict_types=1);

namespace Larmias\Engine\Sync;

use Larmias\Contracts\Coroutine\CoroutineCallableInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use function getmypid;

/**
 * 同步运行时协程实现：不依赖 Swoole/Workerman 协程调度，回调立即执行。
 */
class Coroutine implements CoroutineInterface
{
    /**
     * @param callable $callable
     * @param mixed ...$params
     * @return CoroutineCallableInterface
     */
    public function create(callable $callable, ...$params): CoroutineCallableInterface
    {
        $callable(...$params);
        return new CoroutineCallable();
    }

    /**
     * @return int
     */
    public function id(): int
    {
        return 0;
    }

    /**
     * @param int|null $id
     * @return int
     */
    public function pid(?int $id = null): int
    {
        return (int)getmypid();
    }

    /**
     * @param array<int|string, mixed> $config
     * @return void
     */
    public function set(array $config): void
    {
    }

    /**
     * @param callable $callable
     * @return void
     */
    public function defer(callable $callable): void
    {
        $callable();
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    public function yield(mixed $value = null): mixed
    {
        return $value;
    }

    /**
     * @param int $id
     * @param mixed ...$params
     * @return mixed
     */
    public function resume(int $id, mixed ...$params): mixed
    {
        return null;
    }

    /**
     * @return bool
     */
    public function isCoroutine(): bool
    {
        return false;
    }

    /**
     * @return bool
     */
    public function isFiber(): bool
    {
        return false;
    }

    /**
     * @return bool
     */
    public function isTrueAsync(): bool
    {
        return false;
    }
}
