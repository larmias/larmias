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
     * 关闭保存点时嵌套层已回滚：整体事务不能再提交
     * @var bool
     */
    protected bool $rollbackOnly = false;

    /**
     * @param DbProxy $dbProxy
     */
    public function __construct(protected DbProxy $dbProxy)
    {
    }

    /**
     * 开启事务，嵌套时使用保存点
     * @return void
     * @throws Throwable
     */
    public function beginTransaction(): void
    {
        if ($this->transCount === 0) {
            $connection = $this->getConnection();
            try {
                throw_if($connection->inTransaction(), TransactionException::class, 'Already in transaction');
                $connection->beginTransaction();
            } catch (Throwable $e) {
                $this->release();
                throw $e;
            }
        } else {
            $connection = $this->requireActiveConnection();
            if ($connection->supportsSavepoints()) {
                try {
                    $connection->beginTransaction();
                } catch (Throwable $e) {
                    $connection->close();
                    $this->release();
                    throw $e;
                }
            }
        }
        $this->transCount++;
    }

    /**
     * 提交事务，嵌套时释放保存点
     * @return void
     * @throws Throwable
     */
    public function commit(): void
    {
        $connection = $this->requireActiveConnection();

        if ($this->transCount === 1 && $this->rollbackOnly) {
            // 嵌套层已回滚而又没有保存点可用：只能整体回滚，并让调用方知道事务没有提交
            try {
                $connection->rollback();
            } catch (Throwable $e) {
                $connection->close();
                $this->release();
                throw $e;
            }

            $this->transCount = 0;
            $this->release();

            throw new TransactionException('Transaction rolled back: a nested transaction rolled back while savepoints are disabled');
        }

        try {
            if ($this->transCount === 1 || $connection->supportsSavepoints()) {
                $connection->commit();
            }
        } catch (Throwable $e) {
            $connection->close();
            $this->release();
            throw $e;
        }

        $this->transCount--;

        if ($this->transCount === 0) {
            $this->release();
        }
    }

    /**
     * 回滚事务，嵌套时回滚到保存点
     * @return void
     * @throws Throwable
     */
    public function rollback(): void
    {
        $connection = $this->requireActiveConnection();

        try {
            if ($this->transCount === 1 || $connection->supportsSavepoints()) {
                $connection->rollback();
            } else {
                // 没有保存点时内层无法单独撤销，整条事务只能回滚
                $this->rollbackOnly = true;
            }
        } catch (Throwable $e) {
            $connection->close();
            $this->release();
            throw $e;
        }

        $this->transCount--;

        if ($this->transCount === 0) {
            $this->release();
        }
    }

    /**
     * 释放连接资源
     * @return void
     */
    public function release(): void
    {
        $this->transCount = 0;
        $this->rollbackOnly = false;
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
