<?php

declare(strict_types=1);

namespace LarmiasTest\Pool;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Contracts\Pool\PoolException;
use Larmias\Pool\Connection;
use Larmias\Pool\Pool;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use Swoole\Coroutine;
use Swoole\Coroutine as SwooleCoroutine;
use Throwable;

/**
 * 连接池运行模式切换、并发建连与幂等归还回归。
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class PoolCoroutineTest extends TestCase
{
    public function testPoolCreatedOutsideCanBeUpgradedInCoroutine(): void
    {
        $this->requireEngine('swoole');
        $pool = $this->makePool(['min_active' => 1, 'max_active' => 3, 'wait_timeout' => 0.2]);
        $syncConnection = $pool->get();
        $pool->release($syncConnection);

        $coroutineConnections = [];
        $this->runInCoroutine(function () use ($pool, &$coroutineConnections): void {
            $first = $pool->get();
            $second = $pool->get();
            $coroutineConnections = [$first, $second];
            $this->assertNotSame($first, $second);
            $this->assertTrue($first instanceof Connection && $first->isCoroutineIo());
            $this->assertTrue($second instanceof Connection && $second->isCoroutineIo());
            $this->assertSame(3, $pool->getConnectionCount());

            try {
                $pool->get();
                $this->fail('达到 max_active 后应抛出 PoolException');
            } catch (PoolException) {
            }

            $pool->release($first);
            $pool->release($second);
            $this->assertSame(3, $pool->getIdleCount());
        });

        // 协程外仍可从同步通道取回最初创建的阻塞连接
        $out = $pool->get();
        $this->assertSame($syncConnection, $out);
        $this->assertTrue($out instanceof Connection && ! $out->isCoroutineIo());
        $pool->release($out);
    }

    public function testPoolCreatedInCoroutineCanBeUsedOutside(): void
    {
        $this->requireEngine('swoole');
        $pool = $this->makePool(['min_active' => 0, 'max_active' => 2, 'wait_timeout' => 0.2]);
        $coroutineConnection = null;
        $this->runInCoroutine(function () use ($pool, &$coroutineConnection): void {
            $coroutineConnection = $pool->get();
            $this->assertTrue($coroutineConnection instanceof Connection && $coroutineConnection->isCoroutineIo());
            $pool->release($coroutineConnection);
            $this->assertSame(1, $pool->getIdleCount());
        });

        $outside = $pool->get();
        $this->assertNotSame($coroutineConnection, $outside);
        $this->assertTrue($outside instanceof Connection && ! $outside->isCoroutineIo());
        $pool->release($outside);
        $this->assertSame(2, $pool->getIdleCount());
    }

    public function testConcurrentConnectDoesNotExceedMaxActive(): void
    {
        $this->requireEngine('swoole');
        if (! extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension is required for the connect race test.');
        }

        $created = 0;
        $pool = $this->makePool([
            'min_active' => 0,
            'max_active' => 2,
            'wait_timeout' => 1.0,
        ], $created, true);

        $this->runInCoroutine(function () use ($pool): void {
            if (SwooleCoroutine::getCid() < 0) {
                $this->markTestSkipped('Swoole coroutine context is required for the connect race test.');
            }
            $connections = [];
            $errors = [];
            for ($i = 0; $i < 4; ++$i) {
                SwooleCoroutine::create(function () use ($pool, &$connections, &$errors): void {
                    try {
                        $connection = $pool->get();
                        SwooleCoroutine::sleep(0.1);
                        $connections[] = $connection;
                        $pool->release($connection);
                    } catch (Throwable $e) {
                        $errors[] = $e;
                    }
                });
            }
            SwooleCoroutine::sleep(0.3);
            if ($errors !== []) {
                throw $errors[0];
            }
            $this->assertSame(2, $pool->getConnectionCount());
            $this->assertCount(4, $connections);
            foreach ($connections as $connection) {
                $this->assertInstanceOf(ConnectionInterface::class, $connection);
            }
        });

        $this->assertSame(2, $created, '并发建连时创建的连接数不应突破 max_active');
    }

    public function testReleaseIsIdempotent(): void
    {
        $pool = $this->makePool(['min_active' => 0, 'max_active' => 2, 'wait_timeout' => 0.05]);
        $first = $pool->get();
        $pool->release($first);
        $pool->release($first);

        $this->assertSame(1, $pool->getIdleCount());
        $this->assertSame(1, $pool->getConnectionCount());

        $second = $pool->get();
        $third = $pool->get();
        $this->assertSame($first, $second);
        $this->assertNotSame($second, $third);
        $this->assertSame(2, $pool->getConnectionCount());

        $pool->release($second);
        $pool->release($third);
    }

    public function testSynchronousExhaustionThrowsPoolException(): void
    {
        $pool = $this->makePool(['min_active' => 0, 'max_active' => 2, 'wait_timeout' => 0.05]);
        $first = $pool->get();
        $second = $pool->get();
        $this->assertNotSame($first, $second);

        $this->expectException(PoolException::class);
        $pool->get();
    }

    private function makePool(array $options = [], int &$created = 0, bool $connectDelay = false): Pool
    {
        $merged = array_merge([
            'min_active' => 0,
            'max_active' => 2,
            'wait_timeout' => 0.2,
            'max_idle_time' => 60.0,
            'max_lifetime' => 0.0,
            'heartbeat' => 0.0,
        ], $options);

        return new class($this->container(), $merged, $created, $connectDelay) extends Pool {
            public function __construct(
                ContainerInterface $container,
                array $options,
                private int &$created,
                private bool $connectDelay
            ) {
                parent::__construct($container, $options);
            }

            public function createConnection(): ConnectionInterface
            {
                ++$this->created;
                $connectDelay = $this->connectDelay;
                return new class($connectDelay) extends Connection {
                    public function __construct(private bool $connectDelay)
                    {
                    }

                    public function connect(): bool
                    {
                        if ($this->connectDelay && Coroutine::getCid() > 0) {
                            Coroutine::sleep(0.05);
                        }
                        return true;
                    }

                    public function isConnected(): bool
                    {
                        return true;
                    }

                    public function close(): bool
                    {
                        return true;
                    }
                };
            }
        };
    }
}
