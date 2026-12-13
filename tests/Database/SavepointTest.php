<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Larmias\Database\Connections\SqliteConnection;
use Larmias\Database\Exceptions\TransactionException;
use Larmias\Testing\TestCase;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

use function array_column;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SavepointTest extends TestCase
{
    protected const TABLE = 't_savepoint';

    protected function setUp(): void
    {
        // 内存 SQLite 不依赖外部服务
        $this->requireExtension('pdo_sqlite');
    }

    public function testSupportsSavepoints(): void
    {
        $this->assertTrue($this->newConnection()->supportsSavepoints());
        $this->assertFalse($this->newConnection(false)->supportsSavepoints());
    }

    public function testInnerCommitKeepsAllRows(): void
    {
        $connection = $this->newConnection();

        $connection->beginTransaction();
        $this->insertRow($connection, 'outer');
        $connection->beginTransaction();
        $this->insertRow($connection, 'inner');
        $connection->commit();
        $this->assertTrue($connection->inTransaction());

        $connection->commit();
        $this->assertFalse($connection->inTransaction());
        $this->assertSame(['outer', 'inner'], $this->names($connection));
    }

    public function testInnerRollbackOnlyRevertsInnerRows(): void
    {
        $connection = $this->newConnection();

        $connection->beginTransaction();
        $this->insertRow($connection, 'outer');
        $connection->beginTransaction();
        $this->insertRow($connection, 'inner');
        $connection->rollback();
        $this->assertTrue($connection->inTransaction());

        $this->insertRow($connection, 'outer2');
        $connection->commit();

        $this->assertSame(['outer', 'outer2'], $this->names($connection));
    }

    public function testOuterRollbackRevertsCommittedInnerRows(): void
    {
        $connection = $this->newConnection();

        $connection->beginTransaction();
        $this->insertRow($connection, 'outer');
        $connection->beginTransaction();
        $this->insertRow($connection, 'inner');
        $connection->commit();

        $connection->rollback();

        $this->assertFalse($connection->inTransaction());
        $this->assertSame([], $this->names($connection));
    }

    public function testNestedClosureRollbackIsIsolated(): void
    {
        $connection = $this->newConnection();

        $connection->transaction(function () use ($connection) {
            $this->insertRow($connection, 'outer');

            try {
                $connection->transaction(function () use ($connection) {
                    $this->insertRow($connection, 'inner');
                    throw new RuntimeException('inner failed');
                });
            } catch (RuntimeException) {
            }

            $this->insertRow($connection, 'outer2');
        });

        $this->assertFalse($connection->inTransaction());
        $this->assertSame(['outer', 'outer2'], $this->names($connection));
    }

    public function testNestedRollbackWithoutSavepointsRollsBackEverything(): void
    {
        $connection = $this->newConnection(false);

        $connection->beginTransaction();
        $this->insertRow($connection, 'outer');
        $connection->beginTransaction();
        $this->insertRow($connection, 'inner');
        $connection->rollback();

        // 没有保存点时内层无法单独撤销：最外层提交改为整体回滚，并明确告知调用方
        try {
            $connection->commit();
            $this->fail('嵌套层已回滚且没有保存点时，最外层提交应当抛出异常');
        } catch (TransactionException $e) {
            $this->assertStringContainsString('savepoints are disabled', $e->getMessage());
        }

        $this->assertFalse($connection->inTransaction());
        $this->assertSame([], $this->names($connection));

        // 连接可以继续使用
        $this->insertRow($connection, 'after');
        $this->assertSame(['after'], $this->names($connection));
    }

    public function testNestedClosureRollbackWithoutSavepointsIsNotCommitted(): void
    {
        $connection = $this->newConnection(false);

        try {
            $connection->transaction(function () use ($connection) {
                $this->insertRow($connection, 'outer');

                try {
                    $connection->transaction(function () use ($connection) {
                        $this->insertRow($connection, 'inner');
                        throw new RuntimeException('inner failed');
                    });
                } catch (RuntimeException) {
                    // 外层吞掉了内层的异常并继续执行
                }
            });
            $this->fail('内层事务失败且没有保存点时，外层提交应当抛出异常');
        } catch (TransactionException $e) {
            $this->assertStringContainsString('savepoints are disabled', $e->getMessage());
        }

        // 内层写入的数据没有被外层一并提交
        $this->assertFalse($connection->inTransaction());
        $this->assertSame([], $this->names($connection));
    }

    public function testNestedRollbackWithoutSavepointsFollowedByOuterRollback(): void
    {
        $connection = $this->newConnection(false);

        $connection->beginTransaction();
        $this->insertRow($connection, 'outer');
        $connection->beginTransaction();
        $this->insertRow($connection, 'inner');
        $connection->rollback();
        $connection->rollback();

        $this->assertFalse($connection->inTransaction());
        $this->assertSame([], $this->names($connection));
    }

    public function testCommitWithoutTransactionThrows(): void
    {
        $this->expectException(TransactionException::class);

        $this->newConnection()->commit();
    }

    public function testRollbackWithoutTransactionThrows(): void
    {
        $this->expectException(TransactionException::class);

        $this->newConnection()->rollback();
    }

    protected function newConnection(bool $savepoints = true): SqliteConnection
    {
        $connection = new SqliteConnection([
            'database' => ':memory:',
            'savepoints' => $savepoints,
        ]);

        $connection->execute('CREATE TABLE ' . self::TABLE . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL
        )');

        return $connection;
    }

    protected function insertRow(SqliteConnection $connection, string $name): void
    {
        $connection->execute('INSERT INTO ' . self::TABLE . ' (name) VALUES (?)', [$name]);
    }

    protected function names(SqliteConnection $connection): array
    {
        $rows = $connection->query('SELECT name FROM ' . self::TABLE . ' ORDER BY id')->getResultSet();

        return array_column($rows, 'name');
    }
}
