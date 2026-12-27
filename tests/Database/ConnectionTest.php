<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Larmias\Contracts\ConfigInterface;
use Larmias\Database\Connections\Schema;
use Larmias\Database\Connections\SqliteConnection;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\DbManager;
use Larmias\Database\Exceptions\PDOException;
use Larmias\Database\Exceptions\StatementOutcomeUnknownException;
use Larmias\Database\Exceptions\TransactionException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\Group;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Throwable;

class LostReplyStatement extends PDOStatement
{
    public function execute(?array $params = null): bool
    {
        parent::execute($params);
        throw new \PDOException('Lost connection after execution');
    }
}

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class ConnectionTest extends TestCase
{
    /**
     * 连接测试专用表，避免污染其它测试数据.
     */
    protected const TABLE = 't_connection_test';

    protected DbManager $managerWithoutSavepoints;

    protected function setUp(): void
    {
        parent::setUp();

        // 连接池心跳是 Swoole 定时器，会让 Swoole\Coroutine\run() 无法退出，这里使用关闭心跳的独立连接池
        $container = $this->container();
        $config = $container->get(ConfigInterface::class)->get('database', []);
        foreach ($config['connections'] ?? [] as $name => $connection) {
            $config['connections'][$name]['pool']['heartbeat'] = 0.0;
        }

        $this->manager = new DbManager($container, $config);
        $this->manager->setEventDispatcher($container->get(EventDispatcherInterface::class));

        // 关闭保存点的连接池，用于验证嵌套事务的整体回滚
        foreach ($config['connections'] ?? [] as $name => $connection) {
            $config['connections'][$name]['savepoints'] = false;
        }
        $this->managerWithoutSavepoints = new DbManager($container, $config);
        $this->managerWithoutSavepoints->setEventDispatcher($container->get(EventDispatcherInterface::class));

        // 在协程外预热连接池：Swoole\Coroutine\Channel / 协程内创建的 PDO 在协程运行时结束后析构会段错误
        $connection = $this->getConnection();
        $connection->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        $connection->execute('CREATE TABLE ' . self::TABLE . ' (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `name` varchar(50) NOT NULL DEFAULT \'\',
            `score` decimal(10,2) NOT NULL DEFAULT 0,
            `flag` tinyint(1) NOT NULL DEFAULT 0,
            `created_at` datetime DEFAULT NULL,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $connection->execute('INSERT INTO ' . self::TABLE . ' (name, score, flag) VALUES (?, ?, ?)', ['first', 1.5, 1]);
        $connection->execute('INSERT INTO ' . self::TABLE . ' (name, score, flag) VALUES (?, ?, ?)', ['second', 2.5, 0]);

        $this->getConnectionWithoutSavepoints()->query('select 1');
    }

    protected function tearDown(): void
    {
        try {
            $this->getConnection()->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        } catch (Throwable) {
        }

        parent::tearDown();
    }

    /**
     * @throws Throwable
     */
    public function testQuery(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();
            $result = $connection->query('select * from ' . self::TABLE . ' where id = ?', [1]);

            $this->assertSame('select * from ' . self::TABLE . ' where id = ?', $result->getExecuteSql());
            $this->assertSame([1], $result->getExecuteBindings());

            $list = $result->getResultSet();
            $this->assertCount(1, $list);
            $this->assertSame(1, $list[0]['id']);
            $this->assertSame('first', $list[0]['name']);
        });
    }

    /**
     * @throws Throwable
     */
    public function testLostWriteReplyIsNotReplayed(): void
    {
        $connection = new SqliteConnection(['database' => ':memory:']);
        $connection->connect();
        $pdo = $connection->getPdo();
        $pdo->exec('CREATE TABLE writes (id INTEGER PRIMARY KEY)');
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [LostReplyStatement::class]);

        try {
            $connection->execute('INSERT INTO writes DEFAULT VALUES');
            self::fail('Expected an unknown statement outcome');
        } catch (StatementOutcomeUnknownException $e) {
            self::assertInstanceOf(\PDOException::class, $e->getPrevious());
        }
        self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM writes')->fetchColumn());
    }

    public function testTransactionCanRestartAfterConnectionLoss(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();
            $failure = new RuntimeException('connection lost');
            try {
                $connection->transaction(function () use ($connection, $failure) {
                    $connection->close();
                    throw $failure;
                });
                self::fail('Expected transaction failure');
            } catch (RuntimeException $e) {
                self::assertSame($failure, $e);
            }
            $connection->beginTransaction();
            self::assertTrue($connection->inTransaction());
            $connection->execute('DELETE FROM ' . self::TABLE);
            try {
                $connection->rollback();
                self::assertSame(2, $this->countRows());
            } finally {
                // The replacement PDO belongs to this coroutine on Windows Swoole.
                $connection->close();
            }
        });
    }

    public function testExecute(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();

            $result = $connection->execute('insert into ' . self::TABLE . ' (name, score) values (?, ?)', ['third', 3.5]);
            $this->assertSame(1, $result->getRowCount());
            $this->assertNotNull($result->getInsertId());

            $result = $connection->execute('update ' . self::TABLE . ' set name = :name where id = :id', [
                'name' => 'updated',
                'id' => 1,
            ]);
            $this->assertSame(1, $result->getRowCount());
            $this->assertNull($result->getInsertId());

            $result = $connection->execute('delete from ' . self::TABLE . ' where id = ?', [2]);
            $this->assertSame(1, $result->getRowCount());

            $this->assertSame(2, $this->countRows());
        });
    }

    /**
     * @throws Throwable
     */
    public function testQueryException(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();

            try {
                $connection->query('select * from not_exists_table where id = ?', [1]);
                $this->fail('查询不存在的表应当抛出异常');
            } catch (PDOException $e) {
                $this->assertInstanceOf(\PDOException::class, $e->getPrevious());
                $this->assertStringContainsString('not_exists_table', $e->getSql());
                $this->assertStringContainsString('id = 1', $e->getSql());
            }

            // 异常之后连接仍然可用
            $this->assertSame(2, $this->countRows());
        });
    }

    /**
     * @throws Throwable
     */
    public function testBuildSql(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();

            $sql = $connection->buildSql('select * from t where name = ? and note = "?" and score = ?', ["o'brien", 2]);
            $this->assertMatchesRegularExpression('/name = \'.*brien.*\' and note/', $sql);
            $this->assertStringContainsString('note = "?"', $sql);
            $this->assertStringContainsString('score = 2', $sql);

            $sql = $connection->buildSql('select * from t where id = :id and id_card = :id_card', [
                'id' => 1,
                'id_card' => 'no',
            ]);
            $this->assertStringContainsString('id = 1', $sql);
            $this->assertStringContainsString("id_card = 'no'", $sql);
        });
    }

    /**
     * @throws Throwable
     */
    public function testCursor(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();

            $names = [];
            foreach ($connection->cursor('select * from ' . self::TABLE . ' order by id') as $result) {
                $names[] = $result->getResultSet()['name'];
            }
            $this->assertSame(['first', 'second'], $names);

            // 提前中断后连接仍可继续使用
            foreach ($connection->cursor('select * from ' . self::TABLE . ' order by id') as $result) {
                break;
            }
            $this->assertSame(2, $this->countRows());
        });
    }

    /**
     * @throws Throwable
     */
    public function testUnbufferedCursor(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();

            $names = [];
            foreach ($connection->cursor('select * from ' . self::TABLE . ' order by id', [], ['unbuffered' => true]) as $result) {
                $names[] = $result->getResultSet()['name'];
            }
            $this->assertSame(['first', 'second'], $names);

            foreach ($connection->cursor('select * from ' . self::TABLE . ' order by id', [], ['unbuffered' => true]) as $result) {
                break;
            }
            $this->assertSame(2, $this->countRows());
        });
    }

    /**
     * @throws Throwable
     */
    public function testGetSchemaInfo(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();

            $schema = $connection->getSchemaInfo(self::TABLE, true);
            $this->assertSame(['id', 'name', 'score', 'flag', 'created_at'], $schema['fields']);
            $this->assertSame(['id'], $schema['primaryKey']);
            $this->assertSame(['id'], $schema['autoIncr']);
            $this->assertSame('int', $schema['type']['id']);
            $this->assertSame('string', $schema['type']['name']);
            $this->assertSame('float', $schema['type']['score']);
            $this->assertSame('datetime', $schema['type']['created_at']);

            $connection->execute('ALTER TABLE ' . self::TABLE . ' ADD COLUMN `extra` varchar(20) DEFAULT NULL');
            $this->assertSame($schema['fields'], $connection->getSchemaInfo(self::TABLE)['fields']);
            Schema::flush();
            $this->assertContains('extra', $connection->getSchemaInfo(self::TABLE)['fields']);
        });
    }

    /**
     * @throws Throwable
     */
    public function testGetConfig(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();

            $this->assertSame('mysql', $connection->getConfig('type'));
            // 表前缀来自连接配置，不假定具体环境使用的前缀
            $config = $this->container()->get(ConfigInterface::class)->get('database', []);
            $this->assertSame($config['connections']['mysql']['prefix'], $connection->getConfig('prefix'));
            $this->assertSame('default', $connection->getConfig('not_exists', 'default'));
            $this->assertIsArray($connection->getConfig());
        });
    }

    /**
     * @throws Throwable
     */
    public function testTransactionCommit(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();
            $this->assertFalse($connection->inTransaction());

            $connection->beginTransaction();
            $this->assertTrue($connection->inTransaction());
            $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['committed']);
            $connection->commit();

            $this->assertFalse($connection->inTransaction());
            $this->assertSame(1, $this->countRows("name = 'committed'"));
        });
    }

    /**
     * @throws Throwable
     */
    public function testTransactionRollback(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();

            $connection->beginTransaction();
            $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['rollback']);
            $connection->rollback();

            $this->assertFalse($connection->inTransaction());
            $this->assertSame(0, $this->countRows("name = 'rollback'"));
        });
    }

    /**
     * 嵌套事务使用 SAVEPOINT，内层提交只释放保存点，最外层提交后全部生效.
     * @throws Throwable
     */
    public function testNestedTransaction(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();

            $connection->beginTransaction();
            $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['outer']);
            $connection->beginTransaction();
            $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['inner']);

            $connection->commit();
            $this->assertTrue($connection->inTransaction());

            $connection->commit();
            $this->assertFalse($connection->inTransaction());
            $this->assertSame(1, $this->countRows("name = 'outer'"));
            $this->assertSame(1, $this->countRows("name = 'inner'"));
        });
    }

    /**
     * 嵌套事务内层回滚只回滚到保存点，不影响外层数据.
     * @throws Throwable
     */
    public function testNestedTransactionInnerRollback(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();

            $connection->beginTransaction();
            $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['outer']);
            $connection->beginTransaction();
            $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['inner']);
            $connection->rollback();
            $this->assertTrue($connection->inTransaction());

            $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['outer2']);
            $connection->commit();

            $this->assertFalse($connection->inTransaction());
            $this->assertSame(1, $this->countRows("name = 'outer'"));
            $this->assertSame(1, $this->countRows("name = 'outer2'"));
            $this->assertSame(0, $this->countRows("name = 'inner'"));
        });
    }

    /**
     * @throws Throwable
     */
    public function testTransactionClosure(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();

            $result = $connection->transaction(function () use ($connection) {
                $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['closure']);
                return 'ok';
            });
            $this->assertSame('ok', $result);
            $this->assertSame(1, $this->countRows("name = 'closure'"));

            try {
                $connection->transaction(function () use ($connection) {
                    $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['failed']);
                    throw new RuntimeException('boom');
                });
                $this->fail('事务闭包抛出异常时应当向上抛出');
            } catch (RuntimeException $e) {
                $this->assertSame('boom', $e->getMessage());
            }

            $this->assertFalse($connection->inTransaction());
            $this->assertSame(0, $this->countRows("name = 'failed'"));
        });
    }

    /**
     * @throws Throwable
     */
    public function testCommitWithoutTransaction(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnection();

            try {
                $connection->commit();
                $this->fail('未开启事务时提交应当抛出异常');
            } catch (TransactionException $e) {
                $this->assertSame('Transaction not started', $e->getMessage());
            }

            try {
                $connection->rollback();
                $this->fail('未开启事务时回滚应当抛出异常');
            } catch (TransactionException $e) {
                $this->assertSame('Transaction not started', $e->getMessage());
            }

            // 未开启事务时不应占用连接
            $this->assertSame(2, $this->countRows());
        });
    }

    /**
     * 事务中执行 DDL 被 MySQL 隐式提交：事务已失效，后续语句与提交/回滚都会明确报错并释放事务.
     * @throws Throwable
     */
    public function testImplicitCommitInsideTransactionIsReported(): void
    {
        $table = self::TABLE . '_implicit_commit';

        $this->runInCoroutine(function () use ($table) {
            $connection = $this->getConnection();
            $connection->execute('DROP TABLE IF EXISTS ' . $table);

            try {
                $connection->beginTransaction();
                $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['before ddl']);

                // DDL 会隐式提交当前事务，已有的保存点一并失效
                $connection->execute('CREATE TABLE ' . $table . ' (`id` int PRIMARY KEY)');

                try {
                    $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['after ddl']);
                    $this->fail('事务被隐式提交之后，事务内的语句应当抛出异常');
                } catch (TransactionException $e) {
                    $this->assertSame('Transaction is no longer active', $e->getMessage());
                }

                try {
                    $connection->rollback();
                    $this->fail('事务被隐式提交之后的回滚应当抛出异常');
                } catch (TransactionException $e) {
                    $this->assertSame('Transaction committed or rolled back', $e->getMessage());
                }

                // 事务已释放：连接可以继续使用并重新开启事务；DDL 之前写入的数据已被隐式提交，之后的没有写入
                $this->assertFalse($connection->inTransaction());
                $this->assertSame(1, $this->countRows("name = 'before ddl'"));
                $this->assertSame(0, $this->countRows("name = 'after ddl'"));
                $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['after release']);
                $this->assertSame(1, $this->countRows("name = 'after release'"));
                $connection->beginTransaction();
                $connection->rollback();
            } finally {
                $connection->execute('DROP TABLE IF EXISTS ' . $table);
            }
        });
    }

    /**
     * 关闭保存点后嵌套事务回滚：整体回滚并明确告知调用方.
     * @throws Throwable
     */
    public function testNestedRollbackWithoutSavepointsRollsBackWholeTransaction(): void
    {
        $this->runInCoroutine(function () {
            $connection = $this->getConnectionWithoutSavepoints();
            $connection->execute('delete from ' . self::TABLE);

            try {
                $connection->transaction(function () use ($connection) {
                    $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['outer']);

                    try {
                        $connection->transaction(function () use ($connection) {
                            $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['inner']);
                            throw new RuntimeException('inner failed');
                        });
                    } catch (RuntimeException) {
                        // 外层吞掉内层的异常并继续提交
                    }
                });
                $this->fail('嵌套层已回滚且没有保存点时，最外层提交应当抛出异常');
            } catch (TransactionException $e) {
                $this->assertStringContainsString('savepoints are disabled', $e->getMessage());
            }

            // 内层与外层写入的数据都没有提交，连接仍可继续使用
            $this->assertFalse($connection->inTransaction());
            $this->assertSame(0, $this->countRows());

            $connection->execute('insert into ' . self::TABLE . ' (name) values (?)', ['after']);
            $this->assertSame(1, $this->countRows("name = 'after'"));
        });
    }

    /**
     * @throws Throwable
     */
    protected function countRows(string $where = ''): int
    {
        $sql = 'select count(*) as c from ' . self::TABLE . ($where ? ' where ' . $where : '');
        $result = $this->getConnection()->query($sql)->getResultSet();

        return (int) $result[0]['c'];
    }

    protected function getConnectionWithoutSavepoints(): ConnectionInterface
    {
        return $this->managerWithoutSavepoints->connection();
    }
}
