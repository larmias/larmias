<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Coroutine;

use Larmias\Contracts\Pool\PoolException;
use Larmias\Database\Exceptions\PDOException;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;

use function array_column;
use function array_filter;
use function array_key_first;
use function array_keys;
use function array_merge;
use function array_values;
use function count;
use function implode;
use function json_encode;
use function microtime;
use function sprintf;

use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 异常路径：事务被遗弃、协程被取消、跨协程提交、子协程与父事务、死锁与锁等待超时.
 *
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class CoroutineTransactionFailureTest extends CoroutineTestCase
{
    /**
     * C1 协程开了事务没提交就结束（正常返回）：连接必须回滚并归还，不能泄漏池名额.
     */
    public function testTransactionAbandonedByCoroutineReturnDoesNotLeakPoolCapacity(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->makeProxy(['pool' => ['max_active' => 2, 'wait_timeout' => 0.3]]);
            $abandoned = [];

            for ($n = 1; $n <= 2; ++$n) {
                $abandoned = array_merge($abandoned, $this->runConcurrently(1, function () use ($proxy, $n): void {
                    $proxy->beginTransaction();
                    $this->insertLog($proxy, $n, 'abandoned');
                    $this->pause(0.02);
                    // 协程到此结束：既没有 commit 也没有 rollback
                }));
            }

            $pool = $proxy->dbPool();
            $this->note(sprintf('遗弃 2 个事务后：created=%d idle=%d', $pool->getConnectionCount(), $pool->getIdleCount()));

            // 兜底回滚必须是真的向服务端发了 ROLLBACK，而不是把连接关掉了事
            foreach ($abandoned as $n => $item) {
                $this->assertSame(['TransactionBeginning' => 1, 'TransactionRolledBack' => 1], $this->eventCounts($proxy, $item['cid']), '第 ' . ($n + 1) . ' 个被遗弃的事务应由兜底逻辑回滚');
            }

            $after = $this->runInChild(fn (): array => $proxy->query('SELECT 1 AS ok')->getResultSet(), 3.0);
            $this->assertFalse($after['timed_out'], '被遗弃的事务不应让后续协程借不到连接');
            $this->assertSame([], $this->marks(), '被遗弃的事务不应落库');
            $this->assertPoolBalanced($proxy, '被遗弃的事务应在协程结束时回滚并归还连接');
            $this->assertNull($after['error'], '被遗弃的事务不应让连接池耗尽');
        });
    }

    /**
     * C1b 协程在事务中途抛出异常且没有 rollback：同上.
     */
    public function testTransactionAbandonedByExceptionDoesNotLeakPoolCapacity(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->makeProxy(['pool' => ['max_active' => 2, 'wait_timeout' => 0.3]]);
            $abandoned = [];

            for ($n = 1; $n <= 2; ++$n) {
                $results = $this->runConcurrently(1, function () use ($proxy, $n): void {
                    $proxy->beginTransaction();
                    $this->insertLog($proxy, $n, 'abandoned');
                    $this->pause(0.02);
                    throw new BusinessAbortException('业务异常，未 rollback');
                });
                $this->assertInstanceOf(BusinessAbortException::class, $results[0]['error']);
                $abandoned = array_merge($abandoned, $results);
            }

            $pool = $proxy->dbPool();
            $this->note(sprintf('两个事务因异常中断后：created=%d idle=%d', $pool->getConnectionCount(), $pool->getIdleCount()));

            foreach ($abandoned as $n => $item) {
                $this->assertSame(['TransactionBeginning' => 1, 'TransactionRolledBack' => 1], $this->eventCounts($proxy, $item['cid']), '第 ' . ($n + 1) . ' 个异常中断的事务应由兜底逻辑回滚');
            }

            $after = $this->runInChild(fn (): array => $proxy->query('SELECT 1 AS ok')->getResultSet(), 3.0);
            $this->assertFalse($after['timed_out'], '异常中断的事务不应让后续协程借不到连接');
            $this->assertSame([], $this->marks(), '异常中断的事务不应落库');
            $this->assertPoolBalanced($proxy, '异常中断的事务应在协程结束时回滚并归还连接');
            $this->assertNull($after['error'], '异常中断的事务不应让连接池耗尽');
        });
    }

    /**
     * C2 查询执行中取消协程：归还的连接不能带着没读完的响应回池.
     */
    public function testCancellingCoroutineDuringQueryDoesNotPoisonPooledConnection(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->makeProxy(['pool' => ['max_active' => 1, 'wait_timeout' => 2.0]]);
            $started = new Channel(1);
            $victimOutcome = [];

            $victim = Coroutine::create(function () use ($proxy, $started, &$victimOutcome): void {
                $started->push(true);
                try {
                    $proxy->query('SELECT SLEEP(1) AS s');
                    $victimOutcome[] = '查询正常返回';
                } catch (Throwable $e) {
                    $victimOutcome[] = '查询抛出 ' . $e::class . ': ' . $e->getMessage();
                }
            });

            $started->pop(2);
            $this->pause(0.15);
            $cancelled = Coroutine::cancel($victim);
            $this->pause(0.2);
            $this->note(sprintf('cancel() 返回 %s；被取消协程：%s', $cancelled ? 'true' : 'false', implode('；', $victimOutcome) ?: '尚未结束'));

            $after = $this->runInChild(fn (): array => $proxy->query("SELECT 'probe' AS v")->getResultSet(), 3.0);
            $this->assertFalse($after['timed_out'], '取消之后连接池应在超时内提供连接');
            $this->assertNull($after['error'], '取消之后借用同一连接的查询不应报错');
            $this->assertSame('probe', $after['result'][0]['v'] ?? null, '取消之后的查询拿到了别的语句的结果');
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * C3a 事务执行中取消协程，事务由 transaction() 闭包包裹：应回滚、释放行锁、归还连接.
     */
    public function testCancellingCoroutineInsideTransactionClosureRollsBackAndReleases(): void
    {
        $this->runInCoroutine(function (): void {
            $this->seedAccounts(1, 100);
            $proxy = $this->makeProxy(['pool' => ['max_active' => 1, 'wait_timeout' => 2.0]]);
            $locked = new Channel(1);
            $outcome = [];

            $victim = Coroutine::create(function () use ($proxy, $locked, &$outcome): void {
                try {
                    $proxy->transaction(function () use ($proxy, $locked): void {
                        $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = 555 WHERE id = 1');
                        $locked->push(true);
                        $proxy->query('SELECT SLEEP(1) AS s');
                    });
                    $outcome[] = 'transaction() 正常返回';
                } catch (Throwable $e) {
                    $outcome[] = 'transaction() 抛出 ' . $e::class;
                }
            });

            $locked->pop(2);
            $this->pause(0.1);
            Coroutine::cancel($victim);
            $this->pause(0.2);
            $this->note('事务闭包内取消协程：' . (implode('；', $outcome) ?: '尚未结束'));

            $after = $this->runInChild(function () use ($proxy): array {
                return $proxy->transaction(function () use ($proxy): array {
                    $balance = $this->balanceOf($proxy, 1);
                    $proxy->query('SELECT balance FROM ' . self::ACCOUNT_TABLE . ' WHERE id = 1 FOR UPDATE');
                    return [$balance];
                });
            }, 3.0);

            $this->assertFalse($after['timed_out'], '取消之后连接应在超时内归还，行锁应已释放');
            $this->assertNull($after['error'], '取消之后的下一个事务不应报错');
            $this->assertSame([100], $after['result'], '被取消的事务应已回滚');
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * C3b 事务执行中取消协程，用的是裸 beginTransaction()：观察连接是否归还.
     */
    public function testCancellingCoroutineInsideRawTransactionReleasesConnection(): void
    {
        $this->runInCoroutine(function (): void {
            $this->seedAccounts(1, 100);
            $proxy = $this->makeProxy(['pool' => ['max_active' => 1, 'wait_timeout' => 1.0]]);
            $locked = new Channel(1);
            $outcome = [];

            $victim = Coroutine::create(function () use ($proxy, $locked, &$outcome): void {
                $proxy->beginTransaction();
                $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = 555 WHERE id = 1');
                $locked->push(true);
                try {
                    $proxy->query('SELECT SLEEP(1) AS s');
                    $outcome[] = '查询正常返回';
                } catch (Throwable $e) {
                    $outcome[] = '查询抛出 ' . $e::class;
                }
                // 协程结束：没有 rollback
            });

            $locked->pop(2);
            $this->pause(0.1);
            Coroutine::cancel($victim);
            $this->pause(0.2);

            $pool = $proxy->dbPool();
            $this->note(sprintf('裸事务内取消协程：%s；created=%d idle=%d', implode('；', $outcome) ?: '尚未结束', $pool->getConnectionCount(), $pool->getIdleCount()));

            $after = $this->runInChild(fn (): array => $proxy->query('SELECT 1 AS ok')->getResultSet(), 3.0);
            $this->assertFalse($after['timed_out'], '取消之后连接应在超时内归还');
            $this->assertSame([1 => 100], $this->balances(), '被取消的裸事务不应落库');
            $this->assertPoolBalanced($proxy, '被取消的裸事务应在协程结束时回滚并归还连接');
            $this->assertNull($after['error'], '取消之后不应出现连接池耗尽');
        });
    }

    /**
     * C4 跨协程提交 / 回滚：没有开事务的协程操作事务应被拒绝，事务所属协程不受影响，各自的事务互相独立.
     */
    public function testCommitFromAnotherCoroutineIsRejectedAndOwnerKeepsControl(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->makeProxy(['pool' => ['max_active' => 2, 'wait_timeout' => 1.0]]);
            $ownerReady = new Channel(1);
            $releaseOwner = new Channel(1);
            $ownerDone = new Channel(1);
            $ownerState = ['result' => null, 'error' => null];

            Coroutine::create(function () use ($proxy, $ownerReady, $releaseOwner, $ownerDone, &$ownerState): void {
                try {
                    $proxy->beginTransaction();
                    $this->insertLog($proxy, 1, 'owner');
                    $ownerReady->push(true);
                    $releaseOwner->pop(5);
                    $ownerState['result'] = $proxy->hasActiveTransaction() ? 'still-active' : 'lost';
                    $proxy->rollback();
                } catch (Throwable $e) {
                    $ownerState['error'] = $e;
                } finally {
                    $ownerDone->push(true);
                }
            });
            $ownerReady->pop(2);

            $intruder = $this->runInChild(function () use ($proxy): array {
                $outcome = [];
                $outcome['commit'] = $this->captureMessage(fn () => $proxy->commit());
                $outcome['rollback'] = $this->captureMessage(fn () => $proxy->rollback());
                // 自己开的事务与协程 A 的事务互不影响
                $proxy->beginTransaction();
                $this->insertLog($proxy, 2, 'intruder');
                $proxy->commit();
                return $outcome;
            });
            $releaseOwner->push(true);
            $ownerDone->pop(5);

            $this->assertNull($intruder['error']);
            $this->assertStringContainsString('Transaction not started', $intruder['result']['commit'], '没有开事务的协程 commit 应抛出 TransactionException');
            $this->assertStringContainsString('Transaction not started', $intruder['result']['rollback'], '没有开事务的协程 rollback 应抛出 TransactionException');
            $this->assertNull($ownerState['error'], '其它协程的 commit / rollback 不应让事务所属协程出错');
            $this->assertSame('still-active', $ownerState['result'], '其它协程的 commit 不应影响事务所属协程');
            $this->assertSame(['intruder'], $this->marks(), '协程 B 的事务已提交，协程 A 的写入随 A 回滚');
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * C5a 子协程不在父事务内：看不到父未提交的写，自己的写自动提交且不随父回滚.
     */
    public function testChildCoroutineIsOutsideParentTransaction(): void
    {
        $this->runInCoroutine(function (): void {
            $this->seedAccounts(2, 100);
            $proxy = $this->proxy;

            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'parent-uncommitted');
            $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = 777 WHERE id = 1');
            $parentId = $this->connectionId($proxy);

            $child = $this->runInChild(function () use ($proxy): array {
                return [
                    'parentRows' => count($proxy->query('SELECT id FROM ' . self::LOG_TABLE)->getResultSet()),
                    'parentWrite' => $this->balanceOf($proxy, 1),
                    'hasActiveTransaction' => $proxy->hasActiveTransaction(),
                    'connId' => $this->connectionId($proxy),
                ];
            });
            $this->runInChild(fn () => $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = 888 WHERE id = 2'));
            $proxy->rollback();

            $this->assertNull($child['error']);
            $seen = $child['result'];
            $this->assertSame(0, $seen['parentRows'], '子协程不应看到父事务未提交的写入');
            $this->assertSame(100, $seen['parentWrite'], '子协程不应看到父事务未提交的更新');
            $this->assertFalse($seen['hasActiveTransaction'], '子协程不在父事务内');
            $this->assertNotSame($parentId, $seen['connId'], '子协程用的是另一条物理连接');
            $this->assertSame([1 => 100, 2 => 888], $this->balances(), '子协程的写入已自动提交，不随父事务回滚');
            $this->assertSame([], $this->marks());
            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * C5b 子协程更新父事务加锁的行：锁等待超时，父事务不受影响.
     */
    public function testChildCoroutineHittingParentLockedRowTimesOut(): void
    {
        $this->runInCoroutine(function (): void {
            $this->seedAccounts(2, 100);
            $parent = $this->proxy;
            $childProxy = $this->makeProxy(['pool' => ['max_active' => 1, 'wait_timeout' => 2.0]]);
            $childProxy->execute('SET SESSION innodb_lock_wait_timeout = 1');

            $parent->beginTransaction();
            $parent->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = 1 WHERE id = 1');

            $child = $this->runInChild(fn () => $childProxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = 2 WHERE id = 1'), 10.0);
            $attempts = $this->statementAttemptsOf($childProxy, $child['cid']);
            $this->note(sprintf('子协程更新父事务加锁的行：等待 %.2fs，执行 %d 次，异常=%s', $child['seconds'], $attempts, $child['error']?->getMessage() ?? '无'));

            $this->assertInstanceOf(PDOException::class, $child['error'], '子协程应收到锁等待超时');
            $this->assertStringContainsString('Lock wait timeout exceeded', $child['error']->getMessage());
            // 锁等待超时不再自动重试：失败的那次已经等满了超时时间
            $this->assertSame(1, $attempts, '非事务语句遇锁等待超时后的执行次数');
            $this->assertLessThan(2.0, $child['seconds'], '不应再等第二个超时周期');

            $this->assertTrue($parent->hasActiveTransaction(), '子协程的锁等待超时不应影响父事务');
            $parent->commit();
            $this->assertSame([1 => 1, 2 => 100], $this->balances());
            $this->assertContextClean($parent);
            $this->assertPoolBalanced($parent);
            $this->assertPoolBalanced($childProxy);
        });
    }

    /**
     * C5c max_active=1：父事务占着唯一连接时，子协程借连接会池耗尽，父事务不受影响.
     */
    public function testChildCoroutineCannotBorrowWhileParentHoldsOnlyConnection(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->makeProxy(['pool' => ['max_active' => 1, 'wait_timeout' => 0.3]]);
            $proxy->beginTransaction();
            $this->insertLog($proxy, 1, 'parent');

            $child = $this->runInChild(fn (): array => $proxy->query('SELECT 1 AS ok')->getResultSet(), 3.0);
            $this->assertFalse($child['timed_out']);
            $this->assertInstanceOf(PoolException::class, $child['error'], '子协程应收到连接池耗尽');
            $this->assertStringContainsString('Connection pool exhausted', $child['error']->getMessage());

            $this->assertTrue($proxy->hasActiveTransaction(), '子协程借连接失败不应影响父事务');
            $this->insertLog($proxy, 2, 'parent2');
            $proxy->commit();
            $this->assertSame(['parent', 'parent2'], $this->marks());
            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * C6 两协程交叉更新两行制造死锁：恰好一方失败，另一方提交，连接可继续使用.
     */
    public function testDeadlockBetweenCoroutinesLeavesOneWinnerAndCleanPool(): void
    {
        $this->runInCoroutine(function (): void {
            $this->seedAccounts(2, 0);
            $proxy = $this->makeProxy(['pool' => ['max_active' => 2, 'wait_timeout' => 3.0]]);
            $locks = $this->handshake();

            $results = $this->runConcurrently(2, function (int $i) use ($proxy, $locks): string {
                $first = $i + 1;
                $second = 2 - $i;
                try {
                    $proxy->transaction(function () use ($proxy, $locks, $i, $first, $second): void {
                        $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = balance + 10 WHERE id = ?', [$first]);
                        $locks[$i]->push(true);
                        $locks[1 - $i]->pop(5);
                        $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = balance + 10 WHERE id = ?', [$second]);
                    });
                    return 'committed';
                } catch (Throwable $e) {
                    return $e::class . ': ' . $e->getMessage();
                }
            }, 10.0);

            $outcomes = array_column($results, 'result');
            $winners = array_keys(array_filter($outcomes, static fn (string $outcome): bool => $outcome === 'committed'));
            $losers = array_keys(array_filter($outcomes, static fn (string $outcome): bool => $outcome !== 'committed'));
            $this->note('死锁结果：' . implode(' | ', $outcomes));

            $this->assertCount(1, $winners, '死锁应恰好牺牲一个事务');
            $this->assertCount(1, $losers, '死锁应恰好牺牲一个事务');
            $this->assertStringContainsString('Deadlock found', $outcomes[$losers[0]]);
            $this->assertSame([1 => 10, 2 => 10], $this->balances(), '胜者的两次更新生效，败者一行都不生效');
            $this->assertPoolBalanced($proxy);

            $after = $this->runConcurrently(2, fn (): array => $proxy->query('SELECT 1 AS ok')->getResultSet());
            $this->assertSame([], $this->errorsOf($after), '死锁之后两条连接都应能正常使用');
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * C7 死锁发生在嵌套层（保存点内）：框架记录的事务状态必须与连接的真实状态一致.
     */
    public function testDeadlockInsideNestedTransactionKeepsFrameworkStateConsistent(): void
    {
        $this->runInCoroutine(function (): void {
            $this->seedAccounts(2, 0);
            $proxy = $this->makeProxy(['pool' => ['max_active' => 2, 'wait_timeout' => 3.0]]);
            $locks = $this->handshake();

            $results = $this->runConcurrently(2, function (int $i) use ($proxy, $locks): array {
                $first = $i + 1;
                $second = 2 - $i;
                $proxy->beginTransaction();
                $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = balance + 100 WHERE id = ?', [$first]);
                $proxy->beginTransaction();
                $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = balance + 10 WHERE id = ?', [$first]);
                $locks[$i]->push(true);
                $locks[1 - $i]->pop(5);

                $error = null;
                try {
                    $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = balance + 1 WHERE id = ?', [$second]);
                } catch (Throwable $e) {
                    $error = $e;
                }

                $state = [
                    'error' => $error?->getMessage(),
                    'frameworkActive' => $proxy->hasActiveTransaction(),
                    'physicalActive' => $this->physicalInTransaction($proxy),
                    'cleanup' => [],
                ];
                // 按常规用法收尾：无异常则内层、外层依次提交；出错则内层回滚、外层回滚。每一步的异常只记录
                if ($error === null) {
                    $state['cleanup'][] = 'inner-commit => ' . $this->captureMessage(fn () => $proxy->commit());
                    $state['cleanup'][] = 'outer-commit => ' . $this->captureMessage(fn () => $proxy->commit());
                } elseif ($state['frameworkActive']) {
                    $state['cleanup'][] = 'inner-rollback => ' . $this->captureMessage(fn () => $proxy->rollback());
                    $state['cleanup'][] = 'outer-rollback => ' . $this->captureMessage(fn () => $proxy->rollback());
                }
                $state['clean'] = ! $proxy->hasActiveTransaction() && ! $proxy->dbContext()->has($proxy->getContextKey());
                return $state;
            }, 10.0);

            foreach ($results as $i => $item) {
                $this->assertNull($item['error'], "协程 {$i} 不应有未捕获异常");
                $this->note(sprintf('协程 %d：%s', $i, json_encode($item['result'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
            }

            $failed = array_filter($results, static fn (array $item): bool => $item['result']['error'] !== null);
            $this->assertCount(1, $failed, '嵌套层死锁应恰好牺牲一个事务');
            $victim = array_values($failed)[0]['result'];
            $this->assertStringContainsString('Deadlock found', (string) $victim['error']);
            $this->assertSame($victim['physicalActive'], $victim['frameworkActive'], '死锁后框架记录的事务状态与连接真实状态不一致');
            foreach ($results as $i => $item) {
                $this->assertTrue($item['result']['clean'], "协程 {$i} 收尾后上下文应干净");
            }
            $this->assertPoolBalanced($proxy);

            // 胜者：自己那一行 +110、另一行 +1；败者连保存点之外的写入也全部回滚
            $expected = [1 => 1, 2 => 1];
            $expected[2 - array_key_first($failed)] = 110;
            $this->assertSame($expected, $this->balances());

            $after = $this->runConcurrently(2, fn (): array => $proxy->query('SELECT 1 AS ok')->getResultSet());
            $this->assertSame([], $this->errorsOf($after));
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * C8 嵌套层内锁等待超时：只撤销当前语句，内层回滚到保存点后外层仍可提交.
     */
    public function testLockWaitTimeoutInsideNestedTransactionRollsBackToSavepoint(): void
    {
        $this->runInCoroutine(function (): void {
            $this->seedAccounts(2, 0);
            $proxy = $this->proxy;
            $lockerLocked = new Channel(1);
            $releaseLocker = new Channel(1);
            $lockerDone = new Channel(1);

            Coroutine::create(function () use ($proxy, $lockerLocked, $releaseLocker, $lockerDone): void {
                $proxy->transaction(function () use ($proxy, $lockerLocked, $releaseLocker): void {
                    $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = balance + 1000 WHERE id = 2');
                    $lockerLocked->push(true);
                    $releaseLocker->pop(5);
                });
                $lockerDone->push(true);
            });
            $lockerLocked->pop(2);

            $proxy->beginTransaction();
            $proxy->execute('SET SESSION innodb_lock_wait_timeout = 1');
            $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = balance + 1 WHERE id = 1');
            $proxy->beginTransaction();
            $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = balance + 10 WHERE id = 1');

            $started = microtime(true);
            $message = $this->captureMessage(fn () => $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = balance + 100 WHERE id = 2'));
            $this->note(sprintf('嵌套层锁等待：%s（%.2fs）', $message, microtime(true) - $started));
            $this->assertStringContainsString('Lock wait timeout exceeded', $message);

            $this->assertTrue($proxy->hasActiveTransaction(), '锁等待超时后外层事务应仍然存在');
            $proxy->rollback();
            $this->assertTrue($proxy->hasActiveTransaction(), '内层回滚后外层事务应仍然存在');
            $this->insertLog($proxy, 1, 'after-inner-rollback');
            $proxy->commit();
            $releaseLocker->push(true);
            $lockerDone->pop(2);

            $this->assertSame([1 => 1, 2 => 1000], $this->balances(), '外层写入生效，内层写入被撤销');
            $this->assertSame(['after-inner-rollback'], $this->marks());
            $this->assertContextClean($proxy);
            $this->assertPoolBalanced($proxy);
        });
    }
}

/**
 * 用例内部用来中断协程的业务异常.
 */
class BusinessAbortException extends RuntimeException
{
}
