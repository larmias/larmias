<?php

declare(strict_types=1);

namespace LarmiasTest\Pool;

use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Contracts\Pool\PoolException;
use Larmias\Pool\Connection;
use Larmias\Pool\Pool;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class PoolTest extends TestCase
{
    private ContainerInterface $container;

    protected function setUp(): void
    {
        $this->container = ApplicationContext::getContainer();
    }

    public function testGetConnection(): void
    {
        $pool = $this->newPool();

        // 测试从池中获取连接
        $connection = $pool->get();
        $this->assertInstanceOf(ConnectionInterface::class, $connection);

        // 验证连接数
        $this->assertEquals(1, $pool->getConnectionCount());
        $this->assertEquals(0, $pool->getIdleCount());
    }

    public function testGetConnectionWhenPoolExhausted(): void
    {
        $pool = $this->newPool(['min_active' => 0, 'max_active' => 1, 'wait_timeout' => 0.1]);

        // 获取唯一连接
        $pool->get();

        // 尝试获取第二个连接应该抛出异常
        $this->expectException(PoolException::class);
        $pool->get();
    }

    public function testReleaseConnection(): void
    {
        $pool = $this->newPool();
        $connection = $pool->get();

        // 释放连接
        $result = $pool->release($connection);
        $this->assertTrue($result);

        // 验证连接已返回池中
        $this->assertEquals(1, $pool->getIdleCount());
    }

    public function testGetConnectionCount(): void
    {
        $pool = $this->newPool();

        $this->assertEquals(0, $pool->getConnectionCount());

        // 获取连接后连接数不变
        $pool->get();
        $this->assertEquals(1, $pool->getConnectionCount());

        // 创建新连接后连接数增加
        $pool->get();
        $this->assertEquals(2, $pool->getConnectionCount());
    }

    public function testGetIdleCount(): void
    {
        $pool = $this->newPool();
        $this->assertEquals(0, $pool->getIdleCount());

        // 获取连接后空闲数减少
        $connection = $pool->get();
        $this->assertEquals(0, $pool->getIdleCount());

        // 释放连接后空闲数增加
        $pool->release($connection);
        $this->assertEquals(1, $pool->getIdleCount());
    }

    public function testCheckLifetime(): void
    {
        $pool = $this->newPool([
            'max_lifetime' => 1,
            'heartbeat' => 0.0,
        ]);
        $connection = $pool->get();
        $connection->setConnectTime(time() - 2);
        $pool->release($connection);

        $method = new ReflectionMethod($pool, 'checkLifetime');
        $method->invoke($pool);

        $this->assertEquals(0, $pool->getIdleCount());
        $this->assertEquals(0, $pool->getConnectionCount());
    }

    public function testCheckMaxIdleTime(): void
    {
        $pool = $this->newPool([
            'max_idle_time' => 1,
            'min_active' => 0,
            'heartbeat' => 0.0,
        ]);
        $connection = $pool->get();
        $pool->release($connection);
        $connection->setLastActiveTime(time() - 2);

        $method = new ReflectionMethod($pool, 'checkMaxIdleTime');
        $method->invoke($pool);

        $this->assertEquals(0, $pool->getIdleCount());
        $this->assertEquals(0, $pool->getConnectionCount());
    }

    public function testClose()
    {
        $result = $this->newPool()->close();
        $this->assertTrue($result);
    }

    protected function newPool(array $options = []): Pool
    {
        return new class($this->container, array_merge(['min_active' => 1, 'max_active' => 2, 'wait_timeout' => 1.0, 'heartbeat' => 1.0], $options)) extends Pool {
            public function createConnection(): ConnectionInterface
            {
                return new class extends Connection {
                    public function connect(): bool
                    {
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
