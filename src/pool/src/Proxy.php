<?php

declare(strict_types=1);

namespace Larmias\Pool;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Contracts\Pool\PoolInterface;
use Throwable;

/**
 * 连接池代理基类：统一「取连接 → 调用 → 归还/保留」的租约语义。
 *
 * - 非协程：每次调用独立取还，池按同步通道运行；
 * - 协程内：被 leasePolicy() 标记为「保留」的方法会把连接放进协程上下文，
 *   后续调用复用同一条，协程结束时兜底归还，避免 send/recv 这类成对调用落到不同连接。
 */
abstract class Proxy
{
    /**
     * @var int 调用结束立即归还
     */
    public const LEASE_NONE = 0;

    /**
     * @var int 调用成功后保留在上下文，等待后续调用
     */
    public const LEASE_KEEP = 1;

    /**
     * @var int 用完本次调用后归还并清理上下文
     */
    public const LEASE_CONSUME = 2;

    /**
     * @var string 自动租约：由 LEASE_KEEP 调用建立，配对 consume 时释放
     */
    private const LEASE_SOURCE_AUTO = 'auto';

    /**
     * @var string 显式租约：由 use() 建立，只由创建它的最外层 use() 释放
     */
    private const LEASE_SOURCE_EXPLICIT = 'explicit';

    protected ContextInterface $context;

    protected PoolInterface $pool;

    protected ?CoroutineInterface $coroutine = null;

    /**
     * @var array<string, mixed>
     */
    protected array $config = [];

    /**
     * @param array<string, mixed> $config
     * @throws Throwable
     */
    public function __construct(protected ContainerInterface $container, array $config = [])
    {
        $this->config = $config;
        $this->context = $this->container->get(ContextInterface::class);
        if ($this->container->has(CoroutineInterface::class)) {
            $coroutine = $this->container->get(CoroutineInterface::class);
            if ($coroutine instanceof CoroutineInterface && $coroutine->isTrueAsync()) {
                $this->coroutine = $coroutine;
            }
        }
        $this->pool = $this->makePool($config['pool'] ?? [], $config);
    }

    /**
     * @param array<int, mixed> $arguments
     * @return mixed
     */
    public function __call(string $name, array $arguments)
    {
        $contextKey = $this->getContextKey();
        $retained = $this->context->get($contextKey);
        $reuse = $retained instanceof ConnectionInterface;
        $connection = $reuse ? $retained : $this->pool->get();

        $result = null;
        $invoked = false;
        try {
            $result = $connection->{$name}(...$arguments);
            $invoked = true;
        } finally {
            $policy = $this->leasePolicy($name);
            if ($reuse) {
                // 显式租约由 use() 统一归还，consume 只释放自动租约
                if ($policy === self::LEASE_CONSUME && ! $this->isExplicitLease($contextKey)) {
                    $this->forget($contextKey, $connection);
                    $this->releaseConnection($connection);
                }
            } elseif ($policy === self::LEASE_KEEP && $invoked && $this->coroutine !== null && $this->shouldRetain($name, $result)) {
                $this->retain($contextKey, $connection);
                $this->onRetained($name, $arguments, $connection);
            } else {
                $this->releaseConnection($connection);
            }
        }

        return $result;
    }

    /**
     * 显式租借一条连接（调用方负责 release）.
     */
    public function lease(): ConnectionInterface
    {
        return $this->pool->get();
    }

    /**
     * 在独占连接上执行回调，回调内的调用会复用同一条连接.
     */
    public function use(callable $callback): mixed
    {
        $contextKey = $this->getContextKey();
        $sourceKey = $this->leaseSourceKey($contextKey);
        $previousSource = $this->context->get($sourceKey);
        $retained = $this->context->get($contextKey);
        $borrowed = ! $retained instanceof ConnectionInterface;
        $connection = $borrowed ? $this->pool->get() : $retained;
        $ownsLease = $borrowed || $previousSource !== self::LEASE_SOURCE_EXPLICIT;

        if ($borrowed) {
            $this->context->set($contextKey, $connection);
            $this->deferRelease($contextKey, $connection);
        }
        $this->context->set($sourceKey, self::LEASE_SOURCE_EXPLICIT);

        try {
            return $callback($connection);
        } finally {
            // 最外层 use() 负责归还自己建立或接管的租约；嵌套 use() 复用外层连接
            if ($ownsLease && $this->context->get($contextKey) === $connection) {
                $this->forget($contextKey, $connection);
                $this->releaseConnection($connection);
            }
        }
    }

    /**
     * 创建底层连接池.
     * @param array<string, mixed> $poolOptions
     * @param array<string, mixed> $config
     */
    abstract protected function makePool(array $poolOptions, array $config): PoolInterface;

    /**
     * 协程上下文中存放连接的键.
     */
    abstract protected function getContextKey(): string;

    /**
     * 方法名对应的租约策略.
     */
    protected function leasePolicy(string $method): int
    {
        return self::LEASE_NONE;
    }

    /**
     * 调用成功后是否保留连接.
     */
    protected function shouldRetain(string $method, mixed $result): bool
    {
        return $result !== false;
    }

    /**
     * 连接被保留时的钩子，子类可同步会话状态
     * @param array<int, mixed> $arguments
     */
    protected function onRetained(string $method, array $arguments, ConnectionInterface $connection): void
    {
    }

    /**
     * 归还连接，子类可在此做额外清理.
     */
    protected function releaseConnection(ConnectionInterface $connection): void
    {
        $connection->release();
    }

    /**
     * 取连接：优先复用协程上下文中的连接.
     */
    protected function acquire(): ConnectionInterface
    {
        $retained = $this->context->get($this->getContextKey());

        return $retained instanceof ConnectionInterface ? $retained : $this->pool->get();
    }

    /**
     * 协程上下文中存放连接租约来源的键.
     */
    protected function leaseSourceKey(string $contextKey): string
    {
        return $contextKey . '.lease';
    }

    /**
     * 当前上下文连接是否为 use() 建立的显式租约.
     */
    protected function isExplicitLease(string $contextKey): bool
    {
        return $this->context->get($this->leaseSourceKey($contextKey)) === self::LEASE_SOURCE_EXPLICIT;
    }

    /**
     * 连接入库到协程上下文，协程结束时兜底归还.
     */
    protected function retain(string $contextKey, ConnectionInterface $connection): void
    {
        $this->context->set($contextKey, $connection);
        $this->context->set($this->leaseSourceKey($contextKey), self::LEASE_SOURCE_AUTO);
        $this->deferRelease($contextKey, $connection);
    }

    /**
     * 协程结束时的兜底归还，已归还或已被替换时直接跳过，保证只释放一次
     */
    protected function deferRelease(string $contextKey, ConnectionInterface $connection): void
    {
        $this->coroutine?->defer(function () use ($contextKey, $connection): void {
            if ($this->context->get($contextKey) !== $connection) {
                return;
            }
            $this->forget($contextKey, $connection);
            $this->releaseConnection($connection);
        });
    }

    /**
     * 从协程上下文移除连接（只清理引用，不归还）.
     */
    protected function forget(string $contextKey, ConnectionInterface $connection): void
    {
        if ($this->context->get($contextKey) === $connection) {
            $this->context->destroy($contextKey);
            $this->context->destroy($this->leaseSourceKey($contextKey));
        }
    }
}
