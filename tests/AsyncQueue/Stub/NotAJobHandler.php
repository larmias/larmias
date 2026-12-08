<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Stub;

/**
 * 没有实现 JobHandlerInterface 的普通类。
 */
class NotAJobHandler
{
    public function handle(): void
    {
    }
}
