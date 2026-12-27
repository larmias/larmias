<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Coroutine;

use RuntimeException;
use Swoole\Coroutine;

use function count;

/**
 * 事务提交 / 回滚 / 嵌套用例：SQL 只用各驱动通用的写法，由具体驱动的测试类继承.
 */
abstract class TransactionCases extends CoroutineTestCase
{
    /**
     * B1 外层提交：事务跨多个让出点后提交.
     */
    public function testOuterCommitPersistsAcrossYields(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;
            $cid = Coroutine::getCid();

            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'a');
            $this->assertTrue($proxy->hasActiveTransaction());
            $this->pause();
            $this->insertLog($proxy, 1, 'b');
            $proxy->commit();

            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
            $this->assertSame(['a', 'b'], $this->marks());
            $this->assertSame(['TransactionBeginning' => 1, 'TransactionCommitted' => 1], $this->eventCounts($proxy, $cid));
        });
    }

    /**
     * B2 外层回滚.
     */
    public function testOuterRollbackDiscardsWrites(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;
            $cid = Coroutine::getCid();

            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'a');
            $this->pause();
            $this->insertLog($proxy, 1, 'b');
            $proxy->rollback();

            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
            $this->assertSame([], $this->marks());
            $this->assertSame(['TransactionBeginning' => 1, 'TransactionRolledBack' => 1], $this->eventCounts($proxy, $cid));

            // 归还的连接必须干净：下一个事务能正常开始并提交
            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'next');
            $proxy->commit();
            $this->assertSame(['next'], $this->marks());
        });
    }

    /**
     * B3 内层提交只释放保存点，外层提交才落库.
     */
    public function testNestedCommitReleasesSavepointAndOuterCommitPersists(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;
            $cid = Coroutine::getCid();

            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'outer');
            $proxy->beginTransaction();
            $this->insertLog($proxy, 2, 'inner');
            $this->pause();
            $proxy->commit();

            $this->assertTrue($proxy->hasActiveTransaction(), '内层提交后外层事务应仍然存在');
            $this->assertSame([], $this->marks(), '内层提交不应把数据落库');
            $proxy->commit();

            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
            $this->assertSame(['outer', 'inner'], $this->marks());
            $this->assertSame(['TransactionBeginning' => 1, 'TransactionCommitted' => 1], $this->eventCounts($proxy, $cid));
        });
    }

    /**
     * B4 内层回滚只撤销内层写入，外层继续.
     */
    public function testNestedRollbackRevertsOnlyInnerWrites(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;

            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'a');
            $proxy->beginTransaction();
            $this->insertLog($proxy, 2, 'b');
            $this->pause();
            $proxy->rollback();

            $this->assertTrue($proxy->hasActiveTransaction(), '内层回滚后外层事务应仍然存在');
            $this->insertLog($proxy, 3, 'c');
            $proxy->commit();

            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
            $this->assertSame(['a', 'c'], $this->marks());
        });
    }

    /**
     * B5 内层回滚后整体回滚：外层的写入也不留存.
     */
    public function testNestedRollbackThenOuterRollbackDiscardsEverything(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;

            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'a');
            $proxy->beginTransaction();
            $this->insertLog($proxy, 2, 'b');
            $proxy->rollback();
            $this->pause();
            $proxy->rollback();

            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
            $this->assertSame([], $this->marks());
        });
    }

    /**
     * B6 三层嵌套交替提交 / 回滚.
     */
    public function testThreeLevelNestingWithMixedCommitAndRollback(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;

            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'l1');
            $proxy->beginTransaction();
            $this->insertLog($proxy, 2, 'l2');
            $proxy->beginTransaction();
            $this->insertLog($proxy, 3, 'l3');
            $this->pause();
            $proxy->commit();   // L3：释放 savepoint_2
            $proxy->rollback(); // L2：回滚到 savepoint_1，撤销 l2 与 l3
            $this->assertTrue($proxy->hasActiveTransaction(), '两层结束后最外层事务应仍然存在');
            $this->insertLog($proxy, 1, 'l1b');
            $proxy->commit();

            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
            $this->assertSame(['l1', 'l1b'], $this->marks());
        });
    }

    /**
     * B7 transaction() 嵌套：内层闭包抛异常，外层捕获后继续提交.
     */
    public function testNestedTransactionClosureFailureKeepsOuterTransaction(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;
            $caught = null;

            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'outer');
            try {
                $proxy->transaction(function () use ($proxy): void {
                    $this->insertLog($proxy, 2, 'inner');
                    $this->pause();
                    throw new RuntimeException('inner failed');
                });
            } catch (RuntimeException $e) {
                $caught = $e;
            }

            $this->assertNotNull($caught, '内层闭包的异常应抛给调用方');
            $this->assertTrue($proxy->hasActiveTransaction(), '内层失败后外层事务应仍然存在');
            $this->insertLog($proxy, 3, 'after-inner');
            $proxy->commit();

            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
            $this->assertSame(['outer', 'after-inner'], $this->marks());
        });
    }

    /**
     * B8 transaction() 外层抛异常：内层已"提交"的写入也一并回滚.
     */
    public function testOuterTransactionClosureFailureDiscardsNestedCommits(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;
            $cid = Coroutine::getCid();
            $caught = null;

            try {
                $proxy->transaction(function () use ($proxy): void {
                    $this->insertLog($proxy, 1, 'outer');
                    $proxy->transaction(function () use ($proxy): void {
                        $this->insertLog($proxy, 2, 'inner');
                    });
                    $this->insertLog($proxy, 3, 'outer2');
                    $this->pause();
                    throw new RuntimeException('outer failed');
                });
            } catch (RuntimeException $e) {
                $caught = $e;
            }

            $this->assertNotNull($caught, '外层闭包的异常应抛给调用方');
            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
            $this->assertSame([], $this->marks());
            $this->assertSame(['TransactionBeginning' => 1, 'TransactionRolledBack' => 1], $this->eventCounts($proxy, $cid));
        });
    }

    /**
     * B9 关闭保存点：嵌套回滚后外层提交必须失败并整体回滚.
     */
    public function testNestedRollbackWithoutSavepointsRejectsOuterCommit(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->makeProxy(['savepoints' => false]);

            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'outer');
            $proxy->beginTransaction();
            $this->insertLog($proxy, 2, 'inner');
            $proxy->rollback();
            $this->pause();

            $message = $this->captureMessage(fn () => $proxy->commit());
            $this->assertStringContainsString('savepoints are disabled', (string) $message, '嵌套回滚后外层提交应抛出 TransactionException');

            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
            $this->assertSame([], $this->marks(), '没有保存点时只能整体回滚');

            $proxy->beginTransaction();
            $this->insertLog($proxy, 3, 'next');
            $proxy->commit();
            $this->assertSame(['next'], $this->marks(), '回滚标记不应影响下一个事务');
        });
    }

    /**
     * B10 afterCommit：内层回滚丢弃内层回调，外层提交后外层回调在连接归还之后执行.
     */
    public function testAfterCommitCallbacksFollowNestedTransactionOutcome(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->makeProxy(['pool' => ['max_active' => 1, 'wait_timeout' => 0.3]]);
            $ran = [];

            $proxy->beginTransaction();
            $proxy->afterCommit(function () use (&$ran, $proxy): void {
                $ran[] = 'outer:' . ($proxy->hasActiveTransaction() ? 'in-tx' : 'released');
                // 回调里的查询不能卡在连接池上
                $ran[] = 'outer-query:' . count($proxy->query('SELECT 1 AS ok')->getResultSet());
            }, function () use (&$ran): void {
                $ran[] = 'outer-rollback';
            });
            $proxy->beginTransaction();
            $proxy->afterCommit(function () use (&$ran): void {
                $ran[] = 'inner';
            }, function () use (&$ran): void {
                $ran[] = 'inner-rollback';
            });
            $proxy->rollback();
            $this->pause();
            $proxy->commit();

            $this->assertSame(['inner-rollback', 'outer:released', 'outer-query:1'], $ran);
            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * B11 跨连接嵌套：两个命名连接各开事务，一个提交一个回滚.
     */
    public function testTransactionsOnTwoConnectionsAreIndependent(): void
    {
        $this->runInCoroutine(function (): void {
            $first = $this->makeProxy();
            $second = $this->makeProxy();

            $first->beginTransaction();
            $second->beginTransaction();
            $this->insertLog($first, 1, 'first');
            $this->insertLog($second, 2, 'second');
            $this->pause();
            $first->commit();
            $second->rollback();

            $this->assertContextClean($first);
            $this->assertContextClean($second);
            $this->assertPoolBalanced($first);
            $this->assertPoolBalanced($second);
            $this->assertSame(['first'], $this->marks());
        });
    }

    /**
     * B12 模型层：max_active=1 时事务内保存模型，模型事件里的查询必须复用事务连接.
     */
    public function testModelSaveInsideTransactionReusesPinnedConnection(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->makeProxy(['pool' => ['max_active' => 1, 'wait_timeout' => 0.3]]);
            $manager = new ProxyDbManager($this->container(), $proxy);
            $seen = [];
            CoLogModel::$onCreating = function () use ($proxy, &$seen): void {
                $seen[] = $this->connectionId($proxy);
            };

            $proxy->beginTransaction();
            $pinned = $this->connectionId($proxy);
            $this->assertTrue(CoLogModel::makeFor($manager, ['worker' => 7, 'mark' => 'model'])->save());
            $proxy->rollback();
            $this->assertSame([], $this->marks(), '回滚应撤销模型写入');

            $proxy->beginTransaction();
            $this->assertTrue(CoLogModel::makeFor($manager, ['worker' => 8, 'mark' => 'model-committed'])->save());
            $proxy->commit();

            $this->assertSame([$pinned, $pinned], $seen, '模型事件里的查询应复用事务连接');
            $this->assertSame(['model-committed'], $this->marks());
            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
        });
    }
}
