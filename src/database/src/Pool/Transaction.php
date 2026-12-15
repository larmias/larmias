<?php

declare(strict_types=1);

namespace Larmias\Database\Pool;

use Larmias\Database\Connections\Connection;
use Larmias\Database\Contracts\TransactionInterface;
use Larmias\Database\Exceptions\PostCommitException;
use Larmias\Database\Exceptions\TransactionException;
use Closure;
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

    /** @var array<int, array<int, array{commit: Closure, rollback: ?Closure}>> */
    protected array $afterCommitCallbacks = [];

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
        $this->afterCommitCallbacks[$this->transCount] ??= [];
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
                $this->releaseAfterFailure();
                throw $e;
            }

            $this->transCount = 0;
            $releaseError = null;
            try {
                $this->release();
            } catch (Throwable $e) {
                $releaseError = $e;
            }

            throw new TransactionException(
                'Transaction rolled back: a nested transaction rolled back while savepoints are disabled',
                [],
                '',
                10500,
                $releaseError
            );
        }

        $callbacks = [];
        $commitError = null;
        try {
            $this->dbProxy->closeActiveCursors();
            if ($this->transCount === 1 || $connection->supportsSavepoints()) {
                $connection->commit();
            }
        } catch (PostCommitException $e) {
            // 数据已提交，提交后监听器失败不能触发回滚回调或跳过提交回调
            $commitError = $e;
        } catch (Throwable $e) {
            $connection->close();
            $this->releaseAfterFailure();
            throw $e;
        }

        if ($this->transCount > 1) {
            $callbacks = $this->afterCommitCallbacks[$this->transCount] ?? [];
            unset($this->afterCommitCallbacks[$this->transCount]);
            $this->afterCommitCallbacks[$this->transCount - 1] = array_merge(
                $this->afterCommitCallbacks[$this->transCount - 1] ?? [],
                $callbacks
            );
        } else {
            $callbacks = $this->afterCommitCallbacks[$this->transCount] ?? [];
            unset($this->afterCommitCallbacks[$this->transCount]);
        }

        $this->transCount--;

        if ($this->transCount === 0) {
            $this->release();
            try {
                $this->runAfterCommitCallbacks($callbacks);
            } catch (Throwable $e) {
                $commitError ??= $e;
            }
            if ($commitError !== null) {
                throw $commitError;
            }
        } elseif ($commitError !== null) {
            throw $commitError;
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
            $this->dbProxy->closeActiveCursors();
            if ($this->transCount === 1 || $connection->supportsSavepoints()) {
                $connection->rollback();
            } else {
                // 没有保存点时内层无法单独撤销，整条事务只能回滚
                $this->rollbackOnly = true;
            }
        } catch (Throwable $e) {
            $connection->close();
            $this->releaseAfterFailure();
            throw $e;
        }

        $callbacks = $this->afterCommitCallbacks[$this->transCount] ?? [];
        unset($this->afterCommitCallbacks[$this->transCount]);

        $this->transCount--;

        $rollbackError = null;
        try {
            if ($this->transCount === 0) {
                $this->release();
            }
        } catch (Throwable $e) {
            $rollbackError = $e;
        }

        try {
            $this->runAfterRollbackCallbacks($callbacks);
        } catch (Throwable $e) {
            $rollbackError ??= $e;
        }

        if ($rollbackError !== null) {
            throw $rollbackError;
        }
    }

    /**
     * 释放连接资源
     * @return void
     */
    public function release(): void
    {
        $callbacks = [];
        foreach ($this->afterCommitCallbacks as $transactionCallbacks) {
            $callbacks = array_merge($callbacks, $transactionCallbacks);
        }
        $this->transCount = 0;
        $this->rollbackOnly = false;
        $this->afterCommitCallbacks = [];
        $connection = $this->getStartedConnection();
        $this->dbProxy->closeActiveCursors();
        $this->dbProxy->getContext()->destroy($this->dbProxy->getTransactionContextKey());
        $this->dbProxy->getContext()->destroy($this->dbProxy->getContextKey());
        $connection?->release();
        $this->runAfterRollbackCallbacks($callbacks);
    }

    /**
     * 失败路径清理时，避免回滚回调异常覆盖原始异常
     * @return void
     */
    protected function releaseAfterFailure(): void
    {
        try {
            $this->release();
        } catch (Throwable) {
        }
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

    /**
     * Register a callback for the outermost successful commit.
     *
     * @param Closure $callback
     * @param Closure|null $onRollback
     * @return void
     */
    public function afterCommit(Closure $callback, ?Closure $onRollback = null): void
    {
        if (!$this->hasActiveTransaction()) {
            throw new TransactionException('Transaction not started');
        }

        $this->afterCommitCallbacks[$this->transCount][] = [
            'commit' => $callback,
            'rollback' => $onRollback,
        ];
    }

    /**
     * Check whether a transaction is active in this context.
     *
     * @return bool
     */
    public function hasActiveTransaction(): bool
    {
        return $this->transCount > 0;
    }

    /**
     * Run every callback after commit and rethrow the first failure.
     *
     * @param array<int, array{commit: Closure, rollback: ?Closure}> $callbacks
     * @return void
     * @throws Throwable
     */
    protected function runAfterCommitCallbacks(array $callbacks): void
    {
        $exception = null;
        foreach ($callbacks as $item) {
            try {
                $item['commit']();
            } catch (Throwable $e) {
                $exception ??= $e;
            }
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Notify registered callbacks that their transaction scope rolled back.
     *
     * @param array<int, array{commit: Closure, rollback: ?Closure}> $callbacks
     * @return void
     */
    protected function runAfterRollbackCallbacks(array $callbacks): void
    {
        $exception = null;
        foreach ($callbacks as $item) {
            try {
                $item['rollback']?->__invoke();
            } catch (Throwable $e) {
                $exception ??= $e;
            }
        }

        if ($exception !== null) {
            throw $exception;
        }
    }

    private function requireActiveConnection(): Connection
    {
        $connection = $this->getStartedConnection();
        if ($connection === null || !$connection->inTransaction()) {
            $this->releaseAfterFailure();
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
