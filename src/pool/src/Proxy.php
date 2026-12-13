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
 * - 非协程：每次调用独立取还（池在非协程下只有一条连接，天然串行）；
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
     * @var ContextInterface
     */
    protected ContextInterface $context;

    /**
     * @var PoolInterface
     */
    protected PoolInterface $pool;

    /**
     * @var CoroutineInterface|null
     */
    protected ?CoroutineInterface $coroutine = null;

    /**
     * @var array
     */
    protected array $config = [];

    /**
     * @param ContainerInterface $container
     * @param array $config
     * @throws Throwable
     */
    public function __construct(protected ContainerInterface $container, array $config = [])
    {
        $this->config = $config;
        $this->context = $this->container->get(ContextInterface::class);
        if ($this->context->inCoroutine() && !$this->context->inFiber()) {
            $this->coroutine = $this->container->get(CoroutineInterface::class);
        }
        $this->pool = $this->makePool($config['pool'] ?? [], $config);
    }

    /**
     * 创建底层连接池
     * @param array $poolOptions
     * @param array $config
     * @return PoolInterface
     */
    abstract protected function makePool(array $poolOptions, array $config): PoolInterface;

    /**
     * 协程上下文中存放连接的键
     * @return string
     */
    abstract protected function getContextKey(): string;

    /**
     * 方法名对应的租约策略
     * @param string $method
     * @return int
     */
    protected function leasePolicy(string $method): int
    {
        return self::LEASE_NONE;
    }

    /**
     * 调用成功后是否保留连接
     * @param string $method
     * @param mixed $result
     * @return bool
     */
    protected function shouldRetain(string $method, mixed $result): bool
    {
        return $result !== false;
    }

    /**
     * 连接被保留时的钩子，子类可同步会话状态
     * @param string $method
     * @param array $arguments
     * @param ConnectionInterface $connection
     * @return void
     */
    protected function onRetained(string $method, array $arguments, ConnectionInterface $connection): void
    {
    }

    /**
     * 归还连接，子类可在此做额外清理
     * @param ConnectionInterface $connection
     * @return void
     */
    protected function releaseConnection(ConnectionInterface $connection): void
    {
        $connection->release();
    }

    /**
     * 显式租借一条连接（调用方负责 release）
     * @return ConnectionInterface
     */
    public function lease(): ConnectionInterface
    {
        return $this->pool->get();
    }

    /**
     * 在独占连接上执行回调，回调内的调用会复用同一条连接
     * @param callable $callback
     * @return mixed
     */
    public function use(callable $callback): mixed
    {
        $contextKey = $this->getContextKey();
        $retained = $this->context->get($contextKey);
        $borrowed = !$retained instanceof ConnectionInterface;
        $connection = $borrowed ? $this->pool->get() : $retained;

        if ($borrowed) {
            $this->context->set($contextKey, $connection);
        }

        try {
            return $callback($connection);
        } finally {
            // 回调里可能已经 consume/替换过连接，只有仍由本次租约持有时才归还
            if ($borrowed && $this->context->get($contextKey) === $connection) {
                $this->context->destroy($contextKey);
                $this->releaseConnection($connection);
            }
        }
    }

    /**
     * 取连接：优先复用协程上下文中的连接
     * @return ConnectionInterface
     */
    protected function acquire(): ConnectionInterface
    {
        $retained = $this->context->get($this->getContextKey());

        return $retained instanceof ConnectionInterface ? $retained : $this->pool->get();
    }

    /**
     * @param string $name
     * @param array $arguments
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
                if ($policy === self::LEASE_CONSUME) {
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
     * 连接入库到协程上下文，协程结束时兜底归还
     * @param string $contextKey
     * @param ConnectionInterface $connection
     * @return void
     */
    protected function retain(string $contextKey, ConnectionInterface $connection): void
    {
        $this->context->set($contextKey, $connection);
        $this->coroutine?->defer(function () use ($contextKey, $connection): void {
            // 已被 consume 或替换时不能再归还，否则会重复归还
            if ($this->context->get($contextKey) !== $connection) {
                return;
            }
            $this->context->destroy($contextKey);
            $this->releaseConnection($connection);
        });
    }

    /**
     * 从协程上下文移除连接（只清理引用，不归还）
     * @param string $contextKey
     * @param ConnectionInterface $connection
     * @return void
     */
    protected function forget(string $contextKey, ConnectionInterface $connection): void
    {
        if ($this->context->get($contextKey) === $connection) {
            $this->context->destroy($contextKey);
        }
    }
}
