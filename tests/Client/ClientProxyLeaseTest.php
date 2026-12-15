<?php

declare(strict_types=1);

namespace LarmiasTest\Client;

use Closure;
use Larmias\Client\Proxy\TcpClient as ClientProxy;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\CoroutineCallableInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Contracts\Pool\PoolInterface;
use Larmias\Pool\Proxy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * 连接池代理租约来源与实例隔离测试.
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ClientProxyLeaseTest extends TestCase
{
    public function testClientProxyContextKeyIsPerInstanceAndCloneSafe(): void
    {
        $reflection = new ReflectionClass(ClientProxy::class);
        $first = $reflection->newInstanceWithoutConstructor();
        $second = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('getContextKey');

        $firstKey = $method->invoke($first);
        $secondKey = $method->invoke($second);

        self::assertNotSame($firstKey, $secondKey);
        self::assertStringStartsWith('client.tcp.connection.', $firstKey);
        self::assertSame($firstKey, $method->invoke($first));

        $clone = clone $first;
        self::assertNotSame($firstKey, $method->invoke($clone));
    }

    public function testUseLeaseNotReleasedByRecvInsideCallback(): void
    {
        $pool = new ClientLeasePool([new ClientLeaseConnection(1)]);
        $proxy = $this->makeProxy($pool, ['send' => Proxy::LEASE_KEEP, 'recv' => Proxy::LEASE_CONSUME]);
        $insideReleased = -1;

        $proxy->use(static function () use ($proxy, $pool, &$insideReleased): void {
            $proxy->send('hello');
            $proxy->recv();
            $insideReleased = count($pool->released);
        });

        self::assertSame(0, $insideReleased, 'use() 内 recv() 不能提前归还显式租约');
        self::assertCount(1, $pool->released, '退出最外层 use() 时只归还一次');
    }

    public function testUseUpgradesExistingAutoLeaseAndReleasesOnceAtExit(): void
    {
        $pool = new ClientLeasePool([new ClientLeaseConnection(1)]);
        $coroutine = new ClientLeaseCoroutine();
        $proxy = $this->makeProxy($pool, ['send' => Proxy::LEASE_KEEP, 'recv' => Proxy::LEASE_CONSUME], $coroutine);

        self::assertTrue($proxy->send('hello'));
        self::assertCount(0, $pool->released);

        $insideReleased = -1;
        $sameConnection = false;
        $proxy->use(static function (ConnectionInterface $connection) use ($proxy, $pool, &$insideReleased, &$sameConnection): void {
            $proxy->recv();
            $insideReleased = count($pool->released);
            $sameConnection = $proxy->peekContext('client.lease.proxy') === $connection;
        });

        self::assertSame(0, $insideReleased, 'use() 接管已有自动租约后 recv() 不能提前归还');
        self::assertTrue($sameConnection, 'use() 回调内连接必须保持为同一条');
        self::assertCount(1, $pool->released, '最外层 use() 退出时归还一次');
        self::assertNull($proxy->peekContext('client.lease.proxy'));

        $coroutine->flush();
        self::assertCount(1, $pool->released, '协程结束兜底不能重复归还');
    }

    public function testNestedUseAndExceptionReleaseOnce(): void
    {
        $pool = new ClientLeasePool([new ClientLeaseConnection(1)]);
        $proxy = $this->makeProxy($pool);
        $depth = 0;

        try {
            $proxy->use(static function () use ($proxy, $pool, &$depth): void {
                ++$depth;
                $proxy->use(static function () use ($pool, &$depth): void {
                    ++$depth;
                    self::assertCount(0, $pool->released, '嵌套 use() 不能重复释放');
                });
                self::assertCount(0, $pool->released, '内层退出后外层仍持有连接');
                throw new RuntimeException('boom');
            });
            self::fail('期望异常向外抛出');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        self::assertSame(2, $depth);
        self::assertCount(1, $pool->released, '异常退出时外层 use() 只归还一次');
    }

    public function testCoroutineFallbackDoesNotDoubleReleaseUseLease(): void
    {
        $pool = new ClientLeasePool([new ClientLeaseConnection(1)]);
        $coroutine = new ClientLeaseCoroutine();
        $proxy = $this->makeProxy($pool, [], $coroutine);

        $proxy->use(static function (ConnectionInterface $connection) use ($proxy): void {
            $proxy->foo();
        });
        self::assertCount(1, $pool->released);

        $coroutine->flush();
        self::assertCount(1, $pool->released, '协程结束兜底不能再次归还');
        self::assertNull($proxy->peekContext('client.lease.proxy'));
    }

    public function testAutoLeaseReleasedOnceByRecvAndDefer(): void
    {
        $pool = new ClientLeasePool([new ClientLeaseConnection(1)]);
        $coroutine = new ClientLeaseCoroutine();
        $proxy = $this->makeProxy($pool, ['send' => Proxy::LEASE_KEEP, 'recv' => Proxy::LEASE_CONSUME], $coroutine);

        self::assertTrue($proxy->send('hello'));
        self::assertCount(0, $pool->released);
        self::assertTrue($proxy->recv());
        self::assertCount(1, $pool->released);

        $coroutine->flush();
        self::assertCount(1, $pool->released, '自动租约 consume 后兜底不能重复归还');
    }

    private function makeProxy(
        ClientLeasePool $pool,
        array $policies = [],
        ?ClientLeaseCoroutine $coroutine = null
    ): ClientLeaseProxyDouble {
        $context = new ClientLeaseContext();
        $coroutine ??= new ClientLeaseCoroutine();
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static fn (string $id): mixed => match ($id) {
                ContextInterface::class => $context,
                CoroutineInterface::class => $coroutine,
                default => null,
            }
        );

        return new ClientLeaseProxyDouble($container, $pool, $policies);
    }
}

