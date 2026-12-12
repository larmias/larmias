<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Larmias\Contracts\Sync\LockerInterface;

/**
 * 记录加锁顺序的锁替身。
 */
class FakeLocker implements LockerInterface
{
    /**
     * @var array<int, array{0: string, 1: string}>
     */
    public array $events = [];

    public function lock(?string $key = null): bool
    {
        $this->events[] = ['lock', (string) $key];

        return true;
    }

    public function unlock(?string $key = null): bool
    {
        $this->events[] = ['unlock', (string) $key];

        return true;
    }
}
