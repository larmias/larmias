<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Coroutine;

use PDO;
use PHPUnit\Framework\Attributes\Group;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\WaitGroup;
use Throwable;

use function array_column;
use function array_map;
use function array_unique;
use function range;
use function sort;
use function sprintf;

/**
 * 读写隔离：多个协程并发读写时数据不串、连接不串、可见性符合事务语义.
 *
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class CoroutineReadWriteTest extends CoroutineTestCase
{
    /**
     * A1 20 个协程各自在事务内处理自己的一行：读、让出、写、让出、再读、提交.
     */
    public function testConcurrentTransactionsOnOwnRowsDoNotCrossTalk(): void
    {
        $this->runInCoroutine(function (): void {
            $this->seedAccounts(20, 100);
            $proxy = $this->makeProxy(['pool' => ['max_active' => 10, 'wait_timeout' => 3.0]]);

            $results = $this->runConcurrently(20, function (int $i) use ($proxy): array {
                $id = $i + 1;
                $cid = Coroutine::getCid();
                $proxy->beginTransaction();
                $connId = $this->connectionId($proxy);
                $objectId = $proxy->recorder->lastConnectionOf($cid);
                $before = $this->balanceOf($proxy, $id);
                $this->pause();
                $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = ?, worker = ? WHERE id = ?', [$before + $id, $i, $id]);
                $this->pause();
                $reread = $this->balanceOf($proxy, $id);
                $proxy->commit();
                return ['cid' => $cid, 'connId' => $connId, 'objectId' => $objectId, 'before' => $before, 'reread' => $reread];
            });

            $this->assertSame([], $this->errorsOf($results), '并发事务不应有异常');
            $this->assertCount(20, $results);

            $expected = [];
            $expectedWorkers = [];
            foreach ($results as $i => $item) {
                $data = $item['result'];
                $this->assertSame($data['before'] + $i + 1, $data['reread'], "协程 {$i} 读己之写失败");
                $this->assertSame([$data['objectId']], $proxy->recorder->connectionsOf($data['cid']), "协程 {$i} 的事务内语句应落在同一物理连接");
                $this->assertNotSame(0, $data['objectId']);
                $expected[$i + 1] = 100 + $i + 1;
                $expectedWorkers[$i + 1] = $i;
            }

            $this->assertSame($expected, $this->balances(), '各行的最终余额');
            $this->assertSame($expectedWorkers, $this->columnOf('worker'), '各行的 worker');
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * A2 未提交的写入对其它协程不可见，回滚后依旧不可见，提交后才可见.
     */
    public function testUncommittedWritesStayInvisibleUntilCommit(): void
    {
        $this->runInCoroutine(function (): void {
            $this->seedAccounts(2, 100);
            $proxy = $this->proxy;
            $writerReady = new Channel(1);
            $readerDone = new Channel(1);
            $group = new WaitGroup();
            $group->add();
            $writerError = null;

            Coroutine::create(function () use ($proxy, $writerReady, $readerDone, $group, &$writerError): void {
                try {
                    foreach (['rollback', 'commit'] as $action) {
                        $proxy->beginTransaction();
                        $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = 999 WHERE id = 1');
                        $writerReady->push(true);
                        $readerDone->pop(5);
                        $proxy->{$action}();
                        $writerReady->push(true);
                        $readerDone->pop(5);
                    }
                } catch (Throwable $e) {
                    $writerError = $e;
                } finally {
                    $group->done();
                }
            });

            $observed = [];
            foreach (['tx-open', 'after-rollback', 'tx-open-again', 'after-commit'] as $step) {
                $writerReady->pop(5);
                $observed[$step] = $this->balanceOf($proxy, 1);
                $readerDone->push(true);
            }
            $group->wait(5);

            $this->assertNull($writerError, '写入协程不应有异常');
            $this->assertSame(
                ['tx-open' => 100, 'after-rollback' => 100, 'tx-open-again' => 100, 'after-commit' => 999],
                $observed
            );
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * A2b REPEATABLE READ 快照：读协程的事务在写协程提交前已做过一致性读，提交后仍读旧值，直到自己的事务结束.
     */
    public function testSnapshotIsolationIgnoresLaterCommitsInsideLongTransaction(): void
    {
        $this->runInCoroutine(function (): void {
            $this->seedAccounts(1, 100);
            $proxy = $this->proxy;
            $committed = new Channel(1);

            $proxy->beginTransaction();
            $first = $this->balanceOf($proxy, 1);

            Coroutine::create(function () use ($proxy, $committed): void {
                $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = 200 WHERE id = 1');
                $committed->push(true);
            });

            $committed->pop(5);
            $this->pause();
            $inside = $this->balanceOf($proxy, 1);
            $proxy->commit();
            $after = $this->balanceOf($proxy, 1);

            $this->note(sprintf('快照隔离：事务内首次读=%d，他人提交后事务内再读=%d，自己的事务结束后读=%d', $first, $inside, $after));
            $this->assertSame(100, $first);
            $this->assertSame(100, $inside, 'REPEATABLE READ 下事务内不应看到他人后来提交的数据');
            $this->assertSame(200, $after);
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * A3 20 个协程并发 INSERT（非事务）：insertId 与写入的行一一对应.
     */
    public function testConcurrentInsertsReturnTheirOwnLastInsertId(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;

            $results = $this->runConcurrently(20, function (int $i) use ($proxy): array {
                $mark = 'worker-' . $i;
                $id = (int) $proxy->execute('INSERT INTO ' . self::LOG_TABLE . ' (worker, mark) VALUES (?, ?)', [$i, $mark])->getInsertId();
                $this->pause(0.005);
                $row = $proxy->query('SELECT worker, mark FROM ' . self::LOG_TABLE . ' WHERE id = ?', [$id])->getResultSet()[0];
                return ['id' => $id, 'worker' => (int) $row['worker'], 'mark' => $row['mark']];
            });

            $this->assertSame([], $this->errorsOf($results), '并发写入不应有异常');
            $ids = [];
            foreach ($results as $i => $item) {
                $row = $item['result'];
                $this->assertSame('worker-' . $i, $row['mark'], "协程 {$i} 的 insertId 对应到了别人的行");
                $this->assertSame($i, $row['worker']);
                $ids[] = $row['id'];
            }
            $this->assertCount(20, array_unique($ids), 'insertId 不应重复');

            $rows = $this->observer->query('SELECT worker, mark FROM ' . self::LOG_TABLE)->fetchAll(PDO::FETCH_ASSOC);
            $workers = array_map('intval', array_column($rows, 'worker'));
            sort($workers);
            $this->assertSame(range(0, 19), $workers, '落库的 20 行应恰好是 20 个协程各一行');
            foreach ($rows as $row) {
                $this->assertSame('worker-' . $row['worker'], $row['mark'], '落库行的 worker 与 mark 应来自同一个协程');
            }
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * A4 10 个协程各 10 次悲观锁自增同一行：终值恰好 100.
     */
    public function testPessimisticIncrementIsExactUnderConcurrency(): void
    {
        $this->runInCoroutine(function (): void {
            $this->seedAccounts(1, 0);
            $proxy = $this->makeProxy(['pool' => ['max_active' => 10, 'wait_timeout' => 3.0]]);

            $results = $this->runConcurrently(10, function () use ($proxy): int {
                for ($n = 0; $n < 10; ++$n) {
                    $proxy->transaction(function () use ($proxy): void {
                        $balance = (int) $proxy->query('SELECT balance FROM ' . self::ACCOUNT_TABLE . ' WHERE id = 1 FOR UPDATE')->getResultSet()[0]['balance'];
                        $this->pause(0.002);
                        $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = ? WHERE id = 1', [$balance + 1]);
                    });
                }
                return 10;
            });

            $this->assertSame([], $this->errorsOf($results));
            $this->assertSame([1 => 100], $this->balances(), 'FOR UPDATE 自增不应丢失更新');
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * A4b 对照组：不加锁的读改写在协程并发下会丢失更新（只记录，说明 A4 不是必然通过）.
     */
    public function testUnlockedReadModifyWriteLosesUpdates(): void
    {
        $this->runInCoroutine(function (): void {
            $this->seedAccounts(1, 0);
            $proxy = $this->makeProxy(['pool' => ['max_active' => 10, 'wait_timeout' => 3.0]]);

            $results = $this->runConcurrently(10, function () use ($proxy): int {
                for ($n = 0; $n < 10; ++$n) {
                    $proxy->transaction(function () use ($proxy): void {
                        $balance = (int) $proxy->query('SELECT balance FROM ' . self::ACCOUNT_TABLE . ' WHERE id = 1')->getResultSet()[0]['balance'];
                        $this->pause(0.002);
                        $proxy->execute('UPDATE ' . self::ACCOUNT_TABLE . ' SET balance = ? WHERE id = 1', [$balance + 1]);
                    });
                }
                return 10;
            });

            $this->assertSame([], $this->errorsOf($results));
            $final = $this->balances()[1];
            $this->note(sprintf('对照组（不加锁的读改写）：100 次自增后终值=%d，丢失 %d 次', $final, 100 - $final));
            $this->assertGreaterThan(0, $final);
            $this->assertLessThanOrEqual(100, $final);
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * A5 两个协程各自迭代游标并交错让出，行集合不混.
     */
    public function testConcurrentCursorsDoNotMixRows(): void
    {
        $this->runInCoroutine(function (): void {
            $this->seedLogs(30);
            $proxy = $this->proxy;

            $results = $this->runConcurrently(2, function (int $i) use ($proxy): array {
                $min = $i * 15 + 1;
                $ids = [];
                foreach ($proxy->cursor('SELECT id FROM ' . self::LOG_TABLE . ' WHERE id BETWEEN ? AND ? ORDER BY id', [$min, $min + 14]) as $row) {
                    $ids[] = (int) $row->getResultSet()['id'];
                    $this->pause(0.002);
                }
                return $ids;
            });

            $this->assertSame([], $this->errorsOf($results));
            $this->assertSame(range(1, 15), $results[0]['result']);
            $this->assertSame(range(16, 30), $results[1]['result']);
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * 旁观连接看到的指定列.
     * @return array<int, int>
     */
    protected function columnOf(string $column): array
    {
        $rows = $this->observer->query('SELECT id, ' . $column . ' FROM ' . self::ACCOUNT_TABLE . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        return array_map('intval', array_column($rows, $column, 'id'));
    }
}
