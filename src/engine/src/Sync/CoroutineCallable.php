<?php

declare(strict_types=1);

namespace Larmias\Engine\Sync;

use Larmias\Contracts\Coroutine\CoroutineCallableInterface;

/**
 * 同步协程执行句柄：固定返回协程 id 0。
 */
class CoroutineCallable implements CoroutineCallableInterface
{
    /**
     * @param callable $callable
     * @param mixed ...$params
     * @return CoroutineCallableInterface
     */
    public function execute(callable $callable, ...$params): CoroutineCallableInterface
    {
        $callable(...$params);
        return $this;
    }

    /**
     * @return int
     */
    public function getId(): int
    {
        return 0;
    }
}
