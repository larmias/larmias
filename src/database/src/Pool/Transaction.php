<?php

declare(strict_types=1);

namespace Larmias\Database\Pool;

use Larmias\Database\Connections\Connection;
use Larmias\Database\Contracts\TransactionInterface;
use Larmias\Database\Exceptions\TransactionException;
use function Larmias\Support\throw_if;
use Throwable;

class Transaction implements TransactionInterface
{
    /**
     * @var int
     */
    protected int $transCount = 0;

    /**
     * @param DbProxy $dbProxy
     */
    public function __construct(protected DbProxy $dbProxy)
    {
    }

    /**
     * 开启事务
     * @return void
     * @throws Throwable
     */
    public function beginTransaction(): void
    {
        if ($this->transCount === 0) {
            try {
                $connection = $this->getConnection();
                throw_if($connection->inTransaction(), TransactionException::class, 'Already in transaction');
                $connection->beginTransaction();
            } catch (Throwable $e) {
                $this->release();
                throw $e;
            }
        } else {
            $this->requireActiveConnection();
        }
        $this->transCount++;
    }

    /**
     * 提交事务
     * @return void
     * @throws Throwable
     */
    public function commit(): void
    {
        $connection = $this->requireActiveConnection();

        $this->transCount--;

        if ($this->transCount === 0) {
            try {
                $connection->commit();
            } catch (Throwable $e) {
                $connection->close();
                throw $e;
            } finally {
                $this->release();
            }
        }
    }

    /**
     * 回滚事务
     * @return void
     * @throws Throwable
     */
    public function rollback(): void
    {
        $connection = $this->requireActiveConnection();

        $this->transCount--;

        if ($this->transCount === 0) {
            try {
                $connection->rollback();
            } catch (Throwable $e) {
                $connection->close();
                throw $e;
            } finally {
                $this->release();
            }
        }
    }

    /**
     * 释放连接资源
     * @return void
     */
    public function release(): void
    {
        $this->transCount = 0;
        $connection = $this->getStartedConnection();
        $this->dbProxy->getContext()->destroy($this->dbProxy->getTransactionContextKey());
        $this->dbProxy->getContext()->destroy($this->dbProxy->getContextKey());
        $connection?->release();
    }

    /**
     * @return Connection
     */
    public function getConnection(): Connection
    {
        return $this->dbProxy->getContext()->remember($this->dbProxy->getContextKey(), function () {
            return $this->dbProxy->getConnection();
        });
    }

    private function requireActiveConnection(): Connection
    {
        $connection = $this->getStartedConnection();
        if ($connection === null || !$connection->inTransaction()) {
            $this->release();
            throw new TransactionException('Transaction committed or rolled back');
        }
        return $connection;
    }

    /**
     * 获取事务中已持有的连接，不会创建新连接
     * @return Connection|null
     */
    protected function getStartedConnection(): ?Connection
    {
        $connection = $this->dbProxy->getContext()->get($this->dbProxy->getContextKey());

        return $connection instanceof Connection ? $connection : null;
    }
}
