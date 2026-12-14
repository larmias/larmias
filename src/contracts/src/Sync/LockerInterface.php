<?php

declare(strict_types=1);

namespace Larmias\Contracts\Sync;

use RuntimeException;

interface LockerInterface
{
    /**
     * 加锁
     * @throws RuntimeException 同一协程重复加锁（不支持的误用）
     */
    public function lock(?string $key = null): bool;

    /**
     * 解锁
     */
    public function unlock(?string $key = null): bool;
}