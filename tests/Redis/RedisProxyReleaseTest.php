<?php

declare(strict_types=1);

namespace LarmiasTest\Redis;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\Redis\RedisFactoryInterface;
use Larmias\Redis\Pool\RedisConnection;
use Larmias\Redis\Providers\RedisServiceProvider;
use Larmias\Redis\RedisFactory;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use ReflectionClass;
use ReflectionMethod;
use SplObjectStorage;
use Workerman\Coroutine;

#[Group('integration')]
/**
 * 归还前校验连接可用性：断连的连接必须先关闭再归还（P1-10）。
 * @internal
 * @coversNothing
 */
class RedisProxyReleaseTest extends TestCase
{
    protected function setUp(): void
    {
        $container = $this->container();
        (new RedisServiceProvider($container))->register();
        $container->bind(RedisFactoryInterface::class, RedisFactory::class);
        $container->get(ConfigInterface::class)->set('redis.connections.release_test', [
            'host' => '127.0.0.1', 'port' => 6379, 'auth' => null, 'db' => 0,
            'timeout' => 1.0,
            'pool' => ['min_active' => 1, 'max_active' => 2, 'wait_timeout' => 1.0, 'heartbeat' => 0.0],
        ]);
    }

    public function testReleaseClosesDisconnectedConnection(): void
    {
        $proxy = $this->container()->get(RedisFactoryInterface::class)->get('release_test');
        $proxy->ping(); // 协程外预热

        // 构造一个“已断开”的连接替身
        $closed = false;
        $connection = $this->createMock(RedisConnection::class);
        $connection->method('isConnected')->willReturn(false);
        $connection->method('close')->willReturnCallback(function () use (&$closed): bool {
            $closed = true;
            return true;
        });
        $connection->method('release')->willReturn(true);

        // 注入到 borrowedConnections，使 releaseConnection 认为它是本次借出的连接
        $ref = new ReflectionClass($proxy);
        $borrowed = $ref->getProperty('borrowedConnections');
        $borrowed->setValue($proxy, new SplObjectStorage());
        $borrowed->getValue($proxy)->attach($connection);

        $method = new ReflectionMethod($proxy, 'releaseConnection');
        $method->invoke($proxy, $connection);

        $this->assertTrue($closed, '归还前应关闭已断开的连接');
    }

    public function testSynchronousSessionLeavesPoolAvailable(): void
    {
        $proxy = $this->container()->get(RedisFactoryInterface::class)->get('release_test');
        $raw = $proxy->getRaw();
        try {
            $proxy->setDatabase(4);
            $this->assertSame(4, $proxy->getDatabase());
            $this->assertSame(4, $raw->getDbNum());
            $other = $proxy->getConnection();
            try {
                $this->assertSame(0, $other->getDatabase());
            } finally {
                $other->release();
            }
        } finally {
            $proxy->close();
        }
        $this->assertFalse($raw->isConnected());
        $this->assertTrue($proxy->ping());
    }

    public function testRawHandlesAreClosedAtEitherPoolReleaseEntryPoint(): void
    {
        $proxy = $this->container()->get(RedisFactoryInterface::class)->get('release_test');
        $first = $proxy->getConnection();
        $raw = $first->getRaw();
        $first->release();
        $this->assertFalse($raw->isConnected());

        $second = $proxy->getConnection();
        $pipeline = $second->pipeline();
        $second->getPool()->release($second);
        $this->assertFalse($pipeline->isConnected());
        $this->assertTrue($proxy->ping());
    }

    public function testFiberExitReturnsBoundConnection(): void
    {
        $this->requireEngine('workerman');
        $proxy = $this->container()->get(RedisFactoryInterface::class)->get('release_test');
        Coroutine::create(function () use ($proxy) {
            $proxy->watch('larmias:release:watch');
        });
        $connection = $proxy->getConnection();
        $this->assertTrue($connection->ping());
        $connection->release();
    }
}
