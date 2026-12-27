<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Connections;

use Larmias\Database\Connections\SqliteConnection;
use Larmias\Database\Exceptions\TransactionException;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * 语句失败后的重试判定与保存点语句失败的异常包装.
 *
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class StatementFailureTest extends TestCase
{
    public function testDeadlockIsRetryable(): void
    {
        $connection = $this->newConnection();

        $this->assertTrue($connection->retryable(new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction')));
        $this->assertTrue($connection->retryable(new PDOException('ERROR:  deadlock detected (SQLSTATE 40P01) Resource deadlock avoided')));
    }

    public function testLockWaitTimeoutIsNotRetried(): void
    {
        $connection = $this->newConnection();

        // 失败的那次已经等满了锁等待超时时间，立即重试只会再等同样长
        $this->assertFalse($connection->retryable(new PDOException('SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction')));
        $this->assertFalse($connection->retryable(new PDOException('ERROR:  canceling statement due to lock timeout (SQLSTATE 55P03)')));
        $this->assertFalse($connection->retryable(new PDOException('query_wait_timeout')));
    }

    public function testOtherErrorsAreNotRetried(): void
    {
        $connection = $this->newConnection();

        $this->assertFalse($connection->retryable(new PDOException('SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry')));
        $this->assertFalse($connection->retryable(new PDOException('SQLSTATE[42S02]: Base table or view not found')));
    }

    public function testFailedSavepointStatementIsReportedAsTransactionException(): void
    {
        $connection = $this->newConnection();
        $connection->connect();

        $connection->beginTransaction();
        $connection->beginTransaction();
        // 绕过连接层释放保存点，让连接层的 RELEASE SAVEPOINT 必然失败
        $connection->getPdo()->exec('RELEASE SAVEPOINT savepoint_1');

        try {
            $connection->commit();
            $this->fail('保存点已不存在时内层提交应抛出异常');
        } catch (TransactionException $e) {
            $this->assertStringStartsWith('Transaction savepoint failed: RELEASE SAVEPOINT savepoint_1', $e->getMessage());
            $this->assertInstanceOf(PDOException::class, $e->getPrevious(), '原始的 PDO 错误应作为 previous 保留');
            $this->assertSame('RELEASE SAVEPOINT savepoint_1', $e->getSql());
        }

        // 保存点已丢失，最外层事务本身仍然存在；代理层遇到这种失败会关闭连接，这里直接关闭收尾
        $this->assertTrue($connection->inTransaction());
        $connection->close();
        $this->assertFalse($connection->inTransaction());
    }

    private function newConnection(): SqliteConnection
    {
        return new class(['database' => ':memory:', 'savepoints' => true]) extends SqliteConnection {
            public function retryable(Throwable $error): bool
            {
                return $this->isRetryable($error);
            }
        };
    }
}
