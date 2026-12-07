<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Builder;

use Larmias\Database\Entity\Expression;
use Larmias\Database\Exceptions\QueryException;
use PHPUnit\Framework\TestCase;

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
                'email' => 'john@example.com'
            ],
            'comment' => 'Insert test'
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
                    'email' => 'john@example.com'
                ],
                [
                    'name' => 'Jane Smith',
                    'email' => 'jane@example.com'
                ]
            ],
            'comment' => 'Batch insert test'
        ];

        $sqlPrepare = $this->builder->insertAll($options);
        $sql = $sqlPrepare->getSql();

        $this->assertStringContainsString('INSERT INTO users(name,email)', $sql);
        $this->assertStringContainsString('(?,?)', $sql);
        $this->assertStringContainsString('/* Batch insert test */', $sql);
        $this->assertEquals(['John Doe', 'john@example.com', 'Jane Smith', 'jane@example.com'], $sqlPrepare->getBindings());
    }

    public function testUpdate(): void
    {
        $options = [
            'table' => 'users',
            'data' => [
                'name' => 'Updated Name',
                'email' => 'updated@example.com'
            ],
            'where' => [
                'AND' => [
                    ['id', '=', 1]
                ]
            ]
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
                'name' => 'Updated Name'
            ],
            'incr' => [
                ['visit_count', 1]
            ],
            'where' => [
                'AND' => [
                    ['id', '=', 1]
                ]
            ]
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
                'name' => 'Updated Name'
            ]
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
                    ['id', '=', 1]
                ]
            ]
        ]);
    }

    public function testDelete(): void
    {
        $options = [
            'table' => 'users',
            'where' => [
                'AND' => [
                    ['id', '=', 1]
                ]
            ]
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
            'table' => 'users'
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
                    ['status', '=', 'active']
                ]
            ],
            'order' => [['created_at' => 'DESC']],
            'limit' => 10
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
            'distinct' => true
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
            'email' => 'john@example.com'
        ];
        $incr = [
            ['visit_count', 1]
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
            ['posts', ['posts.user_id', '=', 'users.id'], 'LEFT']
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
                ['age', '>', 18]
            ],
            'OR' => [
                ['status', '=', 'active']
            ]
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
            ['created_at' => 'DESC']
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
                new Expression('COUNT(*) > 1')
            ]
        ];
        $result = $this->builder->parseHaving($having);

        $this->assertEquals(' Having COUNT(*) > 1', $result);
    }

    public function testParseUnion(): void
    {
        $union = [
            'type' => 'UNION',
            'list' => [
                'SELECT * FROM users WHERE status = ?'
            ]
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
    }

    public function testParseLimitRejectsNegativeValues(): void
    {
        $this->expectException(QueryException::class);

        $this->builder->parseLimit(-1);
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

        // IN 操作
        $result = $this->builder->parseWhereOp(['id', 'IN', [1, 2, 3]]);
        $this->assertStringContainsString('id IN (?,?,?)', $result);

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
        $result = $this->builder->buildWhereExists('id', 'SELECT 1 FROM posts WHERE user_id = users.id');
        $this->assertEquals('id EXISTS ( SELECT 1 FROM posts WHERE user_id = users.id )', $result);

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
}
