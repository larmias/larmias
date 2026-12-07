<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Query;

use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Contracts\BuilderInterface;
use Larmias\Database\Contracts\ExecuteResultInterface;
use Larmias\Database\Contracts\SqlPrepareInterface;
use Larmias\Database\Entity\Expression;
use Larmias\Database\Exceptions\QueryException;
use LarmiasTest\Database\Builder\TestBuilder;
use Mockery;
use PHPUnit\Framework\TestCase;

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
        $expression = $this->baseQuery->getOptions()['having']['AND'][0];
        $this->assertInstanceOf(Expression::class, $expression);
        $this->assertEquals('COUNT(*) > 1', $expression->getValue());
    }

    public function testOrHaving(): void
    {
        $result = $this->baseQuery->orHaving('SUM(amount) > 100', [100]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $expression = $this->baseQuery->getOptions()['having']['OR'][0];
        $this->assertInstanceOf(Expression::class, $expression);
        $this->assertEquals('SUM(amount) > 100', $expression->getValue());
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
        $this->assertEquals(['deleted_at', [' != ', null], 1], $this->baseQuery->getOptions()['soft_delete']);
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
        $reflection = new \ReflectionClass($this->baseQuery);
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
        $reflection = new \ReflectionClass($this->baseQuery);
        $method = $reflection->getMethod('__call');
        $method->setAccessible(true);

        $this->expectException(\RuntimeException::class);
        $method->invoke($this->baseQuery, 'invalidMethod', []);
    }
}
