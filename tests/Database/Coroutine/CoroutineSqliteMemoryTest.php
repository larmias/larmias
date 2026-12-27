<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Coroutine;

use PHPUnit\Framework\Attributes\Group;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\WaitGroup;
use Throwable;

use function array_filter;
use function implode;
use function ksort;
use function str_contains;
use function str_starts_with;

/**
 * SQLite 私有内存库（:memory:）配连接池：每条连接是一个独立的空库.
 *
 * 这是现状记录：顺序执行时总是复用同一条连接所以看不出问题，一旦多个协程同时各占一条连接，
 * 新建连接看到的是另一个空库。SQLite 没有 IO 钩子，所以用"事务 + 屏障"让三个协程同时持有连接.
 *
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class CoroutineSqliteMemoryTest extends CoroutineTestCase
{
    protected static string $driver = 'sqlite';

    public function testMemoryDatabaseIsPrivateToEachPooledConnection(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->makeProxy(['pool' => ['max_active' => 3, 'wait_timeout' => 3.0]]);

            // 只用一条连接建表并写入
            $proxy->execute('CREATE TABLE memo (id INTEGER PRIMARY KEY AUTOINCREMENT, value TEXT)');
            $proxy->execute('INSERT INTO memo (value) VALUES (?)', ['setup']);

            $sequential = $this->runInChild(fn (): int => (int) $proxy->query('SELECT COUNT(*) AS n FROM memo')->getResultSet()[0]['n']);
            $this->note('顺序执行的下一个协程看到的行数：' . ($sequential['error']?->getMessage() ?? (string) $sequential['result']));

            $ready = new Channel(3);
            $go = new Channel(3);
            $group = new WaitGroup();
            $outcomes = [];

            for ($i = 0; $i < 3; ++$i) {
                $group->add();
                Coroutine::create(function () use ($i, $proxy, $ready, $go, $group, &$outcomes): void {
                    $proxy->beginTransaction();
                    $ready->push(true);
                    $go->pop(5);
                    try {
                        $outcomes[$i] = 'rows=' . (int) $proxy->query('SELECT COUNT(*) AS n FROM memo')->getResultSet()[0]['n'];
                    } catch (Throwable $e) {
                        $outcomes[$i] = 'error: ' . $e->getMessage();
                    }
                    $this->captureMessage(fn () => $proxy->rollback());
                    $group->done();
                });
            }

            for ($i = 0; $i < 3; ++$i) {
                $ready->pop(2);
            }
            $holding = $proxy->dbPool()->getConnectionCount() - $proxy->dbPool()->getIdleCount();
            for ($i = 0; $i < 3; ++$i) {
                $go->push(true);
            }
            $group->wait(5);
            ksort($outcomes);

            $this->assertSame(3, $holding, '三个协程应同时各持有一条连接');
            $this->note('同时持有连接的 3 个协程各自看到：' . implode(' | ', $outcomes));
            $this->assertSame([], array_filter($outcomes, static fn (string $outcome): bool => str_contains($outcome, 'locked')), '不应出现 database is locked');
            $this->assertNotSame([], array_filter($outcomes, static fn (string $outcome): bool => str_starts_with($outcome, 'error')), '并发新建的连接看不到建表连接里的表，说明 :memory: 库没有在池内共享');
            $this->assertPoolBalanced($proxy);
        });
    }
}
