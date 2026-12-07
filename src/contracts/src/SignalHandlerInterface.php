<?php

declare(strict_types=1);

namespace Larmias\Contracts;

interface SignalHandlerInterface
{
    /**
     * 监听信号
     * @param integer $signal
     * @param callable $func
     * @return bool
     */
    public function onSignal(int $signal, callable $func): bool;

    /**
     * 移除监听信号
     * @param integer $signal
     * @return bool
     */
    public function offSignal(int $signal): bool;

    /**
     * 设置触发闹钟信号
     * @param int $seconds
     * @return bool
     */
    public function alarm(int $seconds): bool;

    /**
     * 是否支持信号
     * @return bool
     */
    public function isSupportSignal(): bool;
}