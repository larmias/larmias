<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Coroutine;

use PHPUnit\Framework\Attributes\Group;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\WaitGroup;
use Throwable;

use function array_column;
use function array_unique;
use function array_values;

/**
 * 连接池与协程：并发借用不突破 max_active，事务连接不会被其它协程拿走.
 *
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class CoroutinePoolTest extends CoroutineTestCase
{
    /**
     * D1 20 个协程并发查询，max_active=3.
     */
    public function testConcurrentBorrowersNeverExceedMaxActive(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->makeProxy(['pool' => ['max_active' => 3, 'wait_timeout' => 3.0]]);

            $results = $this->runConcurrently(20, function () use ($proxy): int {
                $id = $this->connectionId($proxy);
                $this->pause(0.01);
                return $id;
            });

            $this->assertSame([], $this->errorsOf($results));
            $this->assertCount(20, $results);
            $ids = array_column($results, 'result');
            $this->assertCount(3, array_unique($ids), '并发借用最多只会用到 max_active 条物理连接');
            $this->assertSame(3, $proxy->dbPool()->getConnectionCount());
            $this->assertPoolBalanced($proxy);
        });
    }

    /**
     * D2 事务跨多个让出点始终持有同一连接，其它协程只能共用剩下的那一条.
     */
    public function testTransactionKeepsItsConnectionWhileOthersShareTheRest(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->makeProxy(['pool' => ['max_active' => 2, 'wait_timeout' => 3.0]]);
            $holderReady = new Channel(1);
            $releaseHolder = new Channel(1);
            $group = new WaitGroup();
            $holderIds = [];
            $holderError = null;
            $group->add();

            Coroutine::create(function () use ($proxy, $holderReady, $releaseHolder, $group, &$holderIds, &$holderError): void {
                try {
                    $proxy->beginTransaction();
                    $holderReady->push(true);
                    $releaseHolder->pop(5);
                    for ($i = 0; $i < 5; ++$i) {
                        $holderIds[] = $this->connectionId($proxy);
                        $this->pause(0.01);
                    }
                    $proxy->commit();
                } catch (Throwable $e) {
                    $holderError = $e;
                } finally {
                    $group->done();
                }
            });
            $holderReady->pop(2);

            $others = $this->runConcurrently(2, function () use ($proxy): array {
                $ids = [];
                for ($i = 0; $i < 5; ++$i) {
                    $ids[] = $this->connectionId($proxy);
                    $this->pause(0.01);
                }
                return array_values(array_unique($ids));
            });
            $releaseHolder->push(true);
            $group->wait(5);

            $this->assertNull($holderError);
            $this->assertSame([], $this->errorsOf($others));
            $this->assertCount(5, $holderIds);
            $this->assertCount(1, array_unique($holderIds), '事务跨让出点后换了连接');
            foreach ($others as $i => $item) {
                $this->assertCount(1, $item['result'], "协程 {$i} 应只用到剩下的一条连接");
                $this->assertNotContains($holderIds[0], $item['result'], "协程 {$i} 拿到了事务正在持有的连接");
            }
            $this->assertSame($others[0]['result'], $others[1]['result'], '两个旁观协程应共用同一条剩余连接');
            $this->assertPoolBalanced($proxy);
        });
    }
}
