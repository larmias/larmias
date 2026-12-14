<?php

declare(strict_types=1);

namespace LarmiasTest\Coroutine;

use Larmias\Contracts\Sync\WaitTimeoutException;
use Larmias\Coroutine\Sync\WaitGroup;
use Larmias\Engine\Timer;
use Larmias\Testing\Engine;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

use function Larmias\Coroutine\go;
use function Larmias\Coroutine\once;
use function Larmias\Coroutine\parallel;
use function Larmias\Coroutine\wait;

/**
 * @internal
 * @coversNothing
 */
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
                        $events[] = "start-{$id}";
                        Timer::sleep(0.01);
                        $events[] = "end-{$id}";
                    } finally {
                        $locker->unlock();
                    }
                };
            }
            parallel($tasks);
            self::assertSame(['start-1', 'end-1', 'start-2', 'end-2', 'start-3', 'end-3'], $events);
        });
    }

    public function testUnlockWithoutLockReturnsFalse(): void
    {
        $this->runInCoroutine(function (): void {
            $locker = $this->newLocker();
            self::assertFalse($locker->unlock('missing-key'));
        });
    }

    public function testUnlockRequiresOwner(): void
    {
        $this->runInCoroutine(function (): void {
            $locker = $this->newLocker();
            self::assertTrue($locker->lock('owner-key'));

            $other = true;
            go(function () use ($locker, &$other): void {
                $other = $locker->unlock('owner-key');
            });

            self::assertFalse($other);
            self::assertTrue($locker->unlock('owner-key'));
            self::assertFalse($locker->unlock('owner-key'));
        });
    }

    public function testLockIsNotReentrant(): void
    {
        $this->runInCoroutine(function (): void {
            $locker = $this->newLocker();
            $locker->lock('reentrant-key');

            $thrown = false;
            try {
                $locker->lock('reentrant-key');
            } catch (RuntimeException) {
                $thrown = true;
            } finally {
                $locker->unlock('reentrant-key');
            }

            self::assertTrue($thrown);
        });
    }

    public function testWaitGroup(): void
    {
        $this->runInCoroutine(function (): void {
            $wg = new WaitGroup();
            $done = 0;
            $wg->add(2);

            go(function () use ($wg, &$done): void {
                Timer::sleep(0.01);
                ++$done;
                $wg->done();
            });

            go(function () use ($wg, &$done): void {
                Timer::sleep(0.02);
                ++$done;
                $wg->done();
            });

            self::assertTrue($wg->wait(1.0));
            self::assertSame(2, $done);
            self::assertSame(0, $wg->count());
        });
    }

    public function testWaitGroupTimeoutAndReuse(): void
    {
        if (Engine::name() === 'workerman') {
            $this->markTestSkipped('Workerman channel timeout requires a running Worker.');
        }

        $this->runInCoroutine(function (): void {
            $wg = new WaitGroup();
            $wg->add(1);
            self::assertFalse($wg->wait(0.01));
            $wg->done();

            $wg->add(1);
            go(function () use ($wg): void {
                Timer::sleep(0.01);
                $wg->done();
            });
            self::assertTrue($wg->wait(1.0));
        });
    }

    public function testWaiterReturnsValue(): void
    {
        $this->runInCoroutine(function (): void {
            self::assertSame(42, wait(static fn (): int => 42));
            self::assertFalse(wait(static fn (): bool => false));
            self::assertNull(wait(static fn () => null));
        });
    }

    public function testWaiterRethrowsException(): void
    {
        $this->runInCoroutine(function (): void {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('boom');
            wait(static function (): void {
                throw new RuntimeException('boom');
            });
        });
    }

    public function testWaiterTimeout(): void
    {
        if (Engine::name() === 'workerman') {
            $this->markTestSkipped('Workerman channel timeout requires a running Worker.');
        }

        $this->runInCoroutine(function (): void {
            $this->expectException(WaitTimeoutException::class);
            wait(static function (): void {
                Timer::sleep(0.1);
            }, 0.01);
        });
    }

    public function testOnceWithKey(): void
    {
        $this->runInCoroutine(function (): void {
            $count = 0;
            self::assertTrue(once(static function () use (&$count): void {
                ++$count;
            }, 'once-key-a'));
            self::assertFalse(once(static function () use (&$count): void {
                ++$count;
            }, 'once-key-a'));
            self::assertSame(1, $count);
        });
    }

    public function testOnceDefaultKeyIsPerCallable(): void
    {
        $this->runInCoroutine(function (): void {
            $count = 0;
            self::assertTrue(once(static function () use (&$count): void {
                ++$count;
            }));
            self::assertTrue(once(static function () use (&$count): void {
                ++$count;
            }));
            self::assertSame(2, $count);
        });
    }
}
