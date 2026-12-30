<?php

declare(strict_types=1);

namespace Larmias\Redis;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\Redis\ConnectionInterface;
use Larmias\Redis\Events\CommandExecuted;
use Larmias\Redis\Pool\RedisConnection;
use Larmias\Redis\Pool\RedisPool;
use Psr\EventDispatcher\EventDispatcherInterface;
use Redis;
use RedisException;
use SplObjectStorage;
use stdClass;
use Throwable;

use function in_array;
use function strtolower;

class RedisProxy implements ConnectionInterface
{
    protected RedisPool $redisPool;

    protected ContextInterface $context;

    protected ?CoroutineInterface $coroutine = null;

    protected ?EventDispatcherInterface $eventDispatcher = null;

    /**
     * 当前从池中借出、尚未归还的连接。用于保证 defer 与异常路径不会重复归还同一连接。
     * @var SplObjectStorage<RedisConnection, object>
     */
    protected SplObjectStorage $borrowedConnections;

    protected ?RedisConnection $synchronousConnection = null;

    /**
     * @param array<string, mixed> $config
     * @throws Throwable
     */
    public function __construct(protected ContainerInterface $container, protected array $config = [])
    {
        $this->config['name'] ??= 'default';
        $this->borrowedConnections = new SplObjectStorage();
        $this->context = $this->container->get(ContextInterface::class);

        if ($this->container->has(CoroutineInterface::class)) {
            $coroutine = $this->container->get(CoroutineInterface::class);
            if ($coroutine instanceof CoroutineInterface) {
                $this->coroutine = $coroutine;
            }
        }

        if ($this->container->has(EventDispatcherInterface::class)) {
            $this->eventDispatcher = $this->container->get(EventDispatcherInterface::class);
        }

        $this->redisPool = new RedisPool($this->container, $this->config['pool'] ?? [], $this->config);
    }

