<?php

declare(strict_types=1);

namespace LarmiasTest\Redis;

use Error;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Redis\ConnectionInterface;
use Larmias\Contracts\Redis\RedisFactoryInterface;
use Larmias\Redis\Pool\RedisConnection;
use Larmias\Redis\Providers\RedisServiceProvider;
use Larmias\Redis\RedisFactory;
use Larmias\Redis\RedisProxy;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use Redis;
use ReflectionMethod;

#[Group('integration')]
/**
 * 连接池安全性回归：失败命令不得污染后续使用者，reset 必须清理残留事务，会话命令必须复用同一连接。
 * @internal
 * @coversNothing
 */
class RedisProxySafetyTest extends TestCase
{
    private RedisFactoryInterface $factory;

    protected function setUp(): void
    {
        $this->requireEngine('swoole');
        $this->requireExtension('redis');

        $container = $this->container();
        (new RedisServiceProvider($container))->register();
        $container->bind(RedisFactoryInterface::class, RedisFactory::class);
        $this->factory = $container->get(RedisFactoryInterface::class);
    }

    /**
     * 命令异常后，连接必须被关闭（而非带着残留 MULTI 状态归还池），并从上下文摘除（P0-1）。
     */
    public function testFailedCommandClosesConnectionAndClearsContext(): void
    {
        $name = 'safety_failed_command';
        $proxy = $this->prepareProxy($name);
        $context = $this->container()->get(ContextInterface::class);
        $contextKey = 'redis.connections.' . $name;

        $this->runInCoroutine(function () use ($proxy, $context, $contextKey): void {
            $proxy->multi();
            $connection = $context->get($contextKey);
            try {
                $proxy->missingRedisMethod();
                $this->fail('Expected an undefined method error');
            } catch (Error $e) {
                $this->assertStringContainsString('missingRedisMethod', $e->getMessage());
            }

            $this->assertFalse($context->has($contextKey), '异常路径必须摘除上下文连接');
            $this->assertFalse($connection->isConnected(), '异常路径必须关闭连接，避免脏连接回池');
        });

        // 关闭的连接归还池后会被重建，仍可正常服务
        $fresh = $proxy->getConnection();
        $this->assertTrue($fresh->set('larmias:safety:probe', 'fresh'));
        $this->assertSame('fresh', $fresh->get('larmias:safety:probe'));
        $fresh->del('larmias:safety:probe');
        $fresh->release();
    }

    /**
     * reset() 必须丢弃未结束的 MULTI，避免脏连接被下一位使用者复用（P0-2）。
     */
    public function testResetDiscardsPendingMulti(): void
    {
        $proxy = $this->prepareProxy('safety_reset_multi');

        $this->runInCoroutine(function () use ($proxy): void {
            $connection = $proxy->getConnection();
            $connection->multi();
            $connection->set('larmias:safety:reset', 'queued');

            $this->assertTrue($connection->reset(), 'reset 应成功清理残留事务');
            $this->assertTrue($connection->set('larmias:safety:reset', 'fresh'));
            $this->assertSame('fresh', $connection->get('larmias:safety:reset'));

            $connection->del('larmias:safety:reset');
            $connection->release();
        });
    }

    /**
     * reset() 必须清除 WATCH，避免乐观锁状态泄漏到下一次复用（P0-2）。
     */
    public function testResetUnwatchesBeforeReuse(): void
    {
        $key = 'larmias:safety:watched';
        $watcher = $this->prepareProxy('safety_reset_watch');
        $writer = $this->prepareProxy('safety_reset_writer');

        $this->runInCoroutine(function () use ($watcher, $writer, $key): void {
            $connection = $watcher->getConnection();
            $writer->set($key, 'initial');
            $connection->watch($key);

            $this->assertTrue($connection->reset(), 'reset 应成功清理 WATCH');

            $writer->set($key, 'changed');
            $connection->multi();
            $connection->set('larmias:safety:watch_result', 'done');
            $this->assertNotFalse($connection->exec(), 'reset 后 WATCH 应已失效，exec 不应冲突');

            $connection->del('larmias:safety:watch_result', $key);
            $connection->release();
        });
    }

    /**
     * watch/unwatch 必须走同连接白名单，否则 multi 的乐观锁会失效（P0-3）。
     */
    public function testWatchAndUnwatchUseSameConnection(): void
    {
        $proxy = $this->prepareProxy('safety_whitelist');
        $method = new ReflectionMethod(RedisProxy::class, 'shouldUseSameConnection');
        $this->assertTrue($method->invoke($proxy, 'watch'));
        $this->assertTrue($method->invoke($proxy, 'unwatch'));
        $this->assertTrue($method->invoke($proxy, 'multi'));
        $this->assertTrue($method->invoke($proxy, 'pipeline'));
        $this->assertTrue($method->invoke($proxy, 'select'));
        // 订阅类阻塞命令必须独占连接（P1-14）
        $this->assertTrue($method->invoke($proxy, 'subscribe'));
        $this->assertTrue($method->invoke($proxy, 'psubscribe'));
        $this->assertTrue($method->invoke($proxy, 'unsubscribe'));
        $this->assertTrue($method->invoke($proxy, 'punsubscribe'));
        $this->assertFalse($method->invoke($proxy, 'get'));
    }

