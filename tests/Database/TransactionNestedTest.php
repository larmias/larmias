<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Closure;
use Larmias\Database\Connections\Connection;
use Larmias\Database\Exceptions\TransactionException;
use Larmias\Database\Pool\DbProxy;
use Larmias\Database\Pool\Transaction;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class TransactionNestedTest extends TestCase
{
    public function testNestedCommitAndRollbackUseSavepoints(): void
    {
        $calls = [];
        $transaction = $this->newTransaction($this->newConnectionMock($calls, true));

        $transaction->beginTransaction();
        $transaction->beginTransaction();
        $transaction->rollback();
        $transaction->commit();

        $this->assertSame(['begin', 'begin', 'rollback', 'commit', 'release'], $calls);
    }

    public function testNestedRollbackWithoutSavepointsRejectsOuterCommit(): void
    {
        $calls = [];
        $transaction = $this->newTransaction($this->newConnectionMock($calls, false));

        $transaction->beginTransaction();
        $transaction->beginTransaction();
        $transaction->rollback();

        try {
            $transaction->commit();
            $this->fail('嵌套层已回滚且没有保存点时，最外层提交应当抛出异常');
        } catch (TransactionException $e) {
            $this->assertStringContainsString('savepoints are disabled', $e->getMessage());
        }

        // 最外层没有提交，而是整体回滚，随后释放连接
        $this->assertSame(['begin', 'rollback', 'release'], $calls);
    }

    public function testNestedCommitDoesNotClearRollbackOnly(): void
    {
        $calls = [];
        $transaction = $this->newTransaction($this->newConnectionMock($calls, false));

        $transaction->beginTransaction();
        $transaction->beginTransaction();
        $transaction->rollback();
        $transaction->beginTransaction();
        $transaction->commit();

        try {
            $transaction->commit();
            $this->fail('之前嵌套层的回滚不能被后续的提交抵消');
        } catch (TransactionException) {
        }

        $this->assertSame(['begin', 'rollback', 'release'], $calls);
    }

    public function testOuterRollbackAfterNestedRollbackWithoutSavepoints(): void
    {
        $calls = [];
        $transaction = $this->newTransaction($this->newConnectionMock($calls, false));

        $transaction->beginTransaction();
        $transaction->beginTransaction();
        $transaction->rollback();
        $transaction->rollback();

        $this->assertSame(['begin', 'rollback', 'release'], $calls);

        // 事务结束后标记被重置，下一个事务可以正常提交
        $transaction->beginTransaction();
        $transaction->commit();

        $this->assertSame(['begin', 'rollback', 'release', 'begin', 'commit', 'release'], $calls);
    }

    public function testRollbackFailureInsideCommitIsReported(): void
    {
        $calls = [];
        $connection = $this->newConnectionMock($calls, false, function () use (&$calls): void {
            $calls[] = 'rollback';
            throw new RuntimeException('connection lost');
        });
        $transaction = $this->newTransaction($connection);

        $transaction->beginTransaction();
        $transaction->beginTransaction();
        $transaction->rollback();

        try {
            $transaction->commit();
            $this->fail('整体回滚失败应当抛出原始异常');
        } catch (RuntimeException $e) {
            $this->assertSame('connection lost', $e->getMessage());
        }

        // 失败的连接被关闭，不再归还给连接池
        $this->assertSame(['begin', 'rollback', 'close', 'release'], $calls);
    }

    /**
     * @param array<int, string> $calls
     */
    protected function newConnectionMock(array &$calls, bool $savepoints, ?Closure $onRollback = null): Connection
    {
        $inTransaction = false;

        $connection = $this->createMock(Connection::class);
        $connection->method('supportsSavepoints')->willReturn($savepoints);
        $connection->method('inTransaction')->willReturnCallback(function () use (&$inTransaction): bool {
            return $inTransaction;
        });
        $connection->method('beginTransaction')->willReturnCallback(function () use (&$calls, &$inTransaction): void {
            $calls[] = 'begin';
            $inTransaction = true;
        });
        $connection->method('commit')->willReturnCallback(function () use (&$calls, &$inTransaction, $savepoints): void {
            $calls[] = 'commit';
            // 有保存点时内层提交只释放保存点，事务仍然存在
            $inTransaction = $inTransaction && $savepoints;
        });
        $connection->method('rollback')->willReturnCallback($onRollback ?? function () use (&$calls, &$inTransaction, $savepoints): void {
            $calls[] = 'rollback';
            $inTransaction = $inTransaction && $savepoints;
        });
        $connection->method('close')->willReturnCallback(function () use (&$calls): bool {
            $calls[] = 'close';
            return true;
        });
        $connection->method('release')->willReturnCallback(function () use (&$calls): bool {
            $calls[] = 'release';
            return true;
        });

        return $connection;
    }

    protected function newTransaction(Connection $connection): Transaction
    {
        $context = new ArrayContext();

        $proxy = $this->createMock(DbProxy::class);
        $proxy->method('getContext')->willReturn($context);
        $proxy->method('getContextKey')->willReturn('db.connections.test');
        $proxy->method('getTransactionContextKey')->willReturn('db.transactions.test');
        $proxy->method('getConnection')->willReturn($connection);

        return new Transaction($proxy);
    }
}
