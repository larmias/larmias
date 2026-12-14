<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole;

use Larmias\Contracts\TimerInterface;
use Swoole\Coroutine;
use Swoole\Coroutine\System;
use Swoole\Timer as SwooleTimer;
use function array_search;
use function count;
use function max;

class Timer implements TimerInterface
{
    /**
     * 所有实例中尚未触发的定时器数量
     * @var int
     */
    protected static int $activeCount = 0;

    /**
     * @var int[]
     */
    protected array $timeIds = [];

    /**
     * 毫秒定时器间隔触发
     * @param int $duration
     * @param callable $func
     * @param array $args
     * @return int
     */
    public function tick(int $duration, callable $func, array $args = []): int
    {
        $timerId = (int)SwooleTimer::tick($duration, $func, $args);
        $this->track($timerId);
        return $timerId;
    }

    /**
     * 毫秒定时器延时触发
     * @param int $duration
     * @param callable $func
     * @param array $args
     * @return int
     */
    public function after(int $duration, callable $func, array $args = []): int
    {
        $timerId = 0;
        $timerId = (int)SwooleTimer::after($duration, function (...$callbackArgs) use ($func, &$timerId): void {
            $this->untrack($timerId);
            $func(...$callbackArgs);
        }, $args);
        $this->track($timerId);
        return $timerId;
    }

    /**
     * @param float $seconds
     * @return void
     */
    public function sleep(float $seconds): void
    {
        if (Coroutine::getCid() < 0) {
            usleep(max(1, (int)($seconds * 1000000)));
            return;
        }
        System::sleep(max(0.001, $seconds));
    }

    /**
     * 删除定时器
     * @param int $timerId
     * @return bool
     */
    public function del(int $timerId): bool
    {
        $result = SwooleTimer::clear($timerId);
        $this->untrack($timerId);
        return $result;
    }

    /**
     * 清空定时器
     * @return bool
     */
    public function clear(): bool
    {
        foreach ($this->timeIds as $timeId) {
            SwooleTimer::clear($timeId);
        }
        static::$activeCount = max(0, static::$activeCount - count($this->timeIds));
        $this->timeIds = [];
        return true;
    }

    /**
     * 尚未触发的用户定时器数量
     * @return int
     */
    public static function getActiveCount(): int
    {
        return static::$activeCount;
    }

    /**
     * @param int $timerId
     * @return void
     */
    protected function track(int $timerId): void
    {
        if ($timerId <= 0) {
            return;
        }
        $this->timeIds[] = $timerId;
        ++static::$activeCount;
    }

    /**
     * @param int $timerId
     * @return void
     */
    protected function untrack(int $timerId): void
    {
        $index = array_search($timerId, $this->timeIds, true);
        if ($index === false) {
            return;
        }
        unset($this->timeIds[$index]);
        static::$activeCount = max(0, static::$activeCount - 1);
    }
}