class ClientLeaseProxyDouble extends Proxy
{
    public function __construct(
        ContainerInterface $container,
        private PoolInterface $testPool,
        private array $policies = []
    ) {
        parent::__construct($container, ['pool' => []]);
    }

    public function peekContext(string $key): mixed
    {
        return $this->context->get($key);
    }

    protected function makePool(array $poolOptions, array $config): PoolInterface
    {
        return $this->testPool;
    }

    protected function getContextKey(): string
    {
        return 'client.lease.proxy';
    }

    protected function leasePolicy(string $method): int
    {
        return $this->policies[$method] ?? self::LEASE_NONE;
    }
}

class ClientLeaseContext implements ContextInterface
{
    private array $data = [];

    public function get(string $id, mixed $default = null, ?int $cid = null): mixed
    {
        return $this->data[$id] ?? $default;
    }

    public function set(string $id, mixed $value, ?int $cid = null): mixed
    {
        $this->data[$id] = $value;
        return $value;
    }

    public function remember(string $id, Closure $closure, ?int $cid = null): mixed
    {
        return $this->data[$id] ??= $closure();
    }

    public function has(string $id, ?int $cid = null): bool
    {
        return isset($this->data[$id]);
    }

    public function destroy(string $id, ?int $cid = null): void
    {
        unset($this->data[$id]);
    }

    public function inCoroutine(): bool
    {
        return true;
    }

    public function inFiber(): bool
    {
        return false;
    }
}

class ClientLeaseCoroutine implements CoroutineInterface
{
    private array $deferred = [];

    public function create(callable $callable, mixed ...$params): CoroutineCallableInterface
    {
        throw new RuntimeException('not supported');
    }

    public function id(): int
    {
        return 1;
    }

    public function pid(?int $id = null): int
    {
        return 1;
    }

    public function set(array $config): void
    {
    }

    public function defer(callable $callable): void
    {
        $this->deferred[] = $callable;
    }

    public function yield(mixed $value = null): mixed
    {
        return null;
    }

    public function resume(int $id, mixed ...$params): mixed
    {
        return null;
    }

    public function isCoroutine(): bool
    {
        return true;
    }

    public function isFiber(): bool
    {
        return false;
    }

    public function flush(): void
    {
        $deferred = $this->deferred;
        $this->deferred = [];
        foreach ($deferred as $callable) {
            $callable();
        }
    }
}

class ClientLeasePool implements PoolInterface
{
    public array $borrowed = [];

    public array $released = [];

    public function __construct(private array $connections)
    {
    }

    public function createConnection(): ConnectionInterface
    {
        throw new RuntimeException('not supported');
    }

    public function get(): ConnectionInterface
    {
        $connection = array_shift($this->connections);
        if (! $connection instanceof ConnectionInterface) {
            $connection = new ClientLeaseConnection(count($this->borrowed) + 100);
        }
        $connection->setPool($this);
        $this->borrowed[] = $connection;
        return $connection;
    }

    public function release(ConnectionInterface $connection): bool
    {
        $this->released[] = $connection;
        return true;
    }

    public function close(): bool
    {
        return true;
    }
}

class ClientLeaseConnection implements ConnectionInterface
{
    private ?PoolInterface $pool = null;

    public function __construct(private int $id)
    {
    }

    public function __call(string $name, array $arguments): mixed
    {
        return true;
    }

    public function connect(): bool
    {
        return true;
    }

    public function reset(): bool
    {
        return true;
    }

    public function ping(): bool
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

    public function release(): bool
    {
        return $this->pool?->release($this) ?? true;
    }

    public function getPool(): PoolInterface
    {
        if ($this->pool === null) {
            throw new RuntimeException('pool not set');
        }
        return $this->pool;
    }

    public function setPool(PoolInterface $pool): void
    {
        $this->pool = $pool;
    }

    public function getConnectTime(): int
    {
        return 0;
    }

    public function setConnectTime(int $connectTime): void
    {
    }

    public function getLastActiveTime(): int
    {
        return 0;
    }

    public function setLastActiveTime(int $lastActiveTime): void
    {
    }
}
