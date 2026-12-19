<?php

declare(strict_types=1);

namespace LarmiasTest\Redis;

use InvalidArgumentException;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Redis\RedisFactoryInterface;
use Larmias\Redis\Pool\RedisConnection;
use Larmias\Redis\Providers\RedisServiceProvider;
use Larmias\Redis\RedisFactory;
use Larmias\Redis\RedisProxy;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use Redis;
use ReflectionClass;
use ReflectionMethod;
use SplObjectStorage;
use stdClass;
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
        $storage = $borrowed->getValue($proxy);
        $storage[$connection] = new stdClass();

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
        $this->assertTrue($pipeline->isConnected(), 'pipeline() 返回的是链式调用的 phpredis 自身，不应视为句柄暴露');
        $third = $proxy->getConnection();
        $this->assertSame(Redis::ATOMIC, $third->getMode(), '再次借出时应清理残留的管道状态');
        $third->release();
        $this->assertTrue($proxy->ping());
    }

    public function testFiberExitReturnsBoundConnection(): void
    {
        $this->requireEngine('workerman');
        $proxy = $this->container()->get(RedisFactoryInterface::class)->get('release_test');
        $connection = $proxy->getConnection();
        $pool = $connection->getPool();
        $connection->release();
        $countBefore = $pool->getConnectionCount();
        $idleBefore = $pool->getIdleCount();
        Coroutine::create(function () use ($proxy) {
            $proxy->watch('larmias:release:watch');
        });
        $this->assertSame($countBefore, $pool->getConnectionCount(), '会话结束后应归还连接，不应泄漏');
        $this->assertSame($idleBefore, $pool->getIdleCount(), '会话结束后连接应回到池中');
    }

    public function testTransactionDoesNotReconnectAfterExec(): void
    {
        $proxy = $this->container()->get(RedisFactoryInterface::class)->get('release_test');
        $this->runInCoroutine(function () use ($proxy): void {
            $proxy->multi();
            $connection = $proxy->getConnection(true);
            $proxy->set('larmias:trace:tx', 'value');
            $this->assertIsArray($proxy->exec());
            $this->assertTrue($connection->isConnected(), 'exec 后连接不应因原生返回值被关闭');

            $next = $proxy->getConnection();
            $this->assertSame($connection, $next, '事务结束后应复用原连接而不是重连');
            $this->assertSame('value', $next->get('larmias:trace:tx'));
            $next->del('larmias:trace:tx');
            $next->release();
        });
    }

    public function testSessionEndsImmediatelyAfterExec(): void
    {
        $proxy = $this->container()->get(RedisFactoryInterface::class)->get('release_test');
        $context = $this->container()->get(ContextInterface::class);
        $contextKey = 'redis.connections.release_test';

        $this->runInCoroutine(function () use ($proxy, $context, $contextKey): void {
            $proxy->multi();
            $this->assertInstanceOf(RedisConnection::class, $context->get($contextKey));
            $proxy->set('larmias:session:key', 'value');
            $this->assertIsArray($proxy->exec());
            $this->assertNotInstanceOf(RedisConnection::class, $context->get($contextKey), 'exec 后会话应立即收尾并释放上下文');

            // 同协程立即借连接不应等待或抛出 PoolException
            $next = $proxy->getConnection();
            $this->assertTrue($next->isConnected());
            $next->del('larmias:session:key');
            $next->release();
        });
    }

    public function testSelectSessionCanEndViaEndSession(): void
    {
        $proxy = $this->container()->get(RedisFactoryInterface::class)->get('release_test');
        $context = $this->container()->get(ContextInterface::class);
        $contextKey = 'redis.connections.release_test';

        $this->runInCoroutine(function () use ($proxy, $context, $contextKey): void {
            $proxy->setDatabase(4);
            $this->assertInstanceOf(RedisConnection::class, $context->get($contextKey), '切库会话在结束前应保持绑定');
            $this->assertSame(4, $proxy->getDatabase());

            $proxy->endSession();
            $this->assertNotInstanceOf(RedisConnection::class, $context->get($contextKey));
            $this->assertSame(0, $proxy->getDatabase(), 'endSession 后下一个借用者应回到配置库');
        });
    }

    public function testCloseInCoroutineEndsSession(): void
    {
        $proxy = $this->container()->get(RedisFactoryInterface::class)->get('release_test');
        $context = $this->container()->get(ContextInterface::class);
        $contextKey = 'redis.connections.release_test';

        $this->runInCoroutine(function () use ($proxy, $context, $contextKey): void {
            $proxy->setDatabase(4);
            $this->assertInstanceOf(RedisConnection::class, $context->get($contextKey));
            $this->assertTrue($proxy->close());
            $this->assertNotInstanceOf(RedisConnection::class, $context->get($contextKey), '协程内 close() 应结束会话并释放上下文');
            $this->assertTrue($proxy->ping(), 'close() 后下一条命令应可正常执行');
            $this->assertSame(0, $proxy->getDatabase());
        });
    }

    public function testUnconfiguredConnectionNameThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->container()->get(RedisFactoryInterface::class)->get('not_configured_connection');
    }

    public function testProxyWithoutNameUsesDefaultWithoutWarnings(): void
    {
        $warnings = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
            if ($errno === E_WARNING) {
                $warnings[] = $errstr;
                return true;
            }
            return false;
        }, E_WARNING);

        try {
            $proxy = new RedisProxy($this->container(), [
                'host' => '127.0.0.1',
                'port' => 6379,
                'timeout' => 1.0,
                'pool' => ['min_active' => 0, 'max_active' => 1, 'wait_timeout' => 1.0, 'heartbeat' => 0.0],
            ]);
            $this->assertTrue($proxy->ping());
            $this->assertTrue($proxy->ping());
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings);
    }
}
