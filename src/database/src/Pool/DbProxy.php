<?php

declare(strict_types=1);

namespace Larmias\Database\Pool;

use Closure;
use Generator;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Database\Connections\Connection;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Contracts\ExecuteResultInterface;
use Larmias\Database\Contracts\SequenceInterface;
use Larmias\Database\Exceptions\TransactionException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function Larmias\Support\throw_unless;
use function spl_object_id;

class DbProxy implements ConnectionInterface, SequenceInterface
{
    protected DbPool $pool;

    protected ContextInterface $context;

    protected ?EventDispatcherInterface $eventDispatcher = null;

    protected ?CoroutineInterface $coroutine = null;

    /**
     * @param array<mixed> $config
     * @throws Throwable
     */
    public function __construct(ContainerInterface $container, protected array $config)
    {
        $this->pool = new DbPool($container, $this->config['pool'] ?? [], $this->config);
        $this->context = $container->get(ContextInterface::class);
        if ($container->has(CoroutineInterface::class)) {
            $this->coroutine = $container->get(CoroutineInterface::class);
        }
    }

    public function connect(): bool
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    public function isConnected(): bool
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    public function close(): bool
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    /**
     * @param array<mixed> $bindings
     */
    public function execute(string $sql, array $bindings = []): ExecuteResultInterface
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    /**
     * @param array<mixed> $bindings
     */
    public function query(string $sql, array $bindings = []): ExecuteResultInterface
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    public function cursor(string $sql, array $bindings = [], array $options = []): Generator
    {
        $handle = new CursorHandle();
        $generator = $this->runCursor($sql, $bindings, $options, $handle);
        $handle->setGenerator($generator);
        return $generator;
    }

    /**
     * 关闭当前上下文事务内所有活动游标，避免连接归还后再被游标持有或重复归还.
     */
    public function closeActiveCursors(): void
    {
        $key = $this->getCursorContextKey();
        if (! $this->context->has($key)) {
            return;
        }
        $cursors = $this->context->get($key, []);
        $this->context->destroy($key);
        foreach ($cursors as $cursor) {
            if ($cursor instanceof CursorHandle) {
                $cursor->close();
            }
        }
    }

    /**
     * @param array<mixed> $bindings
     */
    public function buildSql(string $sql, array $bindings = []): string
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    public function getConfig(?string $name = null, mixed $default = null): mixed
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    /**
     * 开启事务
     * @throws Throwable
     */
    public function beginTransaction(): void
    {
        if (! $this->context->has($this->getTransactionContextKey())) {
            $transaction = new Transaction($this);
            $this->context->set($this->getTransactionContextKey(), $transaction);
            $this->releaseOnCoroutineEnd($transaction);
        }

        /** @var Transaction $transaction */
        $transaction = $this->context->get($this->getTransactionContextKey());
        $transaction->beginTransaction();
    }

    /**
     * 提交事务
     * @throws Throwable
     */
    public function commit(): void
    {
        $this->getTransaction()->commit();
    }

    /**
     * 回滚事务
     * @throws Throwable
     */
    public function rollback(): void
    {
        $this->getTransaction()->rollback();
    }

    /**
     * Check whether this context has an active transaction.
     */
    public function hasActiveTransaction(): bool
    {
        $transaction = $this->context->get($this->getTransactionContextKey());
        return $transaction instanceof Transaction && $transaction->hasActiveTransaction();
    }

    /**
     * Register a callback on this connection's active transaction.
     */
    public function afterCommit(Closure $callback, ?Closure $onRollback = null): bool
    {
        $transaction = $this->context->get($this->getTransactionContextKey());
        if (! $transaction instanceof Transaction || ! $transaction->hasActiveTransaction()) {
            return false;
        }

        $transaction->afterCommit($callback, $onRollback);
        return true;
    }

    /**
     * @throws Throwable
     */
    public function transaction(Closure $callback): mixed
    {
        $this->beginTransaction();
        try {
            $result = $callback();
            $this->commit();
            return $result;
        } catch (Throwable $e) {
            if ($this->context->has($this->getTransactionContextKey())) {
                try {
                    $this->rollback();
                } catch (Throwable) {
                    // Transaction cleanup has run. Preserve the original failure.
                }
            }
            throw $e;
        }
    }

