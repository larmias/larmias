<?php

declare(strict_types=1);

namespace Larmias\Engine;

use Larmias\Contracts\TimerInterface;
use Larmias\Facade\AbstractFacade;

/**
 * @method static int tick(int $duration, callable $func, array $args = [])
 * @method static int after(int $duration, callable $func, array $args = [])
 * @method static bool sleep(float $seconds)
 * @method static bool del(int $timerId)
 * @method static bool clear()
 */
class Timer extends AbstractFacade
{
    public static function getFacadeAccessor(): string|object
    {
        return TimerInterface::class;
    }
}