<?php

declare(strict_types=1);

namespace LarmiasTest\Pool;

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
 * 连接池代理的租约语义：send/recv 配对、use() 独占、非协程立即归还。
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ProxyLeaseTest extends TestCase
{
    public function testSendThenRecvUsesSameConnection(): void
    {
        $pool = new ProxyLeasePool([new ProxyLeaseConnection(1), new ProxyLeaseConnection(2)]);
        $proxy = $this->makeProxy($pool, ['send' => Proxy::LEASE_KEEP, 'recv' => Proxy::LEASE_CONSUME]);

        self::assertTrue($proxy->send('hello'));
        self::assertTrue($proxy->recv());

        self::assertCount(1, $pool->borrowed, 'send 与 recv 应当共用同一条连接');
        self::assertSame($pool->borrowed[0], $pool->released[0]);
        self::assertCount(1, $pool->released, 'recv 之后连接应当归还且只归还一次');
    }

    public function testLeaseReleasedByCoroutineDefer(): void
    {
        $pool = new ProxyLeasePool([new ProxyLeaseConnection(1)]);
        $coroutine = new ProxyLeaseCoroutine();
        $proxy = $this->makeProxy($pool, ['send' => Proxy::LEASE_KEEP], $coroutine);

        self::assertTrue($proxy->send('hello'));
        self::assertCount(0, $pool->released, 'send 之后连接应当保留在上下文');

        $coroutine->flush();

        self::assertCount(1, $pool->released, '协程结束时兜底归还');
        self::assertNull($proxy->peekContext('test.proxy'), '上下文引用应当被清理');
    }

    public function testPlainCallBorrowsEachTime(): void
    {
        $pool = new ProxyLeasePool([new ProxyLeaseConnection(1), new ProxyLeaseConnection(2)]);
        $proxy = $this->makeProxy($pool);

        self::assertTrue($proxy->foo());
        self::assertTrue($proxy->foo());

        self::assertCount(2, $pool->borrowed);
        self::assertCount(2, $pool->released);
        self::assertNotSame($pool->borrowed[0], $pool->borrowed[1]);
    }

    public function testUseBindsSingleConnection(): void
    {
        $pool = new ProxyLeasePool([new ProxyLeaseConnection(1), new ProxyLeaseConnection(2)]);
        $proxy = $this->makeProxy($pool);

        $used = [];
        $proxy->use(static function (ConnectionInterface $connection) use (&$used, $proxy): string {
            $proxy->foo();
            $proxy->bar();
            $used[] = $connection;

            return 'done';
        });

        self::assertCount(1, $pool->borrowed, 'use() 内多次调用应当复用同一条连接');
        self::assertCount(1, $pool->released, 'use() 结束后只归还一次');
        self::assertSame($pool->borrowed[0], $used[0]);
    }

    public function testUseWithConsumeDoesNotDoubleRelease(): void
    {
        $pool = new ProxyLeasePool([new ProxyLeaseConnection(1)]);
        $proxy = $this->makeProxy($pool, ['recv' => Proxy::LEASE_CONSUME]);

        $proxy->use(static function () use ($proxy): void {
            $proxy->recv();
        });

        self::assertCount(1, $pool->released, 'consume 已归还，use() 不应重复归还');
    }

    public function testNonCoroutineNeverRetains(): void
    {
        $pool = new ProxyLeasePool([new ProxyLeaseConnection(1), new ProxyLeaseConnection(2)]);
        $proxy = $this->makeProxy($pool, ['send' => Proxy::LEASE_KEEP], new ProxyLeaseCoroutine(false));

        self::assertTrue($proxy->send('hello'));

        self::assertCount(1, $pool->released, '非协程上下文必须立即归还');
    }

    public function testClientProxyLeasePolicy(): void
    {
        $reflection = new ReflectionClass(ClientProxy::class);
        $proxy = $reflection->newInstanceWithoutConstructor();
        $method = $reflection->getMethod('leasePolicy');

        self::assertSame(Proxy::LEASE_KEEP, $method->invoke($proxy, 'send'));
        self::assertSame(Proxy::LEASE_CONSUME, $method->invoke($proxy, 'recv'));
        self::assertSame(Proxy::LEASE_NONE, $method->invoke($proxy, 'sendAndRecv'));
        self::assertSame(Proxy::LEASE_NONE, $method->invoke($proxy, 'ping'));
    }

    private function makeProxy(
        ProxyLeasePool $pool,
        array $policies = [],
        ?ProxyLeaseCoroutine $coroutine = null
    ): ProxyLeaseDouble {
        $context = new ProxyLeaseContext();
        $coroutine ??= new ProxyLeaseCoroutine();

        $container = $this->createMock(ContainerInterface::class);
        $container->method('has')->willReturnCallback(
            static fn (string $id): bool => $id === CoroutineInterface::class
        );
        $container->method('get')->willReturnCallback(
            static fn (string $id): mixed => match ($id) {
                ContextInterface::class => $context,
                CoroutineInterface::class => $coroutine,
                default => null,
            }
        );

        return new ProxyLeaseDouble($container, ['pool' => []], $pool, $policies);
    }
}

class ProxyLeaseDouble extends Proxy
{
    public function __construct(
        ContainerInterface $container,
        array              $config,
        private PoolInterface $testPool,
        private array      $policies = []
    )
    {
        parent::__construct($container, $config);
    }

    protected function makePool(array $poolOptions, array $config): PoolInterface
    {
        return $this->testPool;
    }

    protected function getContextKey(): string
    {
        return 'test.proxy';
    }

    protected function leasePolicy(string $method): int
    {
        return $this->policies[$method] ?? self::LEASE_NONE;
    }

    public function peekContext(string $key): mixed
    {
        return $this->context->get($key);
    }
}

class ProxyLeaseContext implements ContextInterface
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

    public function remember(string $id, \Closure $closure, ?int $cid = null): mixed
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
}

class ProxyLeaseCoroutine implements CoroutineInterface
{
    /**
     * @var callable[]
     */
    private array $deferred = [];

    public function __construct(private bool $coroutine = true, private bool $fiber = false)
    {
    }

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
        return $this->coroutine;
    }

    public function isFiber(): bool
    {
        return $this->fiber;
    }

    public function isTrueAsync(): bool
    {
        return $this->isCoroutine() && ! $this->isFiber();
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

class ProxyLeasePool implements PoolInterface
{
    /**
     * @var ConnectionInterface[]
     */
    public array $borrowed = [];

    /**
     * @var ConnectionInterface[]
     */
    public array $released = [];

    /**
     * @param ConnectionInterface[] $connections
     */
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
        if (!$connection instanceof ConnectionInterface) {
            $connection = new ProxyLeaseConnection(count($this->borrowed) + 100);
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

class ProxyLeaseConnection implements ConnectionInterface
{
    /**
     * @var string[]
     */
    public array $calls = [];

    private ?PoolInterface $pool = null;

    public function __construct(private int $id, private bool $connected = true)
    {
    }

    public function __call(string $name, array $arguments): mixed
    {
        $this->calls[] = $name;

        return true;
    }

    public function connect(): bool
    {
        return true;
    }

    public function reset(): bool
    {
        return $this->connected;
    }

    public function ping(): bool
    {
        return true;
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function close(): bool
    {
        $this->connected = false;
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
