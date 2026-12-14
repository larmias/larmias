<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole;

use Swoole\Coroutine\Channel;

class ProcessManager
{
    /**
     * @var bool
     */
    protected static bool $running = true;

    /**
     * 停止信号通道，setRunning(false) 时关闭以唤醒等待方
     * @var Channel|null
     */
    protected static ?Channel $stopChannel = null;

    /**
     * @var bool
     */
    protected static bool $stopClosed = false;

    /**
     * @param bool $running
     * @return void
     */
    public static function setRunning(bool $running): void
    {
        static::$running = $running;
        if ($running) {
            if (static::$stopClosed) {
                static::$stopChannel = null;
                static::$stopClosed = false;
            }
            return;
        }

        if (!static::$stopClosed) {
            static::$stopClosed = true;
            static::stopChannel()->close();
        }
    }

    /**
     * @return bool
     */
    public static function isRunning(): bool
    {
        return static::$running;
    }

    /**
     * @return Channel
     */
    public static function stopChannel(): Channel
    {
        return static::$stopChannel ??= new Channel(1);
    }
}
