<?php

declare(strict_types=1);

namespace Larmias\Database\Pool;

use Generator;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Connections\Connection;
use Larmias\Database\Contracts\ExecuteResultInterface;
use Larmias\Database\Contracts\SequenceInterface;
use Larmias\Database\Exceptions\TransactionException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;
use Closure;
use function Larmias\Support\throw_unless;

class DbProxy implements ConnectionInterface, SequenceInterface
{
    /**
     * @var DbPool
     */
    protected DbPool $pool;

    /**
     * @var ContextInterface
     */
    protected ContextInterface $context;

    /**
     * @var EventDispatcherInterface|null
     */
    protected ?EventDispatcherInterface $eventDispatcher = null;

    /**
     * @param ContainerInterface $container
     * @param array $config
     * @throws Throwable
     */
    public function __construct(ContainerInterface $container, protected array $config)
    {
        $this->pool = new DbPool($container, $this->config['pool'] ?? [], $this->config);
        $this->context = $container->get(ContextInterface::class);
    }

    /**
     * @return bool
     */
    public function connect(): bool
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    /**
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    /**
     * @return bool
     */
    public function close(): bool
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    /**
     * @param string $sql
     * @param array $bindings
     * @return ExecuteResultInterface
     */
    public function execute(string $sql, array $bindings = []): ExecuteResultInterface
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    /**
     * @param string $sql
     * @param array $bindings
     * @return ExecuteResultInterface
     */
    public function query(string $sql, array $bindings = []): ExecuteResultInterface
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    public function cursor(string $sql, array $bindings = [], array $options = []): Generator
    {
        // 游标在迭代期间持有连接，迭代结束或中断后才归还连接池
        $connection = $this->getConnection();
        try {
            yield from $connection->cursor($sql, $bindings, $options);
        } finally {
            if (!$this->context->has($this->getContextKey())) {
                $connection->release();
            }
        }
    }

    /**
     * @param string $sql
     * @param array $bindings
     * @return string
     */
    public function buildSql(string $sql, array $bindings = []): string
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    /**
     * @param string|null $name
     * @param mixed|null $default
     * @return mixed
     */
    public function getConfig(?string $name = null, mixed $default = null): mixed
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    /**
     * 开启事务
     * @return void
     * @throws Throwable
     */
    public function beginTransaction(): void
    {
        /** @var Transaction $transaction */
        $transaction = $this->context->remember($this->getTransactionContextKey(), function () {
            return new Transaction($this);
        });

        $transaction->beginTransaction();
    }

    /**
     * 提交事务
     * @return void
     * @throws Throwable
     */
    public function commit(): void
    {
        $this->getTransaction()->commit();
    }


    /**
     * 回滚事务
     * @return void
     * @throws Throwable
     */
    public function rollback(): void
    {
        $this->getTransaction()->rollback();
    }

    /**
     * 获取上下文中的事务，未开启事务时抛出异常
     * @return Transaction
     * @throws Throwable
     */
    protected function getTransaction(): Transaction
    {
        $transaction = $this->context->get($this->getTransactionContextKey());
        throw_unless($transaction instanceof Transaction, TransactionException::class, 'Transaction not started');

        return $transaction;
    }


    /**
     * @param Closure $callback
     * @return mixed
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

    /**
     * @return bool
     */
    public function inTransaction(): bool
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    /**
     * 获取数据表信息
     * @param string $table
     * @param bool $force
     * @return array
     */
    public function getSchemaInfo(string $table, bool $force = false): array
    {
        return $this->call(__FUNCTION__, func_get_args());
    }

    /**
     * 显式写入自增主键后同步序列
     * @param string $table
     * @param string $column
     * @return void
     */
    public function syncSequence(string $table, string $column): void
    {
        // 只有实现了序列同步的驱动（目前是 PostgreSQL）需要处理，其它驱动直接跳过，避免多一次连接池取还
        if (! $this->pool->supportsSequence()) {
            return;
        }

        $connection = $this->getConnection();
        try {
            if ($connection instanceof SequenceInterface) {
                $connection->syncSequence($table, $column);
            }
        } finally {
            if (!$this->context->has($this->getContextKey())) {
                $connection->release();
            }
        }
    }

    /**
     * 是否支持事务保存点
     * @return bool
     */
    public function supportsSavepoints(): bool
    {
        return (bool)$this->call(__FUNCTION__, func_get_args());
    }

    /**
     * @param string $method
     * @param array $arguments
     * @return mixed
     */
    public function call(string $method, array $arguments): mixed
    {
        $connection = $this->getConnection();
        try {
            return $connection->{$method}(...$arguments);
        } finally {
            if (!$this->context->has($this->getContextKey())) {
                $connection->release();
            }
        }
    }

    /**
     * @return ContextInterface
     */
    public function getContext(): ContextInterface
    {
        return $this->context;
    }

    /**
     * @return Connection
     */
    public function getConnection(): Connection
    {
        $contextKey = $this->getContextKey();
        if ($this->context->has($contextKey)) {
            $connection = $this->context->get($contextKey);
            if (!$connection->inTransaction()) {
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

    /**
     * @return string
     */
    public function getContextKey(): string
    {
        return 'db.connections.' . $this->config['name'];
    }

    /**
     * @return string
     */
    public function getTransactionContextKey(): string
    {
        return 'db.transactions.' . $this->config['name'];
    }

    /**
     * @return EventDispatcherInterface|null
     */
    public function getEventDispatcher(): ?EventDispatcherInterface
    {
        return $this->eventDispatcher;
    }

    /**
     * @param EventDispatcherInterface $eventDispatcher
     * @return void
     */
    public function setEventDispatcher(EventDispatcherInterface $eventDispatcher): void
    {
        $this->eventDispatcher = $eventDispatcher;
        $this->pool->setEventDispatcher($eventDispatcher);
    }
}