    public function inTransaction(): bool
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    /**
     * 获取数据表信息.
     * @return array<mixed>
     */
    public function getSchemaInfo(string $table, bool $force = false): array
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    /**
     * 显式写入自增主键后同步序列.
     */
    public function syncSequence(string $table, string $column): void
    {
        // 只有实现了序列同步的驱动（目前是 PostgreSQL）需要处理，其它驱动直接跳过，避免多一次连接池取还
        if (! $this->pool->supportsSequence()) {
            return;
        }

        $this->withConnection(function (Connection $connection) use ($table, $column): void {
            if ($connection instanceof SequenceInterface) {
                $connection->syncSequence($table, $column);
            }
        });
    }

    /**
     * 是否支持事务保存点.
     */
    public function supportsSavepoints(): bool
    {
        return (bool) $this->call(__FUNCTION__, func_get_args());
    }

    /**
     * @param array<mixed> $arguments
     */
    public function call(string $method, array $arguments): mixed
    {
        return $this->withConnection(function (Connection $connection) use ($method, $arguments): mixed {
            return $connection->{$method}(...$arguments);
        });
    }

    public function getContext(): ContextInterface
    {
        return $this->context;
    }

    public function getConnection(): Connection
    {
        $contextKey = $this->getContextKey();
        if ($this->context->has($contextKey)) {
            $connection = $this->context->get($contextKey);
            if (! $connection->inTransaction()) {
                throw new TransactionException('Transaction is no longer active');
            }
            return $connection;
        }
        /** @var Connection $connection */
        $connection = $this->pool->get();

        if ($this->eventDispatcher !== null) {
            $connection->setEventDispatcher($this->eventDispatcher);
        }

        return $connection;
    }

    public function getContextKey(): string
    {
        return 'db.connections.' . $this->config['name'];
    }

    public function getTransactionContextKey(): string
    {
        return 'db.transactions.' . $this->config['name'];
    }

    public function getEventDispatcher(): ?EventDispatcherInterface
    {
        return $this->eventDispatcher;
    }

    public function setEventDispatcher(EventDispatcherInterface $eventDispatcher): void
    {
        $this->eventDispatcher = $eventDispatcher;
        $this->pool->setEventDispatcher($eventDispatcher);
    }

    protected function getCursorContextKey(): string
    {
        return 'db.cursors.' . $this->config['name'];
    }

    /**
     * 获取上下文中的事务，未开启事务时抛出异常.
     * @throws Throwable
     */
    protected function getTransaction(): Transaction
    {
        $transaction = $this->context->get($this->getTransactionContextKey());
        throw_unless($transaction instanceof Transaction, TransactionException::class, 'Transaction not started');

        return $transaction;
    }

    /**
     * 协程结束时事务仍未提交或回滚：回滚并归还连接.
     *
     * 事务连接随协程上下文一起销毁，连接池并不知道，不兜底的话池名额会永久泄漏.
     */
    protected function releaseOnCoroutineEnd(Transaction $transaction): void
    {
        if ($this->coroutine === null || ! $this->coroutine->isCoroutine()) {
            return;
        }

        $this->coroutine->defer(static function () use ($transaction): void {
            $transaction->rollbackIfActive();
        });
    }

    /**
     * 按本次调用借用的连接租约归还，不依赖可能被查询事件改变的事务上下文.
     */
    protected function withConnection(Closure $callback): mixed
    {
        $borrowed = ! $this->context->has($this->getContextKey());
        $connection = $this->getConnection();
        try {
            return $callback($connection);
        } finally {
            if ($borrowed) {
                $connection->release();
            }
        }
    }

    /**
     * 游标迭代期间持有连接，按创建时归属归还连接或注册到当前事务
     * @param array<mixed> $bindings
     * @param array<mixed> $options
     */
    private function runCursor(string $sql, array $bindings, array $options, CursorHandle $handle): Generator
    {
        $inTransaction = $this->context->has($this->getContextKey());
        $connection = $this->getConnection();
        $handle->bind($connection, $inTransaction, function () use ($handle): void {
            $this->unregisterCursor($handle);
        });
        if ($inTransaction) {
            $this->registerCursor($handle);
        }
        try {
            yield from $connection->cursor($sql, $bindings, $options);
        } finally {
            $handle->finish();
        }
    }

    private function registerCursor(CursorHandle $handle): void
    {
        $key = $this->getCursorContextKey();
        $cursors = $this->context->get($key, []);
        $cursors[spl_object_id($handle)] = $handle;
        $this->context->set($key, $cursors);
    }

    private function unregisterCursor(CursorHandle $handle): void
    {
        $key = $this->getCursorContextKey();
        if (! $this->context->has($key)) {
            return;
        }
        $cursors = $this->context->get($key, []);
        unset($cursors[spl_object_id($handle)]);
        if ($cursors === []) {
            $this->context->destroy($key);
        } else {
            $this->context->set($key, $cursors);
        }
    }
}
