<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Coroutine;

use Larmias\Database\Exceptions\TransactionException;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use Swoole\Coroutine;
use Throwable;

use function array_column;
use function array_diff;
use function array_values;
use function microtime;
use function sprintf;

/**
 * PostgreSQL 协程事务用例：与 MySQL 共用同一套事务用例，外加 PostgreSQL 特有的事务语义.
 *
 * PostgreSQL 里语句出错会让当前事务（或当前保存点）进入 aborted 状态，DDL 参与事务，
 * 这些都与 MySQL 不同。
 *
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class CoroutinePgsqlTransactionTest extends TransactionCases
{
    protected static string $driver = 'pgsql';

    /**
     * 保存点内语句出错：回滚到保存点后外层可以继续并提交.
     */
    public function testFailedStatementInsideNestedTransactionRollsBackToSavepoint(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;
            $cid = Coroutine::getCid();

            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'outer');
            $proxy->beginTransaction();
            $this->insertLog($proxy, 2, 'inner');
            $this->assertStringContainsString('SQLSTATE[22012]', $this->captureMessage(fn () => $proxy->query('SELECT 1 / 0 AS boom')));
            $this->assertTrue($proxy->hasActiveTransaction());
            $proxy->rollback();
            $this->insertLog($proxy, 3, 'after');
            $proxy->commit();

            $this->assertSame(['outer', 'after'], $this->marks());
            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
            $this->assertSame(['TransactionBeginning' => 1, 'TransactionCommitted' => 1], $this->eventCounts($proxy, $cid));
        });
    }

    /**
     * 保存点外语句出错：事务进入 aborted 状态，后续语句都被拒绝，直到整体回滚.
     */
    public function testFailedStatementOutsideSavepointAbortsTransactionUntilRollback(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;

            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'a');
            $this->assertStringContainsString('SQLSTATE[22012]', $this->captureMessage(fn () => $proxy->query('SELECT 1 / 0 AS boom')));
            $blocked = $this->captureMessage(fn () => $this->insertLog($proxy, 2, 'b'));
            $this->assertStringContainsString('SQLSTATE[25P02]', $blocked);
            $this->assertTrue($proxy->hasActiveTransaction(), '出错后框架仍应认为事务存在');

            $proxy->rollback();

            $this->assertSame([], $this->marks());
            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * 在出错的嵌套层上提交：保存点语句失败应报告为 TransactionException，连接被替换，之后的事务不受影响.
     */
    public function testCommittingFailedNestedLevelReportsTransactionException(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->makeProxy(['pool' => ['max_active' => 1, 'wait_timeout' => 0.3]]);

            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'outer');
            $proxy->beginTransaction();
            $this->assertStringContainsString('SQLSTATE[22012]', $this->captureMessage(fn () => $proxy->query('SELECT 1 / 0 AS boom')));

            $error = null;
            try {
                $proxy->commit();
            } catch (Throwable $e) {
                $error = $e;
            }

            $this->assertInstanceOf(TransactionException::class, $error, '保存点语句失败不应泄漏原生 PDOException');
            $this->assertStringStartsWith('Transaction savepoint failed: RELEASE SAVEPOINT savepoint_1', $error->getMessage());
            $this->assertInstanceOf(PDOException::class, $error->getPrevious(), '原始 PDO 错误应作为 previous 保留');
            $this->assertContextClean($proxy);

            $proxy->beginTransaction();
            $this->insertLog($proxy, 2, 'next');
            $proxy->commit();

            $this->assertSame(['next'], $this->marks());
            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * PostgreSQL 的 DDL 参与事务：事务内 ALTER TABLE 随事务回滚（MySQL 会隐式提交）.
     */
    public function testDdlInsideTransactionIsTransactional(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;
            $ddl = 'ALTER TABLE ' . self::ACCOUNT_TABLE . ' ADD COLUMN extra INTEGER NOT NULL DEFAULT 0';

            $proxy->beginTransaction();
            $proxy->execute($ddl);
            $this->insertLog($proxy, 1, 'a');
            $this->assertTrue($proxy->hasActiveTransaction(), 'DDL 之后事务仍然存在');
            $proxy->rollback();
            $this->assertSame([], $this->marks());
            $this->assertSame([], $this->extraColumns(), 'DDL 应随事务回滚');

            $proxy->beginTransaction();
            $proxy->execute($ddl);
            $this->insertLog($proxy, 2, 'b');
            $proxy->commit();
            $this->assertSame(['b'], $this->marks());
            $this->assertSame(['extra'], $this->extraColumns());

            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * 锁等待超时只取消当前语句：发生在保存点内时，回滚到保存点后外层照常提交.
     */
    public function testLockTimeoutInsideNestedTransactionRollsBackToSavepoint(): void
    {
        $this->runInCoroutine(function (): void {
            $this->seedAccounts(2, 0);
            $proxy = $this->proxy;

            // 旁观连接持有行锁：本机的 pdo_pgsql 没有协程钩子，同一进程里只能这样制造锁冲突
            $this->observer->beginTransaction();
            $this->observer->exec('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = 1000 WHERE id = 2');

            $proxy->beginTransaction();
            $proxy->execute("SET LOCAL lock_timeout = '500ms'");
            $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = balance + 1 WHERE id = 1');
            $proxy->beginTransaction();

            $started = microtime(true);
            $message = $this->captureMessage(fn () => $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = balance + 10 WHERE id = 2'));
            $elapsed = microtime(true) - $started;
            $this->note(sprintf('保存点内锁等待超时：%s（%.2fs）', $message, $elapsed));
            $this->assertStringContainsString('SQLSTATE[55P03]', $message);

            $this->assertTrue($proxy->hasActiveTransaction(), '锁超时后外层事务应仍然存在');
            $proxy->rollback();
            $this->insertLog($proxy, 1, 'after');
            $proxy->commit();
            $this->observer->rollBack();

            $this->assertSame([1 => 1, 2 => 0], $this->balances());
            $this->assertSame(['after'], $this->marks());
            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * 旁观连接看到的测试表附加列.
     * @return array<int, string>
     */
    protected function extraColumns(): array
    {
        $statement = $this->observer->prepare('SELECT column_name FROM information_schema.columns WHERE table_name = ? ORDER BY ordinal_position');
        $statement->execute([self::ACCOUNT_TABLE]);
        $columns = array_column($statement->fetchAll(), 0);
        return array_values(array_diff($columns, ['id', 'worker', 'balance']));
    }
}