    /**
     * @param array<int, mixed> $arguments
     * @throws Throwable
     */
    public function __call(string $name, array $arguments): mixed
    {
        $isCoroutine = $this->isCoroutine();
        $session = $this->shouldUseSameConnection($name);
        if (! $isCoroutine && ($session || $this->synchronousConnection !== null)) {
            return $this->callSynchronously($name, $arguments);
        }

        $key = $this->getContextKey();
        $connection = $isCoroutine ? $this->context->get($key) : null;
        $bound = $connection instanceof RedisConnection;
        if (! $bound) {
            $connection = $this->getConnection();
            // A deferred callback belongs to this borrow, even if the object is borrowed again.
            $this->borrowedConnections[$connection] = new stdClass();
        }
        // 上下文里的连接可能由同名代理写入，本代理没有它的借用记录，此时不能替它归还或销毁。
        $token = $this->borrowedConnections[$connection] ?? null;
        try {
            if (! $bound && $session) {
                $this->context->set($key, $connection);
                $this->coroutine?->defer(function () use ($key, $connection, $token) {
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
            $result = $this->execute($connection, $name, $arguments);
            // 会话命令、以及已固定连接上的任何命令执行后，若连接状态已与配置一致就立即归还，
            // 不必等到协程结束；exec/discard 不在会话命令名单里，所以这里不能只看 $session
            if (($bound || $session) && $connection->isSessionClosed()) {
                $this->releaseSession($key, $connection, $token);
            }
            return $result;
        } catch (Throwable $e) {
            if ($token !== null && ($this->borrowedConnections[$connection] ?? null) === $token) {
                $this->discardConnection($key, $connection);
            }
            throw $e;
        } finally {
            if (! $bound && ! $session && ($this->borrowedConnections[$connection] ?? null) === $token) {
                $this->releaseConnection($connection);
            }
        }
    }

    /**
     * 当 $hasContextConnection 为 true 且命中上下文固定的连接时，返回值只能读取，
     * 不得对其调用 release()；结束会话请使用 endSession()。
     */
    public function getConnection(bool $hasContextConnection = false): RedisConnection
    {
        // 同步会话连接不归连接池管理，借出后无法 release()，因此不对外返回。
        if ($hasContextConnection && $this->isCoroutine()) {
            $bound = $this->context->get($this->getContextKey());
            if ($bound instanceof RedisConnection) {
                return $bound;
            }
        }
        return $this->redisPool->get();
    }

    /**
     * 结束当前协程绑定的会话并归还连接；没有会话时不做任何事。
     * 协程外不做任何事（同步会话用 close() 结束）。
     */
    public function endSession(): void
    {
        if (! $this->isCoroutine()) {
            return;
        }
        $key = $this->getContextKey();
        $connection = $this->context->get($key);
        if ($connection instanceof RedisConnection) {
            $this->releaseSession($key, $connection, $this->borrowedConnections[$connection] ?? null);
        }
    }

    /**
     * @throws Throwable
     */
    public function connect(): bool
    {
        return $this->__call(__FUNCTION__, func_get_args());
    }

    /**
     * @throws Throwable
     */
    public function reconnect(): bool
    {
        return $this->__call(__FUNCTION__, func_get_args());
    }

    /**
     * 协程内：结束当前协程的会话并把连接归还池（不关闭 socket）。
     * 协程外：关闭同步会话连接，后续命令回到池化模式。
     * @throws Throwable
     */
    public function close(): bool
    {
        if ($this->isCoroutine()) {
            $this->endSession();
            return true;
        }
        return $this->__call(__FUNCTION__, func_get_args());
    }

    /**
     * 返回绑定的原生 Redis 对象；连接会固定到当前上下文，直到会话结束或协程结束才归还，
     * 因此返回值在协程内独占，不会像取即还那样被其他协程复用。
     * @throws Throwable
     */
    public function getRaw(): ?Redis
    {
        return $this->__call(__FUNCTION__, func_get_args());
    }

    /**
     * 读取当前库的库号：有会话连接时读该连接，避免临时取连接读到的是别的连接的库号。
     * @throws Throwable
     */
    public function getDatabase(): int
    {
        return $this->__call(__FUNCTION__, func_get_args());
    }

    /**
     * 切换库：必须落到实际的连接上，因此走 select 命令（会绑定会话连接并在其上同步库号），
     * 而不是在临时取出的连接上设置属性后即归还。
     * @throws Throwable
     */
    public function setDatabase(int $db): void
    {
        if ($this->__call('select', [$db]) === false) {
            throw new RedisException('Redis database selection failed.');
        }
    }

    protected function isCoroutine(): bool
    {
        return $this->coroutine?->isCoroutine() ?? false;
    }

    protected function getContextKey(): string
    {
        return 'redis.connections.' . $this->config['name'];
    }

    /**
     * 结束会话并归还连接；defer 里的兜底归还靠 token 判断后自动跳过。
     */
    protected function releaseSession(string $key, RedisConnection $connection, ?object $token): void
    {
        if ($token === null || ($this->borrowedConnections[$connection] ?? null) !== $token) {
            return;
        }
        if ($this->context->get($key) === $connection) {
            $this->context->destroy($key);
        }
        $this->releaseConnection($connection);
    }

    protected function discardConnection(string $key, RedisConnection $connection): void
    {
        if ($this->isCoroutine() && $this->context->get($key) === $connection) {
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
        unset($this->borrowedConnections[$connection]);
        try {
            if (! $connection->isConnected()) {
                $connection->close();
            }
        } finally {
            $connection->release();
        }
    }

    protected function shouldUseSameConnection(string $name): bool
    {
        return in_array(strtolower($name), [
            'multi', 'pipeline', 'select', 'watch', 'unwatch', 'getraw',
            'subscribe', 'psubscribe', 'unsubscribe', 'punsubscribe',
            'ssubscribe', 'sunsubscribe',
        ], true);
    }

    /**
     * @param array<int, mixed> $arguments
     * @throws Throwable
     */
    private function callSynchronously(string $name, array $arguments): mixed
    {
        if ($this->synchronousConnection === null) {
            $connection = new RedisConnection($this->config);
            $connection->connect();
            $this->synchronousConnection = $connection;
        }
        $connection = $this->synchronousConnection;
        try {
            $result = $this->execute($connection, $name, $arguments);
            if ($connection->isSessionClosed()) {
                // 事务已收尾（或切回配置库），不再保留同步会话连接
                $this->finishSynchronousSession($connection);
            }
            return $result;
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

    /**
     * 同步会话收尾：恢复配置库号，避免切库状态被同进程的后续调用方继承；
     * 池里有空闲连接时不再保留这条会话连接，后续命令回到池化模式。
     */
    private function finishSynchronousSession(RedisConnection $connection): void
    {
        $connection->reset();
        if ($this->redisPool->getIdleCount() > 0) {
            $this->synchronousConnection = null;
            $connection->close();
        }
    }

    /**
     * @param array<int, mixed> $arguments
     * @throws Throwable
     */
    private function execute(RedisConnection $connection, string $name, array $arguments): mixed
    {
        $result = $connection->{$name}(...$arguments);
        $this->eventDispatcher?->dispatch(new CommandExecuted((string) $this->config['name'], $name, $arguments));
        return $result;
    }
}
