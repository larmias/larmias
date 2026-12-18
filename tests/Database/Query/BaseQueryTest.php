<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Query;

use Generator;
use Larmias\Contracts\CollectionInterface;
use Larmias\Database\Contracts\BuilderInterface;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Contracts\ExecuteResultInterface;
use Larmias\Database\Contracts\SqlPrepareInterface;
use Larmias\Database\Entity\Expression;
use Larmias\Database\Exceptions\QueryException;
use Larmias\Database\Query\BaseQuery;
use LarmiasTest\Database\Builder\TestBuilder;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class BaseQueryTest extends TestCase
{
    private TestBaseQuery $baseQuery;

    private ConnectionInterface $connection;

    protected function setUp(): void
    {
        $this->connection = Mockery::mock(ConnectionInterface::class);
        $this->baseQuery = new TestBaseQuery();
        $this->baseQuery->setConnection($this->connection);
        $this->baseQuery->setBuilder(new TestBuilder());
    }

    public function testTable(): void
    {
        $result = $this->baseQuery->table('users');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals('users', $this->baseQuery->getTable());
    }

    public function testTableWithAlias(): void
    {
        $result = $this->baseQuery->table('users u');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals(['users' => 'u'], $this->baseQuery->getTable());
        $this->assertEquals(['users' => 'u'], $this->baseQuery->getOptions()['alias']);
    }

    public function testTableWithMultipleTables(): void
    {
        $result = $this->baseQuery->table('users,posts');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals(['users', 'posts'], $this->baseQuery->getTable());
    }

    public function testTableWithArray(): void
    {
        $result = $this->baseQuery->table(['users', 'posts']);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals(['users', 'posts'], $this->baseQuery->getTable());
    }

    public function testName(): void
    {
        $this->connection->shouldReceive('getConfig')
            ->with('prefix', '')
            ->andReturn('tbl_');

        $result = $this->baseQuery->name('users');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals('users', $this->baseQuery->getName());
        $this->assertEquals('tbl_users', $this->baseQuery->getTable());
    }

    public function testAlias(): void
    {
        $result = $this->baseQuery->table('t')->alias('u');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $result = $this->baseQuery->getOptions()['alias'];
        $this->assertEquals(['t' => 'u'], $result);

        $result = $this->baseQuery->newQuery()->alias(['users' => 'u', 'posts' => 'p']);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $result = $result->getOptions()['alias'];
        $this->assertEquals(['users' => 'u', 'posts' => 'p'], $result);
    }

    public function testData(): void
    {
        $data = ['name' => 'John', 'email' => 'john@example . com'];
        $result = $this->baseQuery->data($data);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals($data, $this->baseQuery->getData());
    }

    public function testField(): void
    {
        $result = $this->baseQuery->field('id,name,email');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals(['id', 'name', 'email'], $this->baseQuery->getOptions()['field']);
    }

    public function testFieldWithArray(): void
    {
        $result = $this->baseQuery->field(['id', 'name']);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals(['id', 'name'], $this->baseQuery->getOptions()['field']);
    }

    public function testFieldWithExpression(): void
    {
        $expression = new Expression('COUNT(*) as count');
        $result = $this->baseQuery->field($expression);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertContains($expression, $this->baseQuery->getOptions()['field']);
    }

    public function testFieldRaw(): void
    {
        $result = $this->baseQuery->fieldRaw('COUNT(*) as count', [1]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $expression = $this->baseQuery->getOptions()['field'][0];
        $this->assertInstanceOf(Expression::class, $expression);
        $this->assertEquals('COUNT(*) as count', $expression->getValue());
    }

    public function testOrderBy(): void
    {
        $result = $this->baseQuery->orderBy('created_at', 'desc');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['created_at' => 'desc']], $this->baseQuery->getOptions()['order']);
    }

    public function testOrderByWithArray(): void
    {
        $result = $this->baseQuery->orderBy(['created_at', 'updated_at'], 'desc');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['created_at,updated_at' => 'desc']], $this->baseQuery->getOptions()['order']);
    }

    public function testOrderByRaw(): void
    {
        $result = $this->baseQuery->orderByRaw('FIELD(id, 1, 2, 3)', [1, 2, 3]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $expression = $this->baseQuery->getOptions()['order'][0];
        $this->assertInstanceOf(Expression::class, $expression);
        $this->assertEquals('FIELD(id, 1, 2, 3)', $expression->getValue());
    }

    public function testGroupBy(): void
    {
        $result = $this->baseQuery->groupBy('category');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['category']], $this->baseQuery->getOptions()['group']);
    }

    public function testGroupByWithArray(): void
    {
        $result = $this->baseQuery->groupBy(['category', 'status']);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['category', 'status']], $this->baseQuery->getOptions()['group']);
    }

    public function testGroupByRaw(): void
    {
        $result = $this->baseQuery->groupByRaw('DATE(created_at)', []);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $expression = $this->baseQuery->getOptions()['group'][0];
        $this->assertInstanceOf(Expression::class, $expression);
        $this->assertEquals('DATE(created_at)', $expression->getValue());
    }

    public function testHaving(): void
    {
        $result = $this->baseQuery->having('COUNT(*) > 1', [1]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $entry = $this->baseQuery->getOptions()['having'][0];
        $this->assertSame('AND', $entry['logic']);
        $expression = $entry['condition'];
        $this->assertInstanceOf(Expression::class, $expression);
        $this->assertEquals('COUNT(*) > 1', $expression->getValue());
    }

    public function testOrHaving(): void
    {
        $result = $this->baseQuery->orHaving('SUM(amount) > 100', [100]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $entry = $this->baseQuery->getOptions()['having'][0];
        $this->assertSame('OR', $entry['logic']);
        $expression = $entry['condition'];
        $this->assertInstanceOf(Expression::class, $expression);
        $this->assertEquals('SUM(amount) > 100', $expression->getValue());
    }

    public function testHavingKeepsCallOrder(): void
    {
        $this->baseQuery->having('a > ?', [1])
            ->orHaving('b > ?', [2])
            ->having('c > ?', [3]);

        $having = $this->baseQuery->getOptions()['having'];
        $this->assertSame(['AND', 'OR', 'AND'], array_column($having, 'logic'));
        $this->assertSame(['a > ?', 'b > ?', 'c > ?'], array_map(fn (array $entry) => $entry['condition']->getValue(), $having));
    }

    public function testOffsetAndLimit(): void
    {
        $result = $this->baseQuery->offset(10)->limit(20);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals(10, $this->baseQuery->getOptions()['offset']);
        $this->assertEquals(20, $this->baseQuery->getOptions()['limit']);
    }

    public function testOffsetRejectsNegativeValue(): void
    {
        $this->expectException(QueryException::class);

        $this->baseQuery->offset(-1);
    }

    public function testLimitRejectsNegativeValue(): void
    {
        $this->expectException(QueryException::class);

        $this->baseQuery->limit(-1);
    }

    public function testPage(): void
    {
        $result = $this->baseQuery->page(2, 15);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals(15, $this->baseQuery->getOptions()['offset']);
        $this->assertEquals(15, $this->baseQuery->getOptions()['limit']);
    }

    public function testPageRejectsInvalidValues(): void
    {
        $this->expectException(QueryException::class);

        $this->baseQuery->page(0, 15);
    }

    public function testIncrAndDecr(): void
    {
        $result = $this->baseQuery->incr('visit_count', 1.0);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['visit_count', 1.0]], $this->baseQuery->getOptions()['incr']);

        $result = $this->baseQuery->decr('stock', 1.0);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['visit_count', 1.0], ['stock', -1.0]], $this->baseQuery->getOptions()['incr']);
    }

    public function testUseSoftDelete(): void
    {
        $result = $this->baseQuery->useSoftDelete('deleted_at', [' != ', null], 1);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([
            'field' => 'deleted_at',
            'condition' => [' != ', null],
            'value' => 1,
            'column' => 'deleted_at',
        ], $this->baseQuery->getOptions()['soft_delete']);
    }

    public function testSoftDeleteColumnSeparatesQueryFieldAndWriteColumn(): void
    {
        $this->baseQuery->table('users')->where('id', 1)->useSoftDelete('{table}.deleted', ['=', 0], 1, 'deleted');

        $sqlPrepare = $this->baseQuery->buildPrepare(\Larmias\Database\Contracts\QueryInterface::BUILD_SQL_DELETE);

        $this->assertStringContainsString('SET deleted = ?', $sqlPrepare->getSql());
        $this->assertStringContainsString('WHERE id = ?', $sqlPrepare->getSql());
        $this->assertStringNotContainsString('SET users.deleted', $sqlPrepare->getSql());
        $this->assertSame([1, 1], $sqlPrepare->getBindings());
        $this->assertStringContainsString('AND users.deleted = ?', $this->baseQuery->buildPrepare()->getSql());
    }

    public function testSoftDeleteColumnDerivedFromLegacyQualifiedField(): void
    {
        $this->baseQuery->table('users')->useSoftDelete('{table}.deleted', ['=', 0], 1);

        $this->assertSame('deleted', $this->baseQuery->getOptions()['soft_delete']['column']);
    }

    public function testLockForUpdate(): void
    {
        $result = $this->baseQuery->lockForUpdate();
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals('lockForUpdate', $this->baseQuery->getOptions()['lock']);
    }

    public function testSharedLock(): void
    {
        $result = $this->baseQuery->sharedLock();
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals('sharedLock', $this->baseQuery->getOptions()['lock']);
    }

    public function testUnion(): void
    {
        $closure = function ($query) {
            return $query->table('users')->where('status', 'active');
        };

        $result = $this->baseQuery->union($closure);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $options = $this->baseQuery->getOptions();
        $this->assertEquals('UNION', $options['union']['type']);
        $this->assertNotEmpty($options['union']['list']);
    }

    public function testUnionAll(): void
    {
        $result = $this->baseQuery->unionAll('SELECT * FROM posts');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $options = $this->baseQuery->getOptions();
        $this->assertEquals('UNION ALL', $options['union']['type']);
        $this->assertContains('SELECT * FROM posts', $options['union']['list']);
    }

    public function testDistinct(): void
    {
        $result = $this->baseQuery->distinct(true);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertTrue($this->baseQuery->getOptions()['distinct']);
    }

    public function testForceIndex(): void
    {
        $result = $this->baseQuery->forceIndex('idx_users_name');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals('idx_users_name', $this->baseQuery->getOptions()['forceIndex']);
    }

    public function testForceIndexRejectsEmptyValue(): void
    {
        $this->expectException(QueryException::class);

        $this->baseQuery->forceIndex('');
    }

    public function testComment(): void
    {
        $result = $this->baseQuery->comment('Test comment');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals('Test comment', $this->baseQuery->getOptions()['comment']);
    }

    public function testGetOptionsAndSetOptions(): void
    {
        $originalOptions = $this->baseQuery->getOptions();
        $modifiedOptions = $originalOptions;
        $modifiedOptions['test_option'] = 'test_value';

        $result = $this->baseQuery->setOptions($modifiedOptions);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals($modifiedOptions, $this->baseQuery->getOptions());
    }

    public function testRemoveOptions(): void
    {
        $result = $this->baseQuery->removeOptions('limit');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $options = $this->baseQuery->getOptions();
        $this->assertArrayNotHasKey('limit', $options);
    }

    public function testGetAndSetPrimaryKey(): void
    {
        $this->assertEquals('id', $this->baseQuery->getPrimaryKey());

        $result = $this->baseQuery->setPrimaryKey('user_id');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals('user_id', $this->baseQuery->getPrimaryKey());
    }

    public function testGetAndSetConnection(): void
    {
        $newConnection = $this->createMock(ConnectionInterface::class);
        $result = $this->baseQuery->setConnection($newConnection);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertSame($newConnection, $this->baseQuery->getConnection());
    }

    public function testGetAndSetBuilder(): void
    {
        $newBuilder = $this->createMock(BuilderInterface::class);
        $result = $this->baseQuery->setBuilder($newBuilder);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertSame($newBuilder, $this->baseQuery->getBuilder());
    }

    public function testNewQuery(): void
    {
        $newQuery = $this->baseQuery->newQuery();
        $this->assertInstanceOf(TestBaseQuery::class, $newQuery);
        $this->assertNotSame($this->baseQuery, $newQuery);
        $this->assertSame($this->connection, $newQuery->getConnection());
    }

    public function testBuildSql(): void
    {
        $sqlPrepare = $this->createMock(SqlPrepareInterface::class);
        $sqlPrepare->method('getSql')->willReturn('SELECT * FROM users');
        $sqlPrepare->method('getBindings')->willReturn([]);

        $this->connection->shouldReceive('buildSql')->andReturn('SELECT * FROM users');

        $sql = $this->baseQuery->buildSql();
        $this->assertEquals('SELECT * FROM users', $sql);
    }

    public function testExecute(): void
    {
        $executeResult = $this->createMock(ExecuteResultInterface::class);
        $executeResult->method('getRowCount')->willReturn(1);

        $this->connection->shouldReceive('execute')->andReturn($executeResult);

        $result = $this->baseQuery->execute('SELECT * FROM users', []);
        $this->assertEquals(1, $result);
    }

    public function testQuery(): void
    {
        $executeResult = $this->createMock(ExecuteResultInterface::class);
        $executeResult->method('getResultSet')->willReturn([['id' => 1, 'name' => 'John']]);

        $this->connection->shouldReceive('query')->andReturn($executeResult);

        $result = $this->baseQuery->query('SELECT * FROM users', []);
        $this->assertEquals([['id' => 1, 'name' => 'John']], $result);
    }

    public function testRaw(): void
    {
        $expression = $this->baseQuery->raw('COUNT(*)', [1]);
        $this->assertInstanceOf(Expression::class, $expression);
        $this->assertEquals('COUNT(*)', $expression->getValue());
        $this->assertEquals([1], $expression->getBindings());
    }

    public function testDynamicFindBy(): void
    {
        // 测试动态 findBy 方法
        $reflection = new ReflectionClass($this->baseQuery);
        $method = $reflection->getMethod('__call');
        $method->setAccessible(true);

        $result = $method->invoke($this->baseQuery, 'findByEmail', ['test@example . com']);
        $this->assertIsArray($result);
    }

    public function testDynamicMineField(): void
    {
        // 测试动态 mineField 方法
        $result = $this->baseQuery->__call('mineFieldName', ['John', 'email']);
        $this->assertNull($result);
    }

    public function testDynamicWhere(): void
    {
        // 测试动态 where 方法
        $reflection = new ReflectionClass($this->baseQuery);
        $method = $reflection->getMethod('__call');
        $method->setAccessible(true);

        $this->expectException(RuntimeException::class);
        $method->invoke($this->baseQuery, 'invalidMethod', []);
    }

    public function testDynamicWhereMagic(): void
    {
        $this->baseQuery->__call('whereId', [1]);

        $where = $this->baseQuery->getOptions()['where'];
        $this->assertSame([['logic' => 'AND', 'condition' => ['id', '=', 1]]], $where);
    }

    public function testDynamicOrWhereMagic(): void
    {
        $this->baseQuery->__call('orWhereName', ['John']);

        $where = $this->baseQuery->getOptions()['where'];
        $this->assertSame([['logic' => 'OR', 'condition' => ['name', '=', 'John']]], $where);
    }

    public function testUpdateResetsWriteState(): void
    {
        $executeResult = $this->createMock(ExecuteResultInterface::class);
        $executeResult->method('getRowCount')->willReturn(1);
        $this->connection->shouldReceive('execute')->andReturn($executeResult);

        $this->baseQuery->table('users')->incr('integral', 1)->where('id', 1);
        $result = $this->baseQuery->update(['name' => 'John']);

        $this->assertSame(1, $result);
        $this->assertSame([], $this->baseQuery->getOptions()['incr']);
        $this->assertSame([], $this->baseQuery->getOptions()['data']);
    }

    public function testUpdateDoesNotLeakCondition(): void
    {
        $executeResult = $this->createMock(ExecuteResultInterface::class);
        $executeResult->method('getRowCount')->willReturn(1);
        $this->connection->shouldReceive('execute')->andReturn($executeResult);

        $this->baseQuery->table('users')->where('id', 1);
        $this->baseQuery->update(['name' => 'John']);

        $this->assertCount(1, $this->baseQuery->getOptions()['where']);
    }

    public function testDeleteDoesNotLeakCondition(): void
    {
        $executeResult = $this->createMock(ExecuteResultInterface::class);
        $executeResult->method('getRowCount')->willReturn(1);
        $this->connection->shouldReceive('execute')->andReturn($executeResult);

        $this->baseQuery->table('users')->where('id', 1);
        $result = $this->baseQuery->delete();

        $this->assertSame(1, $result);
        $this->assertCount(1, $this->baseQuery->getOptions()['where']);
    }

    public function testExists(): void
    {
        $this->assertTrue($this->baseQuery->exists());
        $this->assertFalse($this->baseQuery->doesntExist());

        $emptyQuery = new EmptyBaseQuery();
        $emptyQuery->setConnection($this->connection);
        $emptyQuery->setBuilder(new TestBuilder());

        $this->assertFalse($emptyQuery->exists());
        $this->assertTrue($emptyQuery->doesntExist());
    }

    public function testBuildPrepare(): void
    {
        $select = $this->baseQuery->newQuery()->table('users')->where('id', 1)->buildPrepare();
        $this->assertStringContainsString('SELECT * FROM users WHERE id = ?', $select->getSql());
        $this->assertSame([1], $select->getBindings());

        $insert = $this->baseQuery->newQuery()->table('users')->data(['name' => 'John'])
            ->buildPrepare(TestBaseQuery::BUILD_SQL_INSERT);
        $this->assertStringContainsString('INSERT INTO users(name) VALUES (?)', $insert->getSql());
        $this->assertSame(['John'], $insert->getBindings());

        $update = $this->baseQuery->newQuery()->table('users')->data(['name' => 'John'])->where('id', 1)
            ->buildPrepare(TestBaseQuery::BUILD_SQL_UPDATE);
        $this->assertStringContainsString('UPDATE users SET name = ? WHERE id = ?', $update->getSql());
        $this->assertSame(['John', 1], $update->getBindings());

        $delete = $this->baseQuery->newQuery()->table('users')->where('id', 1)
            ->buildPrepare(TestBaseQuery::BUILD_SQL_DELETE);
        $this->assertStringContainsString('DELETE FROM users WHERE id = ?', $delete->getSql());
        $this->assertSame([1], $delete->getBindings());
    }

    public function testBuildPrepareRejectsEmptyInsertData(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Insert data cannot be empty');

        $this->baseQuery->table('users')->buildPrepare(TestBaseQuery::BUILD_SQL_INSERT);
    }

    public function testBuildSqlWithSub(): void
    {
        $this->connection->shouldReceive('buildSql')->andReturn('SELECT * FROM users');
        $this->baseQuery->table('users');

        $this->assertSame('( SELECT * FROM users )', $this->baseQuery->buildSql(sub: true));
    }

    public function testChunkRejectsInvalidCount(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Chunk count must be greater than zero');

        $this->baseQuery->chunk(0, fn () => true);
    }

    public function testChunkRejectsInvalidOrder(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Chunk order must be asc or desc');

        $this->baseQuery->chunk(10, fn () => true, 'id', 'bad');
    }

    public function testChunkWithEmptyResult(): void
    {
        $total = 0;

        $this->assertTrue($this->baseQuery->chunk(10, function ($resultSet) use (&$total) {
            $total += $resultSet->count();
            return true;
        }));
        $this->assertSame(0, $total);
    }

    public function testChunkByIdWithEmptyResult(): void
    {
        $this->assertTrue($this->baseQuery->chunkById(10, fn () => true));
    }

    public function testLazyWithEmptyResult(): void
    {
        $generator = $this->baseQuery->lazy(10);
        $this->assertInstanceOf(Generator::class, $generator);
        $this->assertSame([], iterator_to_array($generator));
    }

    public function testCursorWithEmptyResult(): void
    {
        $generator = $this->baseQuery->cursor(10);
        $this->assertInstanceOf(Generator::class, $generator);
        $this->assertSame([], iterator_to_array($generator));
    }

    public function testEachWithEmptyResult(): void
    {
        $called = false;
        $result = $this->baseQuery->each(function () use (&$called) {
            $called = true;
        }, 10);

        $this->assertTrue($result);
        $this->assertFalse($called);
    }

    public function testPaginateWithEmptyResult(): void
    {
        $page = $this->baseQuery->table('users')->paginate(10, 'page', 1);

        $this->assertSame(0, $page->total());
        $this->assertTrue($page->isEmpty());
    }

    public function testPaginateRestoresOptions(): void
    {
        $this->baseQuery->table('users')->field('id')->orderBy('id', 'desc');
        $this->baseQuery->paginate(10, 'page', 1);

        $this->assertSame(['id'], $this->baseQuery->getOptions()['field']);
        $this->assertSame([['id' => 'desc']], $this->baseQuery->getOptions()['order']);
    }

    public function testSoftDeleteBuildIsIdempotent(): void
    {
        $this->baseQuery->table('users')->useSoftDelete('{table}.deleted', ['=', 0], 1);

        $first = $this->baseQuery->buildPrepare();
        $second = $this->baseQuery->buildPrepare();

        $this->assertSame($first->getSql(), $second->getSql());
        $this->assertStringContainsString('WHERE users.deleted = ?', $first->getSql());
        $this->assertSame([0], $first->getBindings());
        $this->assertSame([], $this->baseQuery->getOptions()['where']);
    }

    public function testSoftDeleteBuildFieldWithArrayTable(): void
    {
        $this->baseQuery->table(['users' => 'u'])->useSoftDelete('{table}.deleted', ['=', 0], 1);

        $sqlPrepare = $this->baseQuery->buildPrepare();
        $sql = $sqlPrepare->getSql();

        $this->assertStringContainsString('FROM users AS u', $sql);
        $this->assertStringContainsString('WHERE u.deleted = ?', $sql);
        $this->assertSame([0], $sqlPrepare->getBindings());
    }
}

class EmptyBaseQuery extends BaseQuery
{
    public function get(): CollectionInterface
    {
        return \Larmias\Collection\collect();
    }

    public function first(): mixed
    {
        return null;
    }

    public function value(string $name, mixed $default = null): mixed
    {
        return $default;
    }
}
