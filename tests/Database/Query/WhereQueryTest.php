<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Query;

use Closure;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Contracts\ExpressionInterface;
use Larmias\Database\Entity\Expression;
use LarmiasTest\Database\Builder\TestBuilder;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class WhereQueryTest extends TestCase
{
    private TestBaseQuery $whereQuery;

    private ConnectionInterface $connection;

    protected function setUp(): void
    {
        $this->connection = Mockery::mock(ConnectionInterface::class);
        $this->whereQuery = new TestBaseQuery();
        $this->whereQuery->setConnection($this->connection);
        $this->whereQuery->setBuilder(new TestBuilder());
    }

    public function testWhereBasic(): void
    {
        $result = $this->whereQuery->where('name', '=', 'John');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['name', '=', 'John']], $this->conditions());
        $this->assertEquals(['AND'], $this->logics());
    }

    public function testWhereWithArray(): void
    {
        $result = $this->whereQuery->where(['name' => 'John', 'age' => 25]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['name', '=', 'John'], ['age', '=', 25]], $this->conditions());
    }

    public function testWhereWithArrayCondition(): void
    {
        $result = $this->whereQuery->where([['name', '=', 'John'], ['age', '>', 18]]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['name', '=', 'John'], ['age', '>', 18]], $this->conditions());
    }

    public function testWhereWithArrayStringKeyOp(): void
    {
        $this->whereQuery->where(['id' => ['>', 10]]);

        $this->assertEquals([['id', '>', 10]], $this->conditions());
    }

    public function testWhereWithArrayStringKeyScalar(): void
    {
        $this->whereQuery->where(['id' => 10]);

        $this->assertEquals([['id', '=', 10]], $this->conditions());
    }

    public function testWhereWithClosure(): void
    {
        $closure = function () {
            return 'closure_result';
        };
        $result = $this->whereQuery->where($closure);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $conditions = $this->conditions();
        $this->assertInstanceOf(Closure::class, $conditions[0]);
    }

    public function testWhereWithExpression(): void
    {
        $expression = $this->createMock(ExpressionInterface::class);
        $result = $this->whereQuery->where($expression);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([$expression], $this->conditions());
    }

    public function testWhereWithEmptyField(): void
    {
        $result = $this->whereQuery->where('');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEmpty($this->whereQuery->getOptions()['where']);
    }

    public function testWhereWithLogic(): void
    {
        $result = $this->whereQuery->where('status', '=', 'active', 'OR');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['status', '=', 'active']], $this->conditions('OR'));
    }

    public function testOrWhere(): void
    {
        $result = $this->whereQuery->orWhere('name', '=', 'Jane');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['name', '=', 'Jane']], $this->conditions('OR'));
    }

    public function testWhereRaw(): void
    {
        $result = $this->whereQuery->whereRaw('id > 10 AND status = ?', [1]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $expression = $this->conditions()[0];
        $this->assertInstanceOf(Expression::class, $expression);
        $this->assertEquals('id > 10 AND status = ?', $expression->getValue());
        $this->assertEquals([1], $expression->getBindings());
    }

    public function testWhereNull(): void
    {
        $result = $this->whereQuery->whereNull('deleted_at');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['deleted_at', 'NULL', null]], $this->conditions());
    }

    public function testWhereNullWithOr(): void
    {
        $result = $this->whereQuery->whereNull('deleted_at', 'OR');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['deleted_at', 'NULL', null]], $this->conditions('OR'));
    }

    public function testWhereNotNull(): void
    {
        $result = $this->whereQuery->whereNotNull('created_at');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['created_at', 'NOT NULL', null]], $this->conditions());
    }

    public function testWhereIn(): void
    {
        $result = $this->whereQuery->whereIn('id', [1, 2, 3]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['id', 'IN', [1, 2, 3]]], $this->conditions());
    }

    public function testWhereNotIn(): void
    {
        $result = $this->whereQuery->whereNotIn('status', ['inactive', 'pending']);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['status', 'NOT IN', ['inactive', 'pending']]], $this->conditions());
    }

    public function testWhereBetween(): void
    {
        $result = $this->whereQuery->whereBetween('age', [18, 65]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['age', 'BETWEEN', [18, 65]]], $this->conditions());
    }

    public function testWhereNotBetween(): void
    {
        $result = $this->whereQuery->whereNotBetween('price', [100, 500]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['price', 'NOT BETWEEN', [100, 500]]], $this->conditions());
    }

    public function testWhereLike(): void
    {
        $result = $this->whereQuery->whereLike('name', '%John%');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['name', 'LIKE', '%John%']], $this->conditions());
    }

    public function testWhereNotLike(): void
    {
        $result = $this->whereQuery->whereNotLike('description', '%spam%');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['description', 'NOT LIKE', '%spam%']], $this->conditions());
    }

    public function testWhereExists(): void
    {
        $result = $this->whereQuery->whereExists('SELECT 1 FROM orders WHERE orders.user_id = users.id');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['EXISTS', 'SELECT 1 FROM orders WHERE orders.user_id = users.id']], $this->conditions());
    }

    public function testWhereNotExists(): void
    {
        $result = $this->whereQuery->whereNotExists('SELECT 1 FROM orders WHERE orders.user_id = users.id');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['NOT EXISTS', 'SELECT 1 FROM orders WHERE orders.user_id = users.id']], $this->conditions());
    }

    public function testWhereExistsWithClosureAndLogic(): void
    {
        $this->whereQuery->whereExists(function ($query) {
            $query->table('orders')->where('status', 'paid');
        }, 'OR');

        $condition = $this->conditions('OR')[0];
        $this->assertSame('EXISTS', $condition[0]);
        $this->assertInstanceOf(Closure::class, $condition[1]);
    }

    public function testWhereExistsRejectsEmptyString(): void
    {
        $this->expectException(\Larmias\Database\Exceptions\QueryException::class);

        $this->whereQuery->whereExists('   ');
    }

    public function testWhereExistsRejectsInvalidSubquery(): void
    {
        $this->expectException(\Larmias\Database\Exceptions\QueryException::class);

        $this->whereQuery->whereExists(123);
    }

    public function testWhereExistsRejectsInvalidLogic(): void
    {
        $this->expectException(\Larmias\Database\Exceptions\QueryException::class);

        $this->whereQuery->whereExists('SELECT 1', 'XOR');
    }

    public function testWhereColumn(): void
    {
        $result = $this->whereQuery->whereColumn('users.id', '=', 'posts.user_id');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['users.id', 'COLUMN', ['=', 'posts.user_id']]], $this->conditions());
    }

    public function testWhereColumnWithShorthand(): void
    {
        $result = $this->whereQuery->whereColumn('users.id', 'posts.user_id');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['users.id', 'COLUMN', ['=', 'posts.user_id']]], $this->conditions());
    }

    public function testWhereColumnWithLogic(): void
    {
        $this->whereQuery->whereColumn('users.id', '=', 'posts.user_id', 'OR');

        $this->assertEquals([['users.id', 'COLUMN', ['=', 'posts.user_id']]], $this->conditions('OR'));
    }

    public function testWhereClosure(): void
    {
        $closure = function () {
            return 'closure_condition';
        };
        $result = $this->whereQuery->whereClosure($closure);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertInstanceOf(Closure::class, $this->conditions()[0]);
    }

    public function testWhenWithTrueCondition(): void
    {
        $result = $this->whereQuery->when(true, function ($query, $condition) {
            $query->where('status', '=', 'active');
        });
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['status', '=', 'active']], $this->conditions());
    }

    public function testWhenWithFalseCondition(): void
    {
        $result = $this->whereQuery->when(false, function ($query) {
            $query->where('status', '=', 'active');
        }, function ($query) {
            $query->where('status', '=', 'inactive');
        });
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['status', '=', 'inactive']], $this->conditions());
    }

    public function testWhenFalseWithoutOtherwise(): void
    {
        $this->whereQuery->when(false, function ($query) {
            $query->where('status', '=', 'active');
        });

        $this->assertEmpty($this->whereQuery->getOptions()['where']);
    }

    public function testWhenWithConditionCallback(): void
    {
        $result = $this->whereQuery->when(function ($query) {
            return true;
        }, function ($query) {
            $query->where('status', '=', 'active');
        });
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['status', '=', 'active']], $this->conditions());
    }

    public function testWhenWithSimpleQuery(): void
    {
        $result = $this->whereQuery->when(true, ['status' => 'active']);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['status', '=', 'active']], $this->conditions());
    }

    public function testParseWhereArray(): void
    {
        $where = ['name' => 'John', 'age' => 25];
        $result = $this->invokeMethod($this->whereQuery, 'parseWhereArray', [$where]);
        $this->assertEquals([['name', '=', 'John'], ['age', '=', 25]], $result);
    }

    public function testParseWhereArrayWithCondition(): void
    {
        $where = [['name', '=', 'John'], ['age', '>', 18]];
        $result = $this->invokeMethod($this->whereQuery, 'parseWhereArray', [$where]);
        $this->assertEquals([['name', '=', 'John'], ['age', '>', 18]], $result);
    }

    public function testParseWhereArrayWithStringKeyOp(): void
    {
        $where = ['id' => ['>', 10]];
        $result = $this->invokeMethod($this->whereQuery, 'parseWhereArray', [$where]);
        $this->assertEquals([['id', '>', 10]], $result);
    }

    public function testParseWhereOp(): void
    {
        $result = $this->invokeMethod($this->whereQuery, 'parseWhereOp', ['name', '=', 'John']);
        $this->assertEquals(['name', '=', 'John'], $result);
    }

    public function testParseWhereOpWithSingleValue(): void
    {
        $result = $this->invokeMethod($this->whereQuery, 'parseWhereOp', ['raw_condition']);
        $this->assertEquals('raw_condition', $result);
    }

    public function testParseWhereOpWithNullValueKeepsExplicitNull(): void
    {
        $result = $this->invokeMethod($this->whereQuery, 'parseWhereOp', ['deleted_at', null, null]);
        $this->assertEquals(['deleted_at', '=', null], $result);
    }

    public function testWhereExplicitNullSemantics(): void
    {
        $this->whereQuery->where('deleted', null);
        $this->whereQuery->where('deleted', '=', null);
        $this->whereQuery->where('deleted', '!=', null);
        $this->whereQuery->where('deleted', '<>', null);
        $this->whereQuery->where(['archived_at' => null]);

        $this->assertEquals([
            ['deleted', '=', null],
            ['deleted', '=', null],
            ['deleted', '!=', null],
            ['deleted', '<>', null],
            ['archived_at', '=', null],
        ], $this->conditions());
    }

    public function testWhereShorthandAndRawCondition(): void
    {
        $this->whereQuery->where('id = 1');
        $this->whereQuery->where('status', 1);
        $this->whereQuery->where('name', 'like', '%a%');

        $this->assertEquals([
            'id = 1',
            ['status', '=', 1],
            ['name', 'like', '%a%'],
        ], $this->conditions());
    }

    public function testOrWhereExplicitNullSemantics(): void
    {
        $this->whereQuery->orWhere('deleted', null);
        $this->whereQuery->orWhere('deleted', '=', null);

        $this->assertEquals([
            ['deleted', '=', null],
            ['deleted', '=', null],
        ], $this->conditions('OR'));
    }

    public function testParseWhereOpWithClosureValue(): void
    {
        $closure = function () {
            return 'parsed_closure';
        };
        $result = $this->invokeMethod($this->whereQuery, 'parseWhereOp', ['field', '=', $closure]);
        $this->assertEquals('field', $result[0]);
        $this->assertEquals('=', $result[1]);
        $this->assertInstanceOf(Closure::class, $result[2]);
    }

    public function testMultipleConditionsKeepOrder(): void
    {
        $this->whereQuery
            ->where('name', '=', 'John')
            ->orWhere('age', '>', 18)
            ->where('status', '=', 'active');

        $this->assertEquals([['name', '=', 'John'], ['age', '>', 18], ['status', '=', 'active']], $this->conditions());
        $this->assertEquals(['AND', 'OR', 'AND'], $this->logics());
    }

    public function testMultipleOrWhere(): void
    {
        $this->whereQuery
            ->where('a', '=', 1)
            ->orWhere('b', '=', 2)
            ->orWhere('c', '=', 3);

        $this->assertEquals(['AND', 'OR', 'OR'], $this->logics());
        $this->assertCount(2, $this->conditions('OR'));
    }

    /**
     * 取 where 条件（按加入顺序）.
     * @param null|string $logic 过滤指定逻辑
     */
    private function conditions(?string $logic = null): array
    {
        $entries = $this->whereQuery->getOptions()['where'];

        if ($logic !== null) {
            $entries = array_filter($entries, fn (array $entry) => $entry['logic'] === $logic);
        }

        return array_values(array_map(fn (array $entry) => $entry['condition'], $entries));
    }

    private function logics(): array
    {
        return array_column($this->whereQuery->getOptions()['where'], 'logic');
    }

    private function invokeMethod($object, string $methodName, array $parameters = []): mixed
    {
        $reflection = new ReflectionClass($object);
        $method = $reflection->getMethod($methodName);
        $method->setAccessible(true);
        return $method->invokeArgs($object, $parameters);
    }
}
