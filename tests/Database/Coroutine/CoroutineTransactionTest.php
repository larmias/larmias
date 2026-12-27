<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Coroutine;

use PHPUnit\Framework\Attributes\Group;
use Swoole\Coroutine;

/**
 * MySQL 协程事务用例：通用事务用例 + MySQL 特有的隐式提交.
 *
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class CoroutineTransactionTest extends TransactionCases
{
    protected static string $driver = 'mysql';

    /**
     * B13 嵌套层内执行 DDL：MySQL 会隐式提交，观察外层 commit 的表现与连接状态.
     */
    public function testDdlInsideNestedTransactionImplicitlyCommits(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;
            $cid = Coroutine::getCid();

            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'outer');
            $proxy->beginTransaction();
            $proxy->execute('ALTER TABLE ' . self::ACCOUNT_TABLE . ' ADD COLUMN extra INT NOT NULL DEFAULT 0');
            $this->pause();

            $message = $this->captureMessage(fn () => $proxy->commit());
            $this->note('嵌套层 DDL 后内层 commit 抛出：' . ($message === '' ? '（无异常，静默成功）' : $message));

            // 无论哪种表现，上下文与连接池都必须干净，且之后的写入不能被误认为还在事务里
            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
            $this->assertSame(['outer'], $this->marks(), 'DDL 隐式提交已把外层写入落库');

            $proxy->beginTransaction();
            $this->insertLog($proxy, 2, 'next');
            $proxy->commit();
            $this->assertSame(['outer', 'next'], $this->marks());
            $this->assertSame(['TransactionBeginning' => 2, 'TransactionCommitted' => 1], $this->eventCounts($proxy, $cid));
        });
    }

    /**
     * B14 嵌套提交后再开启第三层并回滚最外层：保存点已释放时不应报错.
     */
    public function testOpeningNewNestedLevelAfterInnerCommitRollsBackCleanly(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;

            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'a');
            $proxy->beginTransaction();
            $this->insertLog($proxy, 2, 'b');
            $proxy->commit();
            $proxy->beginTransaction();
            $this->insertLog($proxy, 3, 'c');
            $proxy->rollback();
            $this->pause();
            $proxy->rollback();

            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
            $this->assertSame([], $this->marks());
        });
    }
}
