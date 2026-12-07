<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole;

use Closure;

class ProcessManager
{
    /**
     * @var bool
     */
    protected static bool $running = true;

    /**
     * @var Closure|null
     */
    protected static ?Closure $endHandler = null;

    /**
     * @param bool $running
     * @return void
     */
    public static function setRunning(bool $running): void
    {
        static::$running = $running;
    }

    /**
     * @return bool
     */
    public static function isRunning(): bool
    {
        return static::$running;
    }

    /**
     * @param Closure $endHandler
     * @return void
     */
    public static function setEndHandler(Closure $endHandler): void
    {
        static::$endHandler = $endHandler;
    }

    /**
     * @return void
     */
    public static function end(): void
    {
        if (static::$endHandler) {
            call_user_func(static::$endHandler);
        }
    }
}