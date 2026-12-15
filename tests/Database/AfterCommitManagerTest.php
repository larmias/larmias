<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Closure;
use Larmias\Contracts\ContainerInterface;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\DbManager;
use Larmias\Database\Pool\DbProxy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class AfterCommitManagerTest extends TestCase
{
    public function testCallbackWaitsForEveryActiveNamedConnection(): void
    {
        $registeredCallbacks = [];
        $manager = new class($this->createMock(ContainerInterface::class), []) extends DbManager {
            public function addProxy(string $name, ConnectionInterface $proxy): void
            {
                $this->proxies[$name] = $proxy;
            }
        };
        foreach (['primary', 'analytics'] as $name) {
            $proxy = $this->createMock(DbProxy::class);
            $proxy->method('hasActiveTransaction')->willReturn(true);
            $proxy->expects($this->once())
                ->method('afterCommit')
                ->willReturnCallback(function (Closure $callback, ?Closure $onRollback) use (&$registeredCallbacks): bool {
                    $registeredCallbacks[] = [$callback, $onRollback];
                    return true;
                });
            $manager->addProxy($name, $proxy);
        }

        $callbackCalls = 0;
        $this->assertTrue($manager->afterCommit(function () use (&$callbackCalls): void {
            ++$callbackCalls;
        }));
        $this->assertCount(2, $registeredCallbacks);

        $registeredCallbacks[0][0]();
        $this->assertSame(0, $callbackCalls);

        $registeredCallbacks[1][0]();
        $this->assertSame(1, $callbackCalls);
    }

    public function testRollbackOnAnyActiveConnectionCancelsCallback(): void
    {
        $registeredCallbacks = [];
        $manager = new class($this->createMock(ContainerInterface::class), []) extends DbManager {
            public function addProxy(string $name, ConnectionInterface $proxy): void
            {
                $this->proxies[$name] = $proxy;
            }
        };
        foreach (['primary', 'analytics'] as $name) {
            $proxy = $this->createMock(DbProxy::class);
            $proxy->method('hasActiveTransaction')->willReturn(true);
            $proxy->method('afterCommit')->willReturnCallback(function (Closure $callback, ?Closure $onRollback) use (&$registeredCallbacks): bool {
                $registeredCallbacks[] = [$callback, $onRollback];
                return true;
            });
            $manager->addProxy($name, $proxy);
        }

        $callbackCalls = 0;
        $manager->afterCommit(function () use (&$callbackCalls): void {
            ++$callbackCalls;
        });
        $registeredCallbacks[0][1]();
        $registeredCallbacks[1][0]();

        $this->assertSame(0, $callbackCalls);
    }

    public function testCallbackIsNotRegisteredWhenNoConnectionHasAnActiveTransaction(): void
    {
        $manager = new class($this->createMock(ContainerInterface::class), []) extends DbManager {
            public function addProxy(string $name, ConnectionInterface $proxy): void
            {
                $this->proxies[$name] = $proxy;
            }
        };
        $proxy = $this->createMock(DbProxy::class);
        $proxy->method('hasActiveTransaction')->willReturn(false);
        $proxy->expects($this->never())->method('afterCommit');
        $manager->addProxy('primary', $proxy);

        $this->assertFalse($manager->afterCommit(static function (): void {
        }));
    }
}
