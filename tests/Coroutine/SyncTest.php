<?php

declare(strict_types=1);

namespace LarmiasTest\Coroutine;

use Larmias\Engine\Timer;
use PHPUnit\Framework\Attributes\Group;
use function Larmias\Coroutine\parallel;

#[Group('engine')]
class SyncTest extends TestCase
{
    public function testLock(): void
    {
        $this->runInCoroutine(function (): void {
            $locker = $this->newLocker();
            $events = [];
            $tasks = [];
            foreach ([1, 2, 3] as $id) {
                $tasks[] = static function () use ($locker, &$events, $id): void {
                    $locker->lock();
                    try {
                        $events[] = "start-$id";
                        Timer::sleep(0.01);
                        $events[] = "end-$id";
                    } finally {
                        $locker->unlock();
                    }
                };
            }
            parallel($tasks);
            self::assertSame(['start-1', 'end-1', 'start-2', 'end-2', 'start-3', 'end-3'], $events);
        });
    }
}
