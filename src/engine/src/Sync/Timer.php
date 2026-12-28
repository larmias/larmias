<?php

declare(strict_types=1);

namespace Larmias\Engine\Sync;

use Larmias\Contracts\TimerInterface;
use function max;
use function usleep;

/**
 * 同步运行时定时器：只支持阻塞 sleep，无常驻事件循环因此不注册定时任务。
 */
class Timer implements TimerInterface
{
    /**
     * @param int $duration
     * @param callable $func
     * @param array<int|string, mixed> $args
     * @return int
     */
    public function tick(int $duration, callable $func, array $args = []): int
    {
        return 0;
    }

    /**
     * @param int $duration
     * @param callable $func
     * @param array<int|string, mixed> $args
     * @return int
     */
    public function after(int $duration, callable $func, array $args = []): int
    {
        return 0;
    }

    /**
     * @param float $seconds
     * @return void
     */
    public function sleep(float $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }
        usleep(max(1, (int)($seconds * 1000000)));
    }

    /**
     * @param int $timerId
     * @return bool
     */
    public function del(int $timerId): bool
    {
        return true;
    }

    /**
     * @return bool
     */
    public function clear(): bool
    {
        return true;
    }
}
