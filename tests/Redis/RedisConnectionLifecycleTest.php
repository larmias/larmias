<?php

declare(strict_types=1);

namespace LarmiasTest\Redis;

use Larmias\Redis\Pool\RedisConnection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Redis;
use RedisException;

#[Group('integration')]
/**
 * RedisConnection 生命周期回归：getRaw 未连接时不抛 Error，connect 失败不泄漏 socket。
 * @internal
 * @coversNothing
 */
class RedisConnectionLifecycleTest extends TestCase
{
    /**
     * 未连接时 getRaw 返回 null，而不是访问未初始化属性抛 Error（P1-6）。
     */
    public function testGetRawReturnsNullWhenNotConnected(): void
    {
        $connection = new RedisConnection();
        $this->assertNull($connection->getRaw());

        // 连接后应返回原生对象
        $connection = new RedisConnection(['host' => '127.0.0.1', 'port' => 6379, 'timeout' => 1.0]);
        $connection->connect();
        $this->assertInstanceOf(Redis::class, $connection->getRaw());

        // 关闭后再次读取也应返回 null
        $connection->close();
        $this->assertNull($connection->getRaw());
    }

    /**
     * connect() 在建连后初始化失败（auth 抛异常）时必须关闭 socket，避免连接泄漏（P1-7）。
     */
    public function testConnectClosesSocketWhenInitFails(): void
    {
        $closed = false;
        $raw = $this->createMock(Redis::class);
        $raw->method('connect')->willReturn(true);
        $raw->method('setOption')->willReturn(true);
        $raw->expects($this->once())->method('auth')->willThrowException(new RedisException('AUTH failed'));
        $raw->expects($this->once())->method('close')->willReturnCallback(function () use (&$closed): bool {
            $closed = true;
            return true;
        });

        $connection = new class(['host' => '127.0.0.1', 'port' => 6379, 'auth' => 'bad', 'timeout' => 1.0], $raw) extends RedisConnection {
            public function __construct(array $config, private Redis $injected)
            {
                parent::__construct($config);
            }

            protected function createRedis(string $host, int $port, float $timeout): Redis
            {
                return $this->injected;
            }
        };

        try {
            $connection->connect();
            $this->fail('connect 应在 auth 失败时抛出异常');
        } catch (RedisException $e) {
            $this->assertSame('AUTH failed', $e->getMessage());
        }

        $this->assertTrue($closed, '初始化失败时必须关闭已建立的 socket');
        $this->assertNull($connection->getRaw(), '连接失败后不应保留原生对象');
    }

    /**
     * connect 后 database 必须同步到配置库；重连到 db=0 时不能残留旧的库号（P1-8）。
     */
    public function testConnectAndReconnectSyncDatabase(): void
    {
        $connection = new RedisConnection(['host' => '127.0.0.1', 'port' => 6379, 'db' => 5, 'timeout' => 1.0]);
        $connection->connect();
        $this->assertSame(5, $connection->getDatabase());

        // 模拟先切到别的库，再重连回配置库 5
        $connection->select(9);
        $this->assertSame(9, $connection->getDatabase());
        $connection->reconnect();
        $this->assertSame(5, $connection->getDatabase(), '重连后应恢复到配置库 5');
        $connection->close();
    }

    /**
     * read_timeout 配置项必须通过 OPT_READ_TIMEOUT 生效（P1-9）。
     */
    public function testReadTimeoutIsApplied(): void
    {
        $applied = null;
        $raw = $this->createMock(Redis::class);
        $raw->method('connect')->willReturn(true);
        $raw->method('setOption')->willReturnCallback(function (int $option, mixed $value) use (&$applied): bool {
            if ($option === Redis::OPT_READ_TIMEOUT) {
                $applied = $value;
            }
            return true;
        });

        $connection = new class(['host' => '127.0.0.1', 'port' => 6379, 'read_timeout' => 2.5], $raw) extends RedisConnection {
            public function __construct(array $config, private Redis $injected)
            {
                parent::__construct($config);
            }

            protected function createRedis(string $host, int $port, float $timeout): Redis
            {
                return $this->injected;
            }
        };

        $connection->connect();
        $this->assertSame(2.5, $applied, 'read_timeout 应通过 OPT_READ_TIMEOUT 设置');
    }

    public function testResetRestoresDatabaseAfterDiscardingQueuedCommands(): void
    {
        $connection = new RedisConnection();
        $connection->connect();
        foreach ([Redis::MULTI, Redis::PIPELINE] as $mode) {
            $connection->select(4);
            $connection->multi($mode);
            $connection->unwatch();
            $this->assertTrue($connection->reset());
            $this->assertSame(Redis::ATOMIC, $connection->getMode());
            $this->assertSame(0, $connection->getDbNum());
        }
    }

    public function testRejectedSelectPreservesPreviousDatabase(): void
    {
        $connection = new RedisConnection();
        $connection->connect();
        $connection->select(4);
        $this->assertFalse($connection->select(99999));
        $this->assertSame(4, $connection->getDatabase());
    }

    public function testRejectedConfiguredDatabaseFailsInitialization(): void
    {
        $connection = new RedisConnection(['db' => 99999]);
        $this->expectException(RedisException::class);
        try {
            $connection->connect();
        } finally {
            $this->assertNull($connection->getRaw());
        }
    }
}