    /**
     * watch 走同连接白名单后，连接应被固定到上下文，直到协程结束才归还（P0-3 端到端）。
     */
    public function testWatchKeepsConnectionBoundInCoroutine(): void
    {
        $name = 'safety_watch_binding';
        $proxy = $this->prepareProxy($name);
        $context = $this->container()->get(ContextInterface::class);

        $this->runInCoroutine(function () use ($proxy, $context, $name): void {
            // proxy 在协程外构造，此处在协程内调用 watch，验证 defer 动态判定（P0-4）
            $proxy->watch('larmias:safety:binding');

            $contextKey = 'redis.connections.' . $name;
            $this->assertInstanceOf(RedisConnection::class, $context->get($contextKey), 'watch 后连接应绑定在上下文中');
            $this->assertInstanceOf(Redis::class, $context->get($contextKey)->getRaw());
        });
    }

    /**
     * PHP 8.5 下 SplObjectStorage::attach()/detach() 已废弃，协程命令路径不能再触发 E_DEPRECATED。
     */
    public function testNoDeprecatedNotificationsDuringCoroutineCommands(): void
    {
        $proxy = $this->prepareProxy('safety_deprecations');
        $deprecations = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$deprecations): bool {
            if ($errno === E_DEPRECATED) {
                $deprecations[] = $errstr;
                return true;
            }
            return false;
        }, E_DEPRECATED);
        try {
            $this->runInCoroutine(function () use ($proxy): void {
                for ($i = 0; $i < 20; ++$i) {
                    $this->assertTrue($proxy->ping());
                }
            });
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $deprecations);
    }

    /**
     * proxy 的 setDatabase 必须把库号落到实际连接上（P0-5）：
     * 切换后 getDatabase 返回新库号，且写入的数据确实进入目标库。
     */
    public function testSetDatabaseSwitchesRealConnection(): void
    {
        $name = 'safety_set_database';
        $proxy = $this->prepareProxy($name);

        $this->runInCoroutine(function () use ($proxy): void {
            $this->assertSame(0, $proxy->getDatabase());

            $proxy->setDatabase(4);
            $this->assertSame(4, $proxy->getDatabase(), 'setDatabase 后应读到新库号');

            // 通过原生命令确认当前连接确实处于 db 4
            $raw = $proxy->getRaw();
            $this->assertSame(4, $raw->getDbNum());

            $raw->set('larmias:safety:db_probe', 'in-db4');
            $this->assertSame('in-db4', $raw->get('larmias:safety:db_probe'));
            $raw->del('larmias:safety:db_probe');
        });
    }

    /**
     * 直接经 __call 调用 select 时，connection 也必须同步库号（P1-12），
     * 这样 reset 才能把连接还原到配置库。
     */
    public function testSelectViaCallUpdatesDatabaseAndResetRestores(): void
    {
        $name = 'safety_select_call';
        $proxy = $this->prepareProxy($name);

        $this->runInCoroutine(function () use ($proxy): void {
            $connection = $proxy->getConnection();
            $this->assertSame(0, $connection->getDatabase());

            // 经 __call 走 select，而不是显式 setDatabase
            $connection->select(5);
            $this->assertSame(5, $connection->getDatabase(), 'select 经 __call 后库号应同步');

            $this->assertTrue($connection->reset(), 'reset 应成功');
            $this->assertSame(0, $connection->getDatabase(), 'reset 后应还原到配置库 0');
            $connection->release();
        });
    }

    /**
     * proxy 的 getRaw 必须把连接绑定到上下文，返回的裸对象在协程期间独占（P1-13）。
     */
    public function testGetRawBindsConnectionToContext(): void
    {
        $name = 'safety_get_raw';
        $proxy = $this->prepareProxy($name);
        $context = $this->container()->get(ContextInterface::class);

        $this->runInCoroutine(function () use ($proxy, $context, $name): void {
            $raw = $proxy->getRaw();
            $this->assertInstanceOf(Redis::class, $raw);

            $contextKey = 'redis.connections.' . $name;
            $this->assertTrue($context->has($contextKey), 'getRaw 后连接应绑定到上下文，避免裸对象被其他协程复用');
            $this->assertSame($raw, $context->get($contextKey)->getRaw());
        });
    }

    /**
     * 在协程外配置并预热连接池：心跳定时器与协程内创建的连接会导致 Coroutine\run() 无法退出 / 析构崩溃。
     */
    private function prepareProxy(string $name, int $maxActive = 2): ConnectionInterface
    {
        $this->container()->get(ConfigInterface::class)->set('redis.connections.' . $name, [
            'host' => '127.0.0.1',
            'port' => 6379,
            'auth' => null,
            'db' => 0,
            'timeout' => 1.0,
            'pool' => [
                'min_active' => 1,
                'max_active' => $maxActive,
                'wait_timeout' => 1.0,
                'heartbeat' => 0.0,
            ],
        ]);

        $proxy = $this->factory->get($name);
        $proxy->ping(); // 协程外预热，避免协程内建连在 run() 结束后析构崩溃
        return $proxy;
    }
}
