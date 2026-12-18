<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Builder;

use Larmias\Database\Entity\Expression;
use Larmias\Database\Entity\SqlPrepare;
use Larmias\Database\Exceptions\QueryException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class BuilderTest extends TestCase
{
    private TestBuilder $builder;

    protected function setUp(): void
    {
        $this->builder = new TestBuilder();
    }

    public function testInsert(): void
    {
        $options = [
            'table' => 'users',
            'data' => [
                'name' => 'John Doe',
                'email' => 'john@example.com',
            ],
            'comment' => 'Insert test',
        ];

        $sqlPrepare = $this->builder->insert($options);
        $sql = $sqlPrepare->getSql();

        $this->assertStringContainsString('INSERT INTO users(name,email)', $sql);
        $this->assertStringContainsString('VALUES (?,?)', $sql);
        $this->assertStringContainsString('/* Insert test */', $sql);
        $this->assertEquals(['John Doe', 'john@example.com'], $sqlPrepare->getBindings());
    }

    public function testInsertAll(): void
    {
        $options = [
            'table' => 'users',
            'data' => [
                [
                    'name' => 'John Doe',
                    'email' => 'john@example.com',
                ],
                [
                    'name' => 'Jane Smith',
                    'email' => 'jane@example.com',
                ],
            ],
            'comment' => 'Batch insert test',
        ];

        $sqlPrepare = $this->builder->insertAll($options);
        $sql = $sqlPrepare->getSql();

        $this->assertStringContainsString('INSERT INTO users(name,email)', $sql);
        $this->assertStringContainsString('(?,?)', $sql);
        $this->assertStringContainsString('/* Batch insert test */', $sql);
        $this->assertEquals(['John Doe', 'john@example.com', 'Jane Smith', 'jane@example.com'], $sqlPrepare->getBindings());
    }

    public function testInsertAllAlignsValuesByFieldOrder(): void
    {
        $sqlPrepare = $this->builder->insertAll([
            'table' => 'users',
            'data' => [
                ['name' => 'a', 'score' => 10],
                ['score' => 20, 'name' => 'b'],
            ],
        ]);

        $this->assertStringContainsString('INSERT INTO users(name,score)', $sqlPrepare->getSql());
        $this->assertEquals(['a', 10, 'b', 20], $sqlPrepare->getBindings());
    }

    public function testInsertAllRejectsMismatchedRowsBeforeBinding(): void
    {
        $cases = [
            [[['name' => 'a', 'score' => 1], ['name' => 'b']], 'row 2 field mismatch'],
            [[['name' => 'a', 'score' => 1], ['name' => 'b', 'score' => 2, 'extra' => 3]], 'row 2 field mismatch'],
            [[['name' => 'a'], []], 'row 2 cannot be empty'],
            [[['name' => 'a'], 'bad'], 'row 2 must be an array'],
        ];

        foreach ($cases as [$rows, $message]) {
            try {
                $this->builder->insertAll(['table' => 'users', 'data' => $rows]);
                $this->fail('expected QueryException');
            } catch (QueryException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
            $this->assertSame([], $this->builder->getBindings());
        }
    }

    public function testUpdate(): void
    {
        $options = [
            'table' => 'users',
            'data' => [
                'name' => 'Updated Name',
                'email' => 'updated@example.com',
            ],
            'where' => [
                'AND' => [
                    ['id', '=', 1],
                ],
            ],
        ];

        $sqlPrepare = $this->builder->update($options);
        $sql = $sqlPrepare->getSql();

        $this->assertStringContainsString('UPDATE users SET', $sql);
        $this->assertStringContainsString('name = ?,email = ?', $sql);
        $this->assertStringContainsString('WHERE id = ?', $sql);
        $this->assertEquals(['Updated Name', 'updated@example.com', 1], $sqlPrepare->getBindings());
    }

    public function testUpdateWithIncrement(): void
    {
        $options = [
            'table' => 'users',
            'data' => [
                'name' => 'Updated Name',
            ],
            'incr' => [
                ['visit_count', 1],
            ],
            'where' => [
                'AND' => [
                    ['id', '=', 1],
                ],
            ],
        ];

        $sqlPrepare = $this->builder->update($options);

        $this->assertStringContainsString('UPDATE users SET', $sqlPrepare->getSql());
        $this->assertStringContainsString('name = ?,visit_count = visit_count + ?', $sqlPrepare->getSql());
        $this->assertStringContainsString('WHERE id = ?', $sqlPrepare->getSql());
        $this->assertEquals(['Updated Name', 1, 1], $sqlPrepare->getBindings());
    }

    public function testUpdateWithoutWhere(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Update condition cannot be empty');

        $options = [
            'table' => 'users',
            'data' => [
                'name' => 'Updated Name',
            ],
        ];

        $this->builder->update($options);
    }

    public function testUpdateRejectsEmptyData(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Update data cannot be empty');

        $this->builder->update([
            'table' => 'users',
            'data' => [],
            'where' => [
                'AND' => [
                    ['id', '=', 1],
                ],
            ],
        ]);
    }

    public function testDelete(): void
    {
        $options = [
            'table' => 'users',
            'where' => [
                'AND' => [
                    ['id', '=', 1],
                ],
            ],
        ];

        $sqlPrepare = $this->builder->delete($options);

        $this->assertStringContainsString('DELETE FROM users', $sqlPrepare->getSql());
        $this->assertStringContainsString('WHERE id = ?', $sqlPrepare->getSql());
        $this->assertEquals([1], $sqlPrepare->getBindings());
    }

    public function testDeleteWithoutWhere(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Delete condition cannot be empty');

        $options = [
            'table' => 'users',
        ];

        $this->builder->delete($options);
    }

    public function testSelect(): void
    {
        $options = [
            'field' => ['id', 'name', 'email'],
            'table' => 'users',
            'where' => [
                'AND' => [
                    ['status', '=', 'active'],
                ],
            ],
            'order' => [['created_at' => 'DESC']],
            'limit' => 10,
        ];

        $sqlPrepare = $this->builder->select($options);

        $this->assertStringContainsString('SELECT id,name,email FROM users', $sqlPrepare->getSql());
        $this->assertStringContainsString('WHERE status = ?', $sqlPrepare->getSql());
        $this->assertStringContainsString('ORDER BY created_at DESC', $sqlPrepare->getSql());
        $this->assertStringContainsString('LIMIT ?', $sqlPrepare->getSql());
        $this->assertEquals(['active', 10], $sqlPrepare->getBindings());
    }

    public function testSelectWithDistinct(): void
    {
        $options = [
            'field' => ['name'],
            'table' => 'users',
            'distinct' => true,
        ];

        $sqlPrepare = $this->builder->select($options);
        $this->assertStringContainsString('SELECT DISTINCT name FROM users', $sqlPrepare->getSql());
    }

    public function testAggregate(): void
    {
        $result = $this->builder->aggregate('COUNT', 'id', 'total');
        $this->assertEquals('COUNT(id) total', $result);

        $result = $this->builder->aggregate('SUM', 'amount', 'sum_amount');
        $this->assertEquals('SUM(amount) sum_amount', $result);
    }

    public function testParseField(): void
    {
        // 测试普通字段数组
        $fields = ['id', 'name', 'email'];
        $result = $this->builder->parseField([$fields]);
        $this->assertEquals('id,name,email', $result);

        // 测试带别名的字段
        $fields = ['id', 'name' => 'user_name', 'email'];
        $result = $this->builder->parseField([$fields]);
        $this->assertEquals('id,name AS user_name,email', $result);

        // 测试表达式字段
        $expr = new Expression('COUNT(*)');
        $result = $this->builder->parseField([$expr, 'name']);
        $this->assertEquals('COUNT(*),name', $result);

        // 测试空字段
        $fields = [];
        $result = $this->builder->parseField($fields);
        $this->assertEquals('*', $result);
    }

    public function testParseTable(): void
    {
        // 单表
        $result = $this->builder->parseTable('users');
        $this->assertEquals('users', $result);

        // 单表带别名
        $result = $this->builder->parseTable('users', ['users' => 'u']);
        $this->assertEquals('users AS u', $result);

        // 多表
        $tables = ['users', 'posts'];
        $result = $this->builder->parseTable($tables);
        $this->assertEquals('users,posts', $result);

        // 多表带别名
        $tables = ['users' => 'u', 'posts' => 'p'];
        $result = $this->builder->parseTable($tables);
        $this->assertEquals('users AS u,posts AS p', $result);
    }

    public function testParseUpdateSet(): void
    {
        $data = [
            'name' => 'John',
            'email' => 'john@example.com',
        ];
        $incr = [
            ['visit_count', 1],
        ];

        $result = $this->builder->parseUpdateSet($data, $incr);

        $this->assertStringContainsString('name = ?', $result);
        $this->assertStringContainsString('email = ?', $result);
        $this->assertStringContainsString('visit_count = visit_count + ?', $result);

        $bindings = $this->builder->getBindings();
        $this->assertEquals(['John', 'john@example.com', 1], $bindings);
    }

    public function testParseJoin(): void
    {
        $joins = [
            ['posts', ['posts.user_id', '=', 'users.id'], 'LEFT'],
        ];
        $alias = ['users' => 'u'];

        $result = $this->builder->parseJoin($joins, $alias);

        $this->assertStringContainsString('LEFT JOIN posts ON posts.user_id = users.id', $result);
    }

    public function testParseWhere(): void
    {
        $where = [
            'AND' => [
                ['name', '=', 'John'],
                ['age', '>', 18],
            ],
            'OR' => [
                ['status', '=', 'active'],
            ],
        ];

        $result = $this->builder->parseWhere($where);

        $this->assertStringContainsString('WHERE name = ?', $result);
        $this->assertStringContainsString('AND age > ?', $result);
        $this->assertStringContainsString('OR status = ?', $result);
    }

    public function testParseGroup(): void
    {
        $groups = ['category', 'status'];
        $result = $this->builder->parseGroup($groups);

        $this->assertEquals(' GROUP BY category,status', $result);

        // 测试表达式
        $expr = new Expression('DATE(created_at)');
        $groups = [$expr];
        $result = $this->builder->parseGroup($groups);

        $this->assertEquals(' GROUP BY DATE(created_at)', $result);
    }

    public function testParseOrder(): void
    {
        $orders = [
            ['name' => 'ASC'],
            ['created_at' => 'DESC'],
        ];
        $result = $this->builder->parseOrder($orders);

        $this->assertEquals(' ORDER BY name ASC,created_at DESC', $result);

        // 测试表达式
        $expr = new Expression('RAND()');
        $orders = [$expr];
        $result = $this->builder->parseOrder($orders);

        $this->assertEquals(' ORDER BY RAND()', $result);
    }

    public function testParseHaving(): void
    {
        $having = [
            'AND' => [
                new Expression('COUNT(*) > 1'),
            ],
        ];
        $result = $this->builder->parseHaving($having);

        $this->assertEquals(' Having COUNT(*) > 1', $result);
    }

    public function testParseUnion(): void
    {
        $union = [
            'type' => 'UNION',
            'list' => [
                'SELECT * FROM users WHERE status = ?',
            ],
        ];
        $result = $this->builder->parseUnion($union);

        $this->assertEquals(' UNION ( SELECT * FROM users WHERE status = ? )', $result);
    }

    public function testParseDistinct(): void
    {
        $result = $this->builder->parseDistinct(true);
        $this->assertEquals(' DISTINCT', $result);

        $result = $this->builder->parseDistinct(false);
        $this->assertEquals('', $result);
    }

    public function testParseLock(): void
    {
        $result = $this->builder->parseLock('lockForUpdate');
        $this->assertEquals(' FOR UPDATE ', $result);

        $result = $this->builder->parseLock('sharedLock');
        $this->assertEquals(' LOCK IN SHARE MODE ', $result);

        $result = $this->builder->parseLock('');
        $this->assertEquals('', $result);
    }

    public function testParseForceIndex(): void
    {
        $result = $this->builder->parseForceIndex('idx_users_name');
        $this->assertEquals(' FORCE INDEX ( idx_users_name ) ', $result);

        $result = $this->builder->parseForceIndex(['idx_users_name', 'idx_users_email']);
        $this->assertEquals(' FORCE INDEX ( idx_users_name,idx_users_email ) ', $result);

        $result = $this->builder->parseForceIndex('');
        $this->assertEquals('', $result);
    }

    public function testParseComment(): void
    {
        $result = $this->builder->parseComment('This is a comment');
        $this->assertEquals(' /* This is a comment */', $result);

        $result = $this->builder->parseComment('safe */ injected /*');
        $this->assertEquals(' /* safe  injected  */', $result);

        $result = $this->builder->parseComment('');
        $this->assertEquals('', $result);
    }

    public function testParseLimit(): void
    {
        $result = $this->builder->parseLimit(10);
        $this->assertEquals(' LIMIT ?', $result);
        $this->assertEquals([10], $this->builder->getBindings());

        $this->builder->setBindings([]); // 重置绑定参数
        $result = $this->builder->parseLimit(10, 5);
        $this->assertEquals(' LIMIT ?,?', $result);
        $this->assertEquals([5, 10], $this->builder->getBindings());

        $this->builder->setBindings([]);
        $result = $this->builder->parseLimit(null, 5);
        $this->assertEquals(' LIMIT ?,18446744073709551615', $result);
        $this->assertEquals([5], $this->builder->getBindings());
    }

    public function testParseLimitRejectsNegativeValues(): void
    {
        $this->expectException(QueryException::class);

        $this->builder->parseLimit(-1);
    }

    public function testParseLimitZeroKeepsLimitSemantics(): void
    {
        $result = $this->builder->parseLimit(0);
        $this->assertEquals(' LIMIT ?', $result);
        $this->assertEquals([0], $this->builder->getBindings());

        $this->builder->setBindings([]);
        $result = $this->builder->parseLimit(0, 5);
        $this->assertEquals(' LIMIT ?,?', $result);
        $this->assertEquals([5, 0], $this->builder->getBindings());

        $this->builder->setBindings([]);
        $this->assertEquals('', $this->builder->parseLimit(null, 0));
    }

    public function testParseHavingKeepsCallOrder(): void
    {
        $result = $this->builder->parseHaving([
            ['logic' => 'AND', 'condition' => new Expression('a > ?', [1])],
            ['logic' => 'OR', 'condition' => new Expression('b > ?', [2])],
            ['logic' => 'AND', 'condition' => new Expression('c > ?', [3])],
        ]);

        $this->assertEquals(' Having a > ? OR b > ? AND c > ?', $result);
        $this->assertEquals([1, 2, 3], $this->builder->getBindings());
    }

    public function testParseHavingSupportsLegacyGroupedStructure(): void
    {
        $result = $this->builder->parseHaving([
            'AND' => ['COUNT(*) > 1'],
            'OR' => ['SUM(amount) > 10'],
        ]);

        $this->assertEquals(' Having COUNT(*) > 1 OR SUM(amount) > 10', $result);
    }

    public function testParseWhereItem(): void
    {
        // 测试字符串
        $result = $this->builder->parseWhereItem('id = 1');
        $this->assertEquals('id = 1', $result);

        // 测试表达式
        $expr = new Expression('raw_sql = 1');
        $result = $this->builder->parseWhereItem($expr);
        $this->assertEquals('raw_sql = 1', $result);

        // 测试数组
        $result = $this->builder->parseWhereItem(['name', '=', 'John']);
        $this->assertStringContainsString('name = ?', $result);
    }

    public function testParseWhereOp(): void
    {
        // 等于操作
        $result = $this->builder->parseWhereOp(['name', '=', 'John']);
        $this->assertEquals('name = ?', $result);

        // IN 操作（整数列表直接内联，不产生绑定）
        $this->builder->setBindings([]);
        $result = $this->builder->parseWhereOp(['id', 'IN', [1, 2, 3]]);
        $this->assertEquals('id IN (1,2,3)', $result);
        $this->assertEquals([], $this->builder->getBindings());

        // IN 操作（非整数列表使用占位符）
        $this->builder->setBindings([]);
        $result = $this->builder->parseWhereOp(['id', 'IN', ['a', 'b']]);
        $this->assertEquals('id IN (?,?)', $result);
        $this->assertEquals(['a', 'b'], $this->builder->getBindings());

        // BETWEEN 操作
        $result = $this->builder->parseWhereOp(['age', 'BETWEEN', [18, 65]]);
        $this->assertStringContainsString('age BETWEEN ? AND ?', $result);

        // LIKE 操作
        $result = $this->builder->parseWhereOp(['name', 'LIKE', '%John%']);
        $this->assertStringContainsString('name LIKE ?', $result);

        // NULL 操作
        $result = $this->builder->parseWhereOp(['deleted_at', '=', null]);
        $this->assertEquals('deleted_at IS NULL', $result);
    }

    public function testParseWhereOpWithTwoElementCondition(): void
    {
        $this->assertSame('deleted_at IS NULL', $this->builder->parseWhereOp(['deleted_at', 'null']));
        $this->assertSame('deleted_at IS NOT NULL', $this->builder->parseWhereOp(['deleted_at', 'not null']));
        $this->assertSame([], $this->builder->getBindings());
    }

    public function testParseWhereOpRejectsInvalidOperator(): void
    {
        $this->expectException(QueryException::class);

        $this->builder->parseWhereOp(['id', '= 1 OR 1=1 --', 1]);
    }

    public function testParseBetweenRequiresTwoValues(): void
    {
        $this->expectException(QueryException::class);

        $this->builder->parseWhereOp(['age', 'BETWEEN', [18]]);
    }

    public function testOptimize(): void
    {
        // 等于操作优化
        $result = $this->builder->optimize('=', null);
        $this->assertEquals(['NULL', null], $result);

        // IN 操作优化
        $result = $this->builder->optimize('=', [1, 2, 3]);
        $this->assertEquals(['IN', [1, 2, 3]], $result);

        // 单个值的 IN 操作优化
        $result = $this->builder->optimize('IN', [1]);
        $this->assertEquals(['=', 1], $result);
    }

    public function testValueToArray(): void
    {
        $result = $this->builder->valueToArray('a,b,c');
        $this->assertEquals(['a', 'b', 'c'], $result);

        $result = $this->builder->valueToArray(['a', 'b', 'c']);
        $this->assertEquals(['a', 'b', 'c'], $result);

        $result = $this->builder->valueToArray('');
        $this->assertEquals([], $result);
    }

    public function testParseExpression(): void
    {
        $expr = new Expression('COUNT(*)', [1, 2]);
        $result = $this->builder->parseExpression($expr);

        $this->assertEquals('COUNT(*)', $result);
        $this->assertEquals([1, 2], $this->builder->getBindings());
    }

    public function testBuildAlias(): void
    {
        $result = $this->builder->buildAlias('name', 'user_name');
        $this->assertEquals('name AS user_name', $result);

        $result = $this->builder->buildAlias('name', '');
        $this->assertEquals('name', $result);
    }

    public function testBuildMethods(): void
    {
        // 测试 buildWhere
        $result = $this->builder->buildWhere('id = ?');
        $this->assertEquals(' WHERE id = ?', $result);

        // 测试 buildWhereLogic
        $result = $this->builder->buildWhereLogic('name = ?', 'AND');
        $this->assertEquals(' AND name = ?', $result);

        // 测试 buildHaving
        $result = $this->builder->buildHaving('COUNT(*) > 1');
        $this->assertEquals(' Having COUNT(*) > 1', $result);

        // 测试 buildHavingLogic
        $result = $this->builder->buildHavingLogic('COUNT(*) > 1', 'AND');
        $this->assertEquals(' AND COUNT(*) > 1', $result);

        // 测试 buildJoin
        $result = $this->builder->buildJoin('posts', 'posts.user_id = users.id', 'LEFT');
        $this->assertEquals(' LEFT JOIN posts ON posts.user_id = users.id', $result);

        // 测试 buildGroup
        $result = $this->builder->buildGroup('category');
        $this->assertEquals(' GROUP BY category', $result);

        // 测试 buildOrder
        $result = $this->builder->buildOrder('name ASC');
        $this->assertEquals(' ORDER BY name ASC', $result);

        // 测试 buildLimit
        $result = $this->builder->buildLimit('?', '?');
        $this->assertEquals(' LIMIT ?,?', $result);

        // 测试 buildWhereNull
        $result = $this->builder->buildWhereNull('deleted_at');
        $this->assertEquals('deleted_at IS NULL', $result);

        // 测试 buildWhereNotNull
        $result = $this->builder->buildWhereNotNull('created_at');
        $this->assertEquals('created_at IS NOT NULL', $result);

        // 测试 buildWhereIn
        $result = $this->builder->buildWhereIn('id', '?,?,?');
        $this->assertEquals('id IN (?,?,?)', $result);

        // 测试 buildWhereBetween
        $result = $this->builder->buildWhereBetween('age', ['?', '?']);
        $this->assertEquals('age BETWEEN ? AND ?', $result);

        // 测试 buildWhereLike
        $result = $this->builder->buildWhereLike('name', '?');
        $this->assertEquals('name LIKE ?', $result);

        // 测试 buildWhereExists
        $result = $this->builder->buildWhereExists('SELECT 1 FROM posts WHERE user_id = users.id');
        $this->assertEquals('EXISTS ( SELECT 1 FROM posts WHERE user_id = users.id )', $result);

        // 测试 buildWhereColumn
        $result = $this->builder->buildWhereColumn('users.id', '=', 'posts.user_id');
        $this->assertEquals('(users.id = posts.user_id)', $result);
    }

    public function testBind(): void
    {
        $this->builder->bind(1);
        $this->builder->bind([2, 3]);

        $bindings = $this->builder->getBindings();
        $this->assertEquals([1, 2, 3], $bindings);
    }

    public function testInsertRejectsEmptyData(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Insert data cannot be empty');

        $this->builder->insert(['table' => 'users']);
    }

    public function testInsertRejectsEmptyDataArray(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Insert data cannot be empty');

        $this->builder->insert(['table' => 'users', 'data' => []]);
    }

    public function testInsertAllRejectsEmptyData(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Insert data cannot be empty');

        $this->builder->insertAll(['table' => 'users', 'data' => []]);
    }

    public function testSelectWithoutField(): void
    {
        $sqlPrepare = $this->builder->select(['table' => 'users']);

        $this->assertStringContainsString('SELECT * FROM users', $sqlPrepare->getSql());
    }

    public function testParseWhereOrderedStructure(): void
    {
        $result = $this->builder->parseWhere([
            ['logic' => 'AND', 'condition' => ['name', '=', 'John']],
            ['logic' => 'OR', 'condition' => ['status', '=', 'active']],
        ]);

        $this->assertEquals(' WHERE name = ? OR status = ?', $result);
        $this->assertEquals(['John', 'active'], $this->builder->getBindings());
    }

    public function testParseWhereOrderedStructureDefaultsToAnd(): void
    {
        $result = $this->builder->parseWhere([
            ['condition' => ['name', '=', 'John']],
            ['condition' => ['age', '>', 18]],
        ]);

        $this->assertEquals(' WHERE name = ? AND age > ?', $result);
    }

    public function testParseWhereListStructure(): void
    {
        $result = $this->builder->parseWhere([
            ['name', '=', 'John'],
            ['age', '>', 18],
        ]);

        $this->assertEquals(' WHERE name = ? AND age > ?', $result);
    }

    public function testParseWhereWithoutFirstLogic(): void
    {
        $result = $this->builder->parseWhere([
            'AND' => [
                ['name', '=', 'John'],
                ['age', '>', 18],
            ],
        ], false);

        $this->assertEquals('name = ? AND age > ?', $result);
    }

    public function testParseWhereUppercasesLogicKey(): void
    {
        $result = $this->builder->parseWhere([
            'and' => [['name', '=', 'John']],
            'or' => [['status', '=', 'active']],
        ]);

        $this->assertEquals(' WHERE name = ? OR status = ?', $result);
    }

    public function testParseWhereSkipsEmptyCondition(): void
    {
        $query = new StubQuery(['where' => []]);

        $result = $this->builder->parseWhere([
            'AND' => [
                fn () => $query,
                ['name', '=', 'John'],
            ],
        ]);

        $this->assertEquals(' WHERE name = ?', $result);
    }

    public function testParseWhereEmpty(): void
    {
        $this->assertEquals('', $this->builder->parseWhere([]));
    }

    public function testParseOrderStringItems(): void
    {
        $this->assertEquals(' ORDER BY name DESC,id', $this->builder->parseOrder(['name DESC', 'id']));
        $this->assertEquals(' ORDER BY a ASC,b DESC', $this->builder->parseOrder(['a ASC, b DESC']));
    }

    public function testParseOrderArrayWithMultipleFields(): void
    {
        $this->assertEquals(' ORDER BY a,b DESC', $this->builder->parseOrder([['a,b' => 'DESC']]));
    }

    public function testParseOrderStringRejectsInvalidDirection(): void
    {
        $this->expectException(QueryException::class);

        $this->builder->parseOrder(['id DROP']);
    }

    public function testParseOrderEmpty(): void
    {
        $this->assertEquals('', $this->builder->parseOrder([]));
    }

    public function testParseGroupEmpty(): void
    {
        $this->assertEquals('', $this->builder->parseGroup([]));
    }

    public function testParseWhereInInlinesIntegerList(): void
    {
        $this->assertEquals('id IN (1,2,3)', $this->builder->parseWhereOp(['id', 'IN', [1, 2, 3]]));
        $this->assertEquals([], $this->builder->getBindings());

        $this->assertEquals('id NOT IN (1,2)', $this->builder->parseWhereOp(['id', 'NOT IN', [1, 2]]));
        $this->assertEquals([], $this->builder->getBindings());
    }

    public function testParseWhereInBindsNonIntegerList(): void
    {
        $this->assertEquals('id IN (?,?)', $this->builder->parseWhereOp(['id', 'IN', ['a', 'b']]));
        $this->assertEquals(['a', 'b'], $this->builder->getBindings());

        $this->builder->setBindings([]);
        $this->assertEquals('id IN (?,?)', $this->builder->parseWhereOp(['id', 'IN', '1,2']));
        $this->assertEquals(['1', '2'], $this->builder->getBindings());
    }

    public function testParseWhereInWithEmptyValue(): void
    {
        $this->assertEquals('1 = 0', $this->builder->parseWhereOp(['id', 'IN', []]));
        $this->assertEquals('1 = 1', $this->builder->parseWhereOp(['id', 'NOT IN', []]));
        $this->assertEquals([], $this->builder->getBindings());
    }

    public function testParseWhereInWithSingleValue(): void
    {
        $this->assertEquals('id = ?', $this->builder->parseWhereOp(['id', 'IN', [5]]));
        $this->assertEquals([5], $this->builder->getBindings());

        $this->builder->setBindings([]);
        $this->assertEquals('id <> ?', $this->builder->parseWhereOp(['id', 'NOT IN', [5]]));
        $this->assertEquals([5], $this->builder->getBindings());
    }

    public function testParseWhereInWithSingleNullValue(): void
    {
        $this->assertEquals('id IS NULL', $this->builder->parseWhereOp(['id', 'IN', [null]]));
        $this->assertEquals('id IS NOT NULL', $this->builder->parseWhereOp(['id', 'NOT IN', [null]]));
        $this->assertEquals([], $this->builder->getBindings());
    }

    public function testOptimizeInWithSingleNullValue(): void
    {
        $this->assertEquals(['NULL', null], $this->builder->optimize('IN', [null]));
        $this->assertEquals(['NOT NULL', null], $this->builder->optimize('NOT IN', [null]));
    }

    public function testOptimizeInKeepsFalsyValue(): void
    {
        $this->assertEquals(['=', 0], $this->builder->optimize('IN', [0]));
        $this->assertEquals(['<>', 0], $this->builder->optimize('NOT IN', [0]));
        $this->assertEquals(['=', ''], $this->builder->optimize('IN', ['']));
    }

    public function testParseWhereBetweenWithStringValue(): void
    {
        $this->assertEquals('age BETWEEN ? AND ?', $this->builder->parseWhereOp(['age', 'BETWEEN', '18,65']));
        $this->assertEquals(['18', '65'], $this->builder->getBindings());
    }

    public function testParseWhereBetweenRejectsSingleStringValue(): void
    {
        $this->expectException(QueryException::class);

        $this->builder->parseWhereOp(['age', 'BETWEEN', '18']);
    }

    public function testParseUnionWithClosure(): void
    {
        $query = new StubQuery([], new SqlPrepare(
            'SELECT id FROM users WHERE status = ?',
            ['active']
        ));

        $result = $this->builder->parseUnion([
            'type' => 'UNION',
            'list' => [fn () => $query],
        ]);

        $this->assertEquals(' UNION SELECT id FROM users WHERE status = ?', $result);
        $this->assertEquals(['active'], $this->builder->getBindings());
    }

    public function testParseClosureMergesBindings(): void
    {
        $query = new StubQuery([], new SqlPrepare(
            'SELECT id FROM users WHERE status = ?',
            ['active']
        ));

        $result = $this->builder->parseWhereOp(['id', '=', fn () => $query]);

        $this->assertEquals('id = ( SELECT id FROM users WHERE status = ? )', $result);
        $this->assertEquals(['active'], $this->builder->getBindings());
    }

    public function testParseWhereInWithClosure(): void
    {
        $query = new StubQuery([], new SqlPrepare(
            'SELECT id FROM users WHERE status = ?',
            ['active']
        ));

        $result = $this->builder->parseWhereOp(['id', 'IN', fn () => $query]);

        $this->assertEquals('id IN (SELECT id FROM users WHERE status = ?)', $result);
        $this->assertEquals(['active'], $this->builder->getBindings());
    }

    public function testParseWhereExistsWithClosure(): void
    {
        $query = new StubQuery([], new SqlPrepare(
            'SELECT 1 FROM posts WHERE user_id = users.id',
            []
        ));

        $result = $this->builder->parseWhereOp(['EXISTS', fn () => $query]);

        $this->assertEquals('EXISTS ( SELECT 1 FROM posts WHERE user_id = users.id )', $result);
    }

    public function testParseWhereExistsWithLegacyFieldStillGeneratesValidSql(): void
    {
        $result = $this->builder->parseWhereOp(['id', 'EXISTS', 'SELECT 1 FROM posts']);

        $this->assertEquals('EXISTS ( SELECT 1 FROM posts )', $result);
    }

    public function testParseWhereExistsRejectsEmptyValue(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Exists value must be a non-empty SQL string or query closure');

        $this->builder->parseWhereOp(['EXISTS', '']);
    }

    public function testParseWhereItemWithClosure(): void
    {
        $query = new StubQuery([
            'where' => ['AND' => [['name', '=', 'John']]],
        ]);

        $result = $this->builder->parseWhereItem(fn () => $query);

        $this->assertEquals('( name = ? )', $result);
        $this->assertEquals(['John'], $this->builder->getBindings());
    }

    public function testParseJoinWithClosureOn(): void
    {
        $query = new StubQuery([
            'where' => ['AND' => [['posts.user_id', 'COLUMN', ['=', 'users.id']]]],
        ]);

        $result = $this->builder->parseJoin([
            ['posts', fn () => $query, 'LEFT'],
        ]);

        $this->assertEquals(' LEFT JOIN posts ON (posts.user_id = users.id)', $result);
    }

    public function testParseJoinWithTwoElementOn(): void
    {
        $result = $this->builder->parseJoin([
            ['posts', ['posts.user_id', 'users.id'], 'INNER'],
        ]);

        $this->assertEquals(' INNER JOIN posts ON posts.user_id = users.id', $result);
    }

    public function testParseJoinWithExpressionOn(): void
    {
        $result = $this->builder->parseJoin([
            ['posts', new Expression('posts.user_id = users.id AND posts.deleted = ?', [0]), 'LEFT'],
        ]);

        $this->assertEquals(' LEFT JOIN posts ON posts.user_id = users.id AND posts.deleted = ?', $result);
        $this->assertEquals([0], $this->builder->getBindings());
    }

    public function testAggregateRejectsUnsupportedType(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Unsupported aggregate type');

        $this->builder->aggregate('FOO', 'id', 'total');
    }

    public function testCreateSqlPrepareResetsBindings(): void
    {
        $this->builder->bind('a');
        $sqlPrepare = $this->builder->createSqlPrepare('SELECT 1');

        $this->assertEquals(['a'], $sqlPrepare->getBindings());
        $this->assertEquals([], $this->builder->getBindings());
    }
}
