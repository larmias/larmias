<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Query;

use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Contracts\ExpressionInterface;
use Larmias\Database\Entity\Expression;
use LarmiasTest\Database\Builder\TestBuilder;
use Mockery;
use PHPUnit\Framework\TestCase;

class WhereQueryTest extends TestCase
{
    private TestBaseQuery $whereQuery;


    protected function setUp(): void
    {
        $this->connection = Mockery::mock(ConnectionInterface::class);
        $this->whereQuery = new TestBaseQuery();
        $this->whereQuery->setBuilder(new TestBuilder());
    }

    public function testWhereBasic(): void
    {
        $result = $this->whereQuery->where('name', '=', 'John');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['name', '=', 'John']], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhereWithArray(): void
    {
        $result = $this->whereQuery->where(['name' => 'John', 'age' => 25]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $result = $this->whereQuery->getOptions()['where']['AND'];
        $this->assertEquals([['name', '=', 'John'], ['age', '=', 25]], $result);
    }

    public function testWhereWithArrayCondition(): void
    {
        $result = $this->whereQuery->where([['name', '=', 'John'], ['age', '>', 18]]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['name', '=', 'John'], ['age', '>', 18]], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhereWithClosure(): void
    {
        $closure = function () {
            return 'closure_result';
        };
        $result = $this->whereQuery->where($closure);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $result = $this->whereQuery->getOptions()['where']['AND'];
        $this->assertInstanceOf(\Closure::class, $result[0]);
    }

    public function testWhereWithExpression(): void
    {
        $expression = $this->createMock(ExpressionInterface::class);
        $result = $this->whereQuery->where($expression);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([$expression], $this->whereQuery->getOptions()['where']['AND']);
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
        $this->assertEquals([['status', '=', 'active']], $this->whereQuery->getOptions()['where']['OR']);
    }

    public function testOrWhere(): void
    {
        $result = $this->whereQuery->orWhere('name', '=', 'Jane');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['name', '=', 'Jane']], $this->whereQuery->getOptions()['where']['OR']);
    }

    public function testWhereRaw(): void
    {
        $result = $this->whereQuery->whereRaw('id > 10 AND status = ?', [1]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $expression = $this->whereQuery->getOptions()['where']['AND'][0];
        $this->assertInstanceOf(Expression::class, $expression);
        $this->assertEquals('id > 10 AND status = ?', $expression->getValue());
        $this->assertEquals([1], $expression->getBindings());
    }

    public function testWhereNull(): void
    {
        $result = $this->whereQuery->whereNull('deleted_at');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $result = $this->whereQuery->getOptions()['where']['AND'];
        $this->assertEquals([['deleted_at', 'NULL', null]], $result);
    }

    public function testWhereNullWithOr(): void
    {
        $result = $this->whereQuery->whereNull('deleted_at', 'OR');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['deleted_at', 'NULL', null]], $this->whereQuery->getOptions()['where']['OR']);
    }

    public function testWhereNotNull(): void
    {
        $result = $this->whereQuery->whereNotNull('created_at');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['created_at', 'NOT NULL', null]], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhereIn(): void
    {
        $result = $this->whereQuery->whereIn('id', [1, 2, 3]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['id', 'IN', [1, 2, 3]]], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhereNotIn(): void
    {
        $result = $this->whereQuery->whereNotIn('status', ['inactive', 'pending']);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['status', 'NOT IN', ['inactive', 'pending']]], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhereBetween(): void
    {
        $result = $this->whereQuery->whereBetween('age', [18, 65]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['age', 'BETWEEN', [18, 65]]], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhereNotBetween(): void
    {
        $result = $this->whereQuery->whereNotBetween('price', [100, 500]);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['price', 'NOT BETWEEN', [100, 500]]], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhereLike(): void
    {
        $result = $this->whereQuery->whereLike('name', '%John%');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['name', 'LIKE', '%John%']], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhereNotLike(): void
    {
        $result = $this->whereQuery->whereNotLike('description', '%spam%');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['description', 'NOT LIKE', '%spam%']], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhereExists(): void
    {
        $result = $this->whereQuery->whereExists('id', 'SELECT 1 FROM orders WHERE orders.user_id = users.id');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['id', 'EXISTS', 'SELECT 1 FROM orders WHERE orders.user_id = users.id']], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhereNotExists(): void
    {
        $result = $this->whereQuery->whereNotExists('id', 'SELECT 1 FROM orders WHERE orders.user_id = users.id');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['id', 'NOT EXISTS', 'SELECT 1 FROM orders WHERE orders.user_id = users.id']], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhereColumn(): void
    {
        $result = $this->whereQuery->whereColumn('users.id', '=', 'posts.user_id');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['users.id', 'COLUMN', ['=', 'posts.user_id']]], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhereColumnWithShorthand(): void
    {
        $result = $this->whereQuery->whereColumn('users.id', 'posts.user_id');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['users.id', 'COLUMN', ['=', 'posts.user_id']]], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhereClosure(): void
    {
        $closure = function () {
            return 'closure_condition';
        };
        $result = $this->whereQuery->whereClosure($closure);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertInstanceOf(\Closure::class, $this->whereQuery->getOptions()['where']['AND'][0]);
    }

    public function testWhenWithTrueCondition(): void
    {
        $result = $this->whereQuery->when(true, function ($query, $condition) {
            $query->where('status', '=', 'active');
        });
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['status', '=', 'active']], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhenWithFalseCondition(): void
    {
        $result = $this->whereQuery->when(false, function ($query) {
            $query->where('status', '=', 'active');
        }, function ($query) {
            $query->where('status', '=', 'inactive');
        });
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['status', '=', 'inactive']], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhenWithConditionCallback(): void
    {
        $result = $this->whereQuery->when(function ($query) {
            return true;
        }, function ($query) {
            $query->where('status', '=', 'active');
        });
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['status', '=', 'active']], $this->whereQuery->getOptions()['where']['AND']);
    }

    public function testWhenWithSimpleQuery(): void
    {
        $result = $this->whereQuery->when(true, ['status' => 'active']);
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['status', '=', 'active']], $this->whereQuery->getOptions()['where']['AND']);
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

    public function testParseWhereOpWithClosureValue(): void
    {
        $closure = function () {
            return 'parsed_closure';
        };
        $result = $this->invokeMethod($this->whereQuery, 'parseWhereOp', ['field', '=', $closure]);
        $this->assertEquals('field', $result[0]);
        $this->assertEquals('=', $result[1]);
        $this->assertInstanceOf(\Closure::class, $result[2]);
    }

    public function testMultipleConditions(): void
    {
        $this->whereQuery
            ->where('name', '=', 'John')
            ->orWhere('age', '>', 18)
            ->where('status', '=', 'active');

        $andConditions = $this->whereQuery->getOptions()['where']['AND'];
        $orConditions = $this->whereQuery->getOptions()['where']['OR'];

        $this->assertCount(2, $andConditions);
        $this->assertCount(1, $orConditions);
        $this->assertEquals([['name', '=', 'John'], ['status', '=', 'active']], $andConditions);
        $this->assertEquals([['age', '>', 18]], $orConditions);
    }

    private function invokeMethod($object, string $methodName, array $parameters = []): mixed
    {
        $reflection = new \ReflectionClass($object);
        $method = $reflection->getMethod($methodName);
        $method->setAccessible(true);
        return $method->invokeArgs($object, $parameters);
    }
}