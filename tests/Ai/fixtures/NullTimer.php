<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Larmias\Contracts\TimerInterface;

/**
 * 无操作的定时器，供没有引擎的测试环境构造连接池。
 */
class NullTimer implements TimerInterface
{
    public function tick(int $duration, callable $func, array $args = []): int
    {
        return 0;
    }

    public function after(int $duration, callable $func, array $args = []): int
    {
        return 0;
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
