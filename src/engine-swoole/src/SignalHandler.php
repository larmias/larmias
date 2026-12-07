<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole;

use Larmias\Contracts\SignalHandlerInterface;
use Larmias\Support\System;
use Swoole\Process;

class SignalHandler implements SignalHandlerInterface
{
    /**
     * 监听信号
     * @param int $signal
     * @param callable $func
     * @return bool
     */
    public function onSignal(int $signal, callable $func): bool
    {
        Process::signal($signal, $func);
        return true;
    }

    /**
     * 移除监听信号
     * @param int $signal
     * @return bool
     */
    public function offSignal(int $signal): bool
    {
        Process::signal($signal, fn() => null);
        return true;
    }

    /**
     * 是否支持信号
     * @return bool
     */
    public function isSupportSignal(): bool
    {
        return !System::isWindows();
    }

    public function alarm(int $seconds): bool
    {
        $time = $seconds * 1000000;
        if ($time <= 0) {
            $time = -1;
        }
        return Process::alarm($time);
    }
}