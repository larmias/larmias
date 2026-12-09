<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Larmias\Database\Contracts\QueryInterface;
use Larmias\Database\Exceptions\DBException;
use Larmias\Database\Exceptions\QueryException;
use Larmias\Database\Exceptions\ResourceNotFoundException;
use Larmias\Database\Query\Contracts\JoinClauseInterface;
use Generator;

class QueryTest extends TestCase
{
    /**
     * 查询测试专用表，避免污染其它测试数据
     */
    protected const TABLE = 't_query_test';

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $query = $this->newQuery();
        $query->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        $query->execute('CREATE TABLE ' . self::TABLE . ' (
            `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
            `name` varchar(50) NOT NULL DEFAULT \'\',
            `score` int(11) NOT NULL DEFAULT 0,
            `deleted` tinyint(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $query->table(self::TABLE)->insertAll([
            ['name' => 'first', 'score' => 10],
            ['name' => 'second', 'score' => 20],
            ['name' => 'third', 'score' => 30],
        ]);
    }

    /**
     * @return void
     */
    protected function tearDown(): void
    {
        try {
            $this->newQuery()->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        } catch (\Throwable) {
        }

        parent::tearDown();
    }

    /**
     * @return QueryInterface
     */
    protected function newTestQuery(): QueryInterface
    {
        return $this->newQuery()->table(self::TABLE);
    }
    /**
     * @return void
     */
    public function testWhereClosure(): void
    {
        $query = $this->newQuery()->table('t_user');

        $result = $query->where('id', 1)->where(['username' => 'test'])->where(function (QueryInterface $query) {
            $query->where('status', '=', 1)->where('integral', '>', 1)->where(function (QueryInterface $query) {
                $query->where('password', '<>', '');
            });
        })->buildSql();
        $this->assertSame($result, "SELECT * FROM `t_user` WHERE `id` = 1 AND `username` = 'test' AND ( `status` = 1 AND `integral` > 1 AND ( `password` <> '' ) )");
    }

    /**
     * @return void
     */
    public function testWhereMix(): void
    {
        $query = $this->newQuery()->table('t_user');
        $result = $query->where('id = 1')->whereNull('info')->whereNotNull('update_time')
            ->whereIn('id', [1, 2, 3])
            ->whereNotIn('id', '4,5')
            ->whereBetween('id', [1, 2])
            ->whereNotBetween('id', [4, 5])
            ->whereLike('name', '%test%')
            ->whereNotLike('name', '%test%')
            ->whereExists('id', 'test')
            ->whereNotExists('id', 'test')
            ->whereColumn('create_time', '>', 'update_time')
            ->buildSql();
        $this->assertSame("SELECT * FROM `t_user` WHERE id = 1 AND `info` IS NULL AND `update_time` IS NOT NULL AND `id` IN (1,2,3) AND `id` NOT IN ('4','5') AND `id` BETWEEN 1 AND 2 AND `id` NOT BETWEEN 4 AND 5 AND `name` LIKE '%test%' AND `name` NOT LIKE '%test%' AND `id` EXISTS ( test ) AND `id` NOT EXISTS ( test ) AND (`create_time` > `update_time`)", $result);
    }

    /**
     * @return void
     */
    public function testGet(): void
    {
        $query = $this->newQuery();
        $collect = $query->table('t_user')->get();
        $this->assertTrue($collect->isNotEmpty());
    }

    /**
     * @return void
     */
    public function testFirst(): void
    {
        $query = $this->newQuery();
        $data = $query->table('t_user')->first();
        $this->assertNotNull($data);
    }

    /**
     * @return void
     */
    public function testBuildSql(): void
    {
        $query = $this->newQuery();
        $query->table('test')->field('id,name')->where('id', 1);
        $this->assertSame($query->buildSql(), 'SELECT `id`,`name` FROM `test` WHERE `id` = 1');
        $query->where('integral', '>', 100);
        $this->assertSame($query->buildSql(), 'SELECT `id`,`name` FROM `test` WHERE `id` = 1 AND `integral` > 100');
    }

    /**
     * @return void
     */
    public function testInsert(): void
    {
        $query = $this->newQuery();
        $result = $query->table('t_user')->insert([
            'username' => 'test',
            'password' => md5('123456')
        ]);
        $this->assertTrue($result > 0);
    }

    /**
     * @return void
     */
    public function testInsertAll(): void
    {
        $query = $this->newQuery();
        $result = $query->table('t_user')->insertAll([
            [
                'username' => 'test1',
                'password' => md5('123456')
            ],
            [
                'username' => 'test2',
                'password' => md5('123456')
            ]
        ]);
        $this->assertTrue($result > 0);
    }

    /**
     * @return void
     */
    public function testInsertGetId(): void
    {
        $query = $this->newQuery();
        $data = $query->table('t_user')->orderBy('id', 'DESC')->first();
        $id = $data ? $data['id'] : 0;
        $result = $query->table('t_user')->insertGetId([
            'username' => 'test',
            'password' => md5('123456')
        ]);
        $this->assertSame(intval($result), $id + 1);
    }

    /**
     * @return void
     */
    public function testUpdate(): void
    {
        $query = $this->newQuery();
        $result = $query->table('t_user')->where('id', $query->table('t_user')->orderBy('id', 'DESC')->value('id'))->update([
            'password' => md5('123456789'),
            'update_time' => date('Y-m-d H:i:s')
        ]);
        $this->assertTrue($result > 0);
    }

    /**
     * @return void
     */
    public function testDelete(): void
    {
        $query = $this->newQuery();
        $result = $query->table('t_user')->where('id', $query->table('t_user')->orderBy('id', 'DESC')->value('id'))->delete();
        $this->assertTrue($result > 0);
    }

    /**
     * @return void
     */
    public function testPaginate(): void
    {
        $query = $this->newQuery();
        $page = $query->table('t_user')->paginate(page: 1);
        $this->assertTrue($page->count() > 0);
    }

    /**
     * @return void
     */
    public function testChunk(): void
    {
        $query = $this->newQuery();
        $result = $query->table('t_user')->chunk(10, function () {
            return true;
        });

        $this->assertTrue($result);
    }

    /**
     * @return void
     */
    public function testSubQuery(): void
    {
        $this->handleException(function () {
            $query = $this->newQuery();
            $subTable = $this->newQuery()->table('t_user')->buildSql(sub: true);
            $list = $query->table([$subTable => 'user'])->get();
            $this->assertTrue($list->isNotEmpty());

            $list = $this->newQuery()->table('t_user')->whereIn('id', function (QueryInterface $query) {
                $query->table('t_user')->field('id')->where('id', '>', 1);
            })->get();

            $this->assertTrue($list->isNotEmpty());
        });
    }

    /**
     * @return void
     */
    public function testGroupCount(): void
    {
        $query = $this->newQuery()->table('t_user');
        try {
            $count = $query->groupBy('id')->count();
        } catch (DBException $exception) {
            var_dump($exception->getSql());
            throw $exception;
        }
        $this->assertTrue($count > 0);
    }

    /**
     * @return void
     */
    public function testJoinClause(): void
    {
        $query = $this->newQuery();
        $query->table('t_user')->alias('u')->join('t_user_info i', function (JoinClauseInterface $joinClause) {
            $joinClause->on('u.id', '=', 'i.user_id')
                ->orOn('u.id', '=', 'i.id')
                ->where('u.status', 1)
                ->orWhere('u.integral', '>', -1);
        })->get();
        $this->assertTrue(true);
    }

    /**
     * @return void
     */
    public function testIncr(): void
    {
        $userId = $this->getLastUserId();
        $this->assertTrue($this->newQuery()->table('t_user')->incr('integral')->where('id', $userId)->update() > 0);
        $this->assertTrue($this->newQuery()->table('t_user')->incr('integral', 2)->where('id', $userId)->update() > 0);
        $this->assertTrue($this->newQuery()->table('t_user')->incr('integral', -2)->where('id', $userId)->update() > 0);
        $this->assertTrue($this->newQuery()->table('t_user')->incr('balance', 10.666)->where('id', $userId)->update() > 0);
        $this->assertTrue($this->newQuery()->table('t_user')->incr('balance', -1.666)->where('id', $userId)->update() > 0);
    }

    /**
     * @return void
     */
    public function testDecr(): void
    {
        $userId = $this->getLastUserId();
        $this->assertTrue($this->newQuery()->table('t_user')->decr('integral')->where('id', $userId)->update() > 0);
        $this->assertTrue($this->newQuery()->table('t_user')->decr('integral', 2)->where('id', $userId)->update() > 0);
    }

    /**
     * @return void
     */
    public function testBuildPrepare(): void
    {
        $sqlPrepare = $this->newTestQuery()->where('id', 1)->buildPrepare();
        $this->assertStringContainsString('SELECT * FROM `' . self::TABLE . '` WHERE `id` = ?', $sqlPrepare->getSql());
        $this->assertSame([1], $sqlPrepare->getBindings());

        $sqlPrepare = $this->newTestQuery()->data(['name' => 'x'])->buildPrepare(QueryInterface::BUILD_SQL_INSERT);
        $this->assertStringContainsString('INSERT INTO `' . self::TABLE . '`(`name`) VALUES (?)', $sqlPrepare->getSql());
        $this->assertSame(['x'], $sqlPrepare->getBindings());

        $sqlPrepare = $this->newTestQuery()->data(['name' => 'x'])->where('id', 1)
            ->buildPrepare(QueryInterface::BUILD_SQL_UPDATE);
        $this->assertStringContainsString('UPDATE `' . self::TABLE . '` SET `name` = ? WHERE `id` = ?', $sqlPrepare->getSql());
        $this->assertSame(['x', 1], $sqlPrepare->getBindings());

        $sqlPrepare = $this->newTestQuery()->where('id', 1)->buildPrepare(QueryInterface::BUILD_SQL_DELETE);
        $this->assertStringContainsString('DELETE FROM `' . self::TABLE . '` WHERE `id` = ?', $sqlPrepare->getSql());
        $this->assertSame([1], $sqlPrepare->getBindings());
    }

    /**
     * @return void
     */
    public function testBuildPrepareRejectsEmptyData(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Insert data cannot be empty');

        $this->newTestQuery()->buildPrepare(QueryInterface::BUILD_SQL_INSERT);
    }

    /**
     * @return void
     */
    public function testBuildSqlSub(): void
    {
        $sql = $this->newTestQuery()->where('id', 1)->buildSql(sub: true);

        $this->assertSame('( SELECT * FROM `' . self::TABLE . '` WHERE `id` = 1 )', $sql);
    }

    /**
     * @return void
     */
    public function testExists(): void
    {
        $this->assertTrue($this->newTestQuery()->where('id', 1)->exists());
        $this->assertFalse($this->newTestQuery()->where('id', 99999)->exists());
    }

    /**
     * @return void
     */
    public function testDoesntExist(): void
    {
        $this->assertTrue($this->newTestQuery()->where('id', 99999)->doesntExist());
        $this->assertFalse($this->newTestQuery()->where('id', 1)->doesntExist());
    }

    /**
     * 查询方法基于克隆实现，不应污染原查询
     * @return void
     */
    public function testFirstDoesNotLeakLimit(): void
    {
        $query = $this->newTestQuery()->where('id', 1);
        $this->assertNotNull($query->first());
        $this->assertNull($query->getOptions()['limit']);
    }

    /**
     * @return void
     */
    public function testFindDoesNotLeakWhere(): void
    {
        $query = $this->newTestQuery();
        $this->assertNotNull($query->find(1));
        $this->assertSame([], $query->getOptions()['where']);
    }

    /**
     * @return void
     */
    public function testValueDoesNotLeakField(): void
    {
        $query = $this->newTestQuery()->where('id', 1);
        $this->assertSame('first', $query->value('name'));
        $this->assertSame([], $query->getOptions()['field']);
    }

    /**
     * @return void
     */
    public function testPluckDoesNotLeakField(): void
    {
        $query = $this->newTestQuery();
        $this->assertSame(['first', 'second', 'third'], $query->pluck('name')->toArray());
        $this->assertSame([], $query->getOptions()['field']);

        $this->assertSame([1 => 'first', 2 => 'second', 3 => 'third'], $this->newTestQuery()->pluck('name', 'id')->toArray());
    }

    /**
     * @return void
     */
    public function testAggregateDoesNotLeakField(): void
    {
        $query = $this->newTestQuery();
        $this->assertSame(3, $query->count());
        $this->assertSame([], $query->getOptions()['field']);
    }

    /**
     * @return void
     */
    public function testAggregateReturnsNativeType(): void
    {
        $this->assertIsInt($this->newTestQuery()->min('id'));
        $this->assertIsInt($this->newTestQuery()->max('score'));
        $this->assertSame(60.0, $this->newTestQuery()->sum('score'));
        $this->assertSame(20.0, $this->newTestQuery()->avg('score'));
    }

    /**
     * @return void
     */
    public function testUpdateResetsWriteState(): void
    {
        $query = $this->newTestQuery()->where('id', 1)->incr('score', 1);
        $this->assertSame(1, $query->update(['name' => 'updated']));

        $this->assertSame([], $query->getOptions()['incr']);
        $this->assertSame([], $query->getOptions()['data']);
        $this->assertCount(1, $query->getOptions()['where']);
        $this->assertSame('updated', $this->newTestQuery()->where('id', 1)->value('name'));
    }

    /**
     * @return void
     */
    public function testDeleteDoesNotLeakWhere(): void
    {
        $query = $this->newTestQuery()->where('id', 3);
        $this->assertSame(1, $query->delete());
        $this->assertCount(1, $query->getOptions()['where']);
        $this->assertSame(2, $this->newTestQuery()->count());
    }

    /**
     * @return void
     */
    public function testSoftDeleteBuildSqlIsIdempotent(): void
    {
        $query = $this->newTestQuery()->useSoftDelete('deleted', ['=', 0], 1);

        $first = $query->buildSql();
        $second = $query->buildSql();

        $this->assertSame($first, $second);
        $this->assertSame(1, substr_count($first, '`deleted` = 0'));
        $this->assertSame([], $query->getOptions()['where']);
    }

    /**
     * @return void
     */
    public function testSoftDeleteDeleteBuildsUpdate(): void
    {
        $sqlPrepare = $this->newTestQuery()->where('id', 1)
            ->useSoftDelete('deleted', ['=', 0], 1)
            ->buildPrepare(QueryInterface::BUILD_SQL_DELETE);

        $this->assertStringContainsString('UPDATE `' . self::TABLE . '` SET `deleted` = ? WHERE `id` = ?', $sqlPrepare->getSql());
        $this->assertSame([1, 1], $sqlPrepare->getBindings());
    }

    /**
     * @return void
     */
    public function testBuildFieldWithAliasTable(): void
    {
        $sql = $this->newQuery()->table([self::TABLE => 'u'])
            ->useSoftDelete('{table}.deleted', ['=', 0], 1)
            ->buildSql();

        $this->assertStringContainsString('WHERE `u`.`deleted` = 0', $sql);
    }

    /**
     * @return void
     */
    public function testChunkStopsWhenCallbackReturnsFalse(): void
    {
        $this->assertFalse($this->newTestQuery()->chunk(1, fn() => false));
    }

    /**
     * @return void
     */
    public function testChunkRejectsInvalidCount(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Chunk count must be greater than zero');

        $this->newTestQuery()->chunk(0, fn() => true);
    }

    /**
     * @return void
     */
    public function testChunkRejectsInvalidOrder(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Chunk order must be asc or desc');

        $this->newTestQuery()->chunk(10, fn() => true, 'id', 'bad');
    }

    /**
     * @return void
     */
    public function testChunkWithDottedColumn(): void
    {
        $total = 0;
        $result = $this->newQuery()->table([self::TABLE => 'u'])->chunk(2, function ($resultSet) use (&$total) {
            $total += $resultSet->count();
            return true;
        }, 'u.id');

        $this->assertTrue($result);
        $this->assertSame(3, $total);
    }

    /**
     * @return void
     */
    public function testChunkById(): void
    {
        $total = 0;
        $result = $this->newTestQuery()->chunkById(2, function ($resultSet) use (&$total) {
            $total += $resultSet->count();
            return true;
        });

        $this->assertTrue($result);
        $this->assertSame(3, $total);
    }

    /**
     * @return void
     */
    public function testLazy(): void
    {
        $generator = $this->newTestQuery()->lazy(2);
        $this->assertInstanceOf(Generator::class, $generator);

        $names = [];
        foreach ($generator as $row) {
            $names[] = $row['name'];
        }
        $this->assertSame(['first', 'second', 'third'], $names);
    }

    /**
     * @return void
     */
    public function testCursor(): void
    {
        $generator = $this->newTestQuery()->cursor(2);
        $this->assertInstanceOf(Generator::class, $generator);

        $names = [];
        foreach ($generator as $row) {
            $names[] = $row['name'];
        }
        $this->assertSame(['first', 'second', 'third'], $names);
    }

    /**
     * @return void
     */
    public function testEach(): void
    {
        $names = [];
        $this->assertTrue($this->newTestQuery()->each(function ($row) use (&$names) {
            $names[] = $row['name'];
        }, 2));
        $this->assertSame(['first', 'second', 'third'], $names);
    }

    /**
     * @return void
     */
    public function testEachStopsWhenCallbackReturnsFalse(): void
    {
        $count = 0;
        $this->assertFalse($this->newTestQuery()->each(function () use (&$count) {
            $count++;
            return false;
        }, 2));
        $this->assertSame(1, $count);
    }

    /**
     * @return void
     */
    public function testPaginateRestoresOptions(): void
    {
        $query = $this->newTestQuery()->field('id')->orderBy('id', 'desc');
        $page = $query->paginate(2, 'page', 1);

        $this->assertSame(3, $page->total());
        $this->assertSame(['id'], $query->getOptions()['field']);
        $this->assertSame([['id' => 'desc']], $query->getOptions()['order']);
    }

    /**
     * @return void
     */
    public function testFindOrFailMessage(): void
    {
        $this->expectException(ResourceNotFoundException::class);
        $this->expectExceptionMessage('table=' . self::TABLE . ', id=99999 not found');

        $this->newTestQuery()->findOrFail(99999);
    }

    /**
     * @return void
     */
    public function testFirstOrFailMessage(): void
    {
        $this->expectException(ResourceNotFoundException::class);
        $this->expectExceptionMessage('table=' . self::TABLE);

        $this->newTestQuery()->where('id', 99999)->firstOrFail();
    }

    /**
     * @return void
     */
    public function testMinefieldMagicMethod(): void
    {
        $this->assertSame('first', $this->newTestQuery()->minefieldId(1, 'name'));
    }

    /**
     * @return void
     */
    public function testFindByMagicMethod(): void
    {
        $data = $this->newTestQuery()->findByName('second');

        $this->assertSame('second', $data['name']);
    }

    /**
     * @return void
     */
    public function testWhereMagicMethod(): void
    {
        $sql = $this->newTestQuery()->whereId(1)->buildSql();

        $this->assertSame('SELECT * FROM `' . self::TABLE . '` WHERE `id` = 1', $sql);
    }

    /**
     * @return void
     */
    public function testOrWhereMagicMethod(): void
    {
        $sql = $this->newTestQuery()->whereId(1)->orWhereName('second')->buildSql();

        $this->assertSame(
            'SELECT * FROM `' . self::TABLE . '` WHERE `id` = 1 OR `name` = \'second\'',
            $sql
        );
    }

    /**
     * @return void
     */
    public function testWhereStringKeyArray(): void
    {
        $sql = $this->newTestQuery()->where(['id' => ['>', 1], 'name' => 'first'])->buildSql();

        $this->assertSame('SELECT * FROM `' . self::TABLE . '` WHERE `id` > 1 AND `name` = \'first\'', $sql);
    }

    /**
     * @return void
     */
    public function testWhereKeepsLogicOrder(): void
    {
        $sql = $this->newTestQuery()
            ->where('id', 1)
            ->orWhere('name', 'second')
            ->where('score', '>', 10)
            ->buildSql();

        $this->assertSame(
            'SELECT * FROM `' . self::TABLE . '` WHERE `id` = 1 OR `name` = \'second\' AND `score` > 10',
            $sql
        );
    }

    /**
     * @return void
     */
    public function testWhereRaw(): void
    {
        $sql = $this->newTestQuery()->whereRaw('score > ?', [10])->buildSql();

        $this->assertSame('SELECT * FROM `' . self::TABLE . '` WHERE score > 10', $sql);
    }

    /**
     * @return void
     */
    public function testWhereColumnWithTwoArguments(): void
    {
        $sql = $this->newTestQuery()->whereColumn('id', 'score')->buildSql();

        $this->assertSame('SELECT * FROM `' . self::TABLE . '` WHERE (`id` = `score`)', $sql);
    }

    /**
     * @return void
     */
    public function testSelectOptions(): void
    {
        $sql = $this->newTestQuery()
            ->distinct()
            ->field('id,name')
            ->fieldRaw('COUNT(*) AS total')
            ->forceIndex('idx_name')
            ->groupBy('name')
            ->having('COUNT(*) > 1')
            ->orderBy('id', 'desc')
            ->limit(10)
            ->offset(5)
            ->lockForUpdate()
            ->comment('query test')
            ->buildSql();

        $this->assertStringContainsString('SELECT DISTINCT `id`,`name`,COUNT(*) AS total', $sql);
        $this->assertStringContainsString('FORCE INDEX ( `idx_name` )', $sql);
        $this->assertStringContainsString('GROUP BY `name`', $sql);
        $this->assertStringContainsString('Having COUNT(*) > 1', $sql);
        $this->assertStringContainsString('ORDER BY `id` DESC', $sql);
        $this->assertStringContainsString('LIMIT 5,10', $sql);
        $this->assertStringContainsString('FOR UPDATE', $sql);
        $this->assertStringContainsString('/* query test */', $sql);
    }

    /**
     * @return void
     */
    public function testUnion(): void
    {
        $sql = $this->newTestQuery()->where('id', 1)
            ->union(function (QueryInterface $query) {
                $query->table(self::TABLE)->where('id', 2);
            })
            ->buildSql();

        $this->assertStringContainsString('UNION SELECT * FROM `' . self::TABLE . '` WHERE `id` = 2', $sql);

        $sql = $this->newTestQuery()->where('id', 1)
            ->unionAll('SELECT * FROM ' . self::TABLE)
            ->buildSql();

        $this->assertStringContainsString('UNION ALL ( SELECT * FROM ' . self::TABLE . ' )', $sql);
    }

    /**
     * @return void
     */
    public function testPage(): void
    {
        $sql = $this->newTestQuery()->page(2, 10)->buildSql();

        $this->assertStringContainsString('LIMIT 10,10', $sql);
    }
}