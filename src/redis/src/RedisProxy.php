<?php

declare(strict_types=1);

namespace Larmias\Redis;

use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\Redis\ConnectionInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Redis\Events\CommandExecuted;
use Larmias\Redis\Pool\RedisConnection;
use Larmias\Redis\Pool\RedisPool;
use Psr\EventDispatcher\EventDispatcherInterface;
use SplObjectStorage;
use Throwable;
use function in_array;
use function strtolower;

class RedisProxy implements ConnectionInterface
{
    /**
     * @var RedisPool
     */
    protected RedisPool $redisPool;

    /**
     * @var ContextInterface
     */
    protected ContextInterface $context;

    /**
     * @var EventDispatcherInterface|null
     */
    protected ?EventDispatcherInterface $eventDispatcher = null;

    /**
     * 当前从池中借出、尚未归还的连接。用于保证 defer 与异常路径不会重复归还同一连接。
     * @var SplObjectStorage
     */
    protected SplObjectStorage $borrowedConnections;

    protected ?RedisConnection $synchronousConnection = null;

    /**
     * @param ContainerInterface $container
     * @param array $config
     * @throws Throwable
     */
    public function __construct(protected ContainerInterface $container, protected array $config = [])
    {
        $this->borrowedConnections = new SplObjectStorage();
        $this->context = $this->container->get(ContextInterface::class);

        if ($this->container->has(EventDispatcherInterface::class)) {
            $this->eventDispatcher = $this->container->get(EventDispatcherInterface::class);
        }

        $this->redisPool = new RedisPool($this->container, $this->config['pool'] ?? [], $this->config);
    }

    /**
     * @param bool $hasContextConnection
     * @return RedisConnection
     */
    public function getConnection(bool $hasContextConnection = false): RedisConnection
    {
        // 同步会话连接不归连接池管理，借出后无法 release()，因此不对外返回。
        if ($hasContextConnection && $this->context->inCoroutine()) {
            $bound = $this->context->get($this->getContextKey());
            if ($bound instanceof RedisConnection) {
                return $bound;
            }
        }
        /** @var RedisConnection $connection */
        $connection = $this->redisPool->get();
        return $connection;
    }

    public function __call(string $name, array $arguments)
    {
        $inCoroutine = $this->context->inCoroutine();
        $session = $this->shouldUseSameConnection($name);
        if (!$inCoroutine && ($session || $this->synchronousConnection !== null)) {
            return $this->callSynchronously($name, $arguments);
        }

        $key = $this->getContextKey();
        $connection = $inCoroutine ? $this->context->get($key) : null;
        $bound = $connection instanceof RedisConnection;
        if (!$bound) {
            $connection = $this->getConnection();
            // A deferred callback belongs to this borrow, even if the object is borrowed again.
            $this->borrowedConnections->attach($connection, new \stdClass());
        }
        // 上下文里的连接可能由同名代理写入，本代理没有它的借用记录，此时不能替它归还或销毁。
        $token = $this->borrowedConnections[$connection] ?? null;
        try {
            if (!$bound && $session) {
                $this->context->set($key, $connection);
                $this->container->get(CoroutineInterface::class)->defer(function () use ($key, $connection, $token) {
                    if (($this->borrowedConnections[$connection] ?? null) !== $token) {
                        return;
                    }
                    // Workerman may run this callback after the Fiber context has disappeared.
                    if ($this->context->get($key) === $connection) {
                        $this->context->destroy($key);
                    }
                    $this->releaseConnection($connection);
                });
            }
            return $this->execute($connection, $name, $arguments);
        } catch (Throwable $e) {
            if ($token !== null && ($this->borrowedConnections[$connection] ?? null) === $token) {
                $this->discardConnection($key, $connection);
            }
            throw $e;
        } finally {
            if (!$bound && !$session && ($this->borrowedConnections[$connection] ?? null) === $token) {
                $this->releaseConnection($connection);
            }
        }
    }

    private function callSynchronously(string $name, array $arguments): mixed
    {
        if ($this->synchronousConnection === null) {
            $connection = new RedisConnection($this->config);
            $connection->connect();
            $this->synchronousConnection = $connection;
        }
        $connection = $this->synchronousConnection;
        try {
            return $this->execute($connection, $name, $arguments);
        } catch (Throwable $e) {
            $this->synchronousConnection = null;
            $connection->close();
            throw $e;
        } finally {
            if (strtolower($name) === 'close') {
                $this->synchronousConnection = null;
            }
        }
    }

    private function execute(RedisConnection $connection, string $name, array $arguments): mixed
    {
        $result = $connection->{$name}(...$arguments);
        $this->eventDispatcher?->dispatch(new CommandExecuted($this->config['name'], $name, $arguments));
        return $result;
    }

    protected function discardConnection(string $key, RedisConnection $connection): void
    {
        if ($this->context->inCoroutine() && $this->context->get($key) === $connection) {
            $this->context->destroy($key);
        }
        try {
            $connection->close();
        } finally {
            $this->releaseConnection($connection);
        }
    }

    protected function releaseConnection(RedisConnection $connection): void
    {
        $this->borrowedConnections->detach($connection);
        try {
            if (!$connection->isConnected()) {
                $connection->close();
            }
        } finally {
            $connection->release();
        }
    }

    /**
     * @param string $name
     * @return bool
     */
    protected function shouldUseSameConnection(string $name): bool
    {
        return in_array(strtolower($name), [
            'multi', 'pipeline', 'select', 'watch', 'unwatch', 'getraw',
            'subscribe', 'psubscribe', 'unsubscribe', 'punsubscribe',
            'ssubscribe', 'sunsubscribe',
        ], true);
    }

    /**
     * @return string
     */
    protected function getContextKey(): string
    {
        return 'redis.connections.' . $this->config['name'];
    }

    /**
     * @return bool
     */
    public function connect(): bool
    {
        return $this->__call(__FUNCTION__, func_get_args());
    }

    /**
     * @return bool
     */
    public function reconnect(): bool
    {
        return $this->__call(__FUNCTION__, func_get_args());
    }

    /**
     * @return bool
     */
    public function close(): bool
    {
        return $this->__call(__FUNCTION__, func_get_args());
    }

    /**
     * 返回绑定的原生 Redis 对象；连接会固定到当前上下文，直到协程结束才归还，
     * 因此返回值在协程内独占，不会像取即还那样被其他协程复用。
     * @return \Redis|null
     */
    public function getRaw(): ?\Redis
    {
        return $this->__call(__FUNCTION__, func_get_args());
    }

    /**
     * 读取当前库的库号：有会话连接时读该连接，避免临时取连接读到的是别的连接的库号。
     * @return int
     */
    public function getDatabase(): int
    {
        return $this->__call(__FUNCTION__, func_get_args());
    }

    /**
     * 切换库：必须落到实际的连接上，因此走 select 命令（会绑定会话连接并在其上同步库号），
     * 而不是在临时取出的连接上设置属性后即归还。
     * @param int $db
     * @return void
     */
    public function setDatabase(int $db): void
    {
        if ($this->__call('select', [$db]) === false) {
            throw new \RedisException('Redis database selection failed.');
        }
    }
}