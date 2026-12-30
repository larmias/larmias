<?php

declare(strict_types=1);

namespace LarmiasTest\SharedMemory;

use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\Sync\LockerInterface as CoLockerInterface;
use Larmias\SharedMemory\Locker;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class LockerTest extends TestCase
{
    public function testReentrantLockOnlyLocksOnce(): void
    {
        $depth = 0;
        $context = $this->createMock(ContextInterface::class);
        $context->method('get')->willReturnCallback(
            function (string $id, mixed $default = null) use (&$depth): mixed {
                return $depth > 0 ? $depth : $default;
            }
        );
        $context->method('set')->willReturnCallback(function (string $id, mixed $value) use (&$depth): mixed {
            $depth = (int)$value;
            return $value;
        });

        $coLocker = $this->createMock(CoLockerInterface::class);
        $coLocker->expects($this->once())->method('lock');
        $coLocker->expects($this->once())->method('unlock');

        $coroutine = $this->createMock(CoroutineInterface::class);
        $coroutine->method('isTrueAsync')->willReturn(true);

        $locker = new Locker($context, $coLocker, $coroutine);
        $result = $locker->tryLock(fn() => $locker->tryLock(fn() => 'ok'));

        $this->assertSame('ok', $result);
        $this->assertSame(0, $depth);
    }
}
