<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Query;

use Closure;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Query\Contracts\JoinClauseInterface;
use LarmiasTest\Database\Builder\TestBuilder;
use PHPUnit\Framework\TestCase;

class JoinQueryTest extends TestCase
{
    private TestBaseQuery $joinQuery;

    protected function setUp(): void
    {
        $this->joinQuery = new TestBaseQuery();
        $this->joinQuery->setConnection(\Mockery::mock(ConnectionInterface::class));
        $this->joinQuery->setBuilder(new TestBuilder());
    }

    public function testJoin(): void
    {
        $result = $this->joinQuery->join('posts', 'users.id = posts.user_id', 'INNER');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['posts', 'users.id = posts.user_id', 'INNER']], $this->joinQuery->getOptions()['join']);
    }

    public function testInnerJoin(): void
    {
        $result = $this->joinQuery->innerJoin('posts', 'users.id = posts.user_id');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['posts', 'users.id = posts.user_id', 'INNER']], $this->joinQuery->getOptions()['join']);
    }

    public function testLeftJoin(): void
    {
        $result = $this->joinQuery->leftJoin('posts', 'users.id = posts.user_id');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['posts', 'users.id = posts.user_id', 'LEFT']], $this->joinQuery->getOptions()['join']);
    }

    public function testRightJoin(): void
    {
        $result = $this->joinQuery->rightJoin('posts', 'users.id = posts.user_id');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['posts', 'users.id = posts.user_id', 'RIGHT']], $this->joinQuery->getOptions()['join']);
    }

    public function testJoinWithClosure(): void
    {
        $closure = function ($join) {
            $join->on('users.id', '=', 'posts.user_id');
        };

        $result = $this->joinQuery->join('posts', $closure, 'LEFT');
        $this->assertInstanceOf(TestBaseQuery::class, $result);

        $joinEntry = $this->joinQuery->getOptions()['join'][0];
        $this->assertEquals('posts', $joinEntry[0]);
        $this->assertEquals('LEFT', $joinEntry[2]);
        $this->assertInstanceOf(Closure::class, $joinEntry[1]);
    }

    public function testMultipleJoins(): void
    {
        $this->joinQuery
            ->leftJoin('posts', 'users.id = posts.user_id')
            ->rightJoin('comments', 'posts.id = comments.post_id')
            ->join('categories', 'posts.category_id = categories.id');

        $this->assertCount(3, $this->joinQuery->getOptions()['join']);
        $this->assertEquals(['posts', 'users.id = posts.user_id', 'LEFT'], $this->joinQuery->getOptions()['join'][0]);
        $this->assertEquals(['comments', 'posts.id = comments.post_id', 'RIGHT'], $this->joinQuery->getOptions()['join'][1]);
        $this->assertEquals(['categories', 'posts.category_id = categories.id', 'INNER'], $this->joinQuery->getOptions()['join'][2]);
    }

    public function testJoinWithArrayTable(): void
    {
        $result = $this->joinQuery->join(['posts' => 'p'], 'users.id = p.user_id', 'INNER');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([[['posts' => 'p'], 'users.id = p.user_id', 'INNER']], $this->joinQuery->getOptions()['join']);
    }

    public function testParseJoinClosure(): void
    {
        $closure = function ($join) {
            $join->on('users.id', '=', 'posts.user_id')
                ->where('posts.status', '=', 'published');
        };

        $parsedClosure = $this->invokeMethod($this->joinQuery, 'parseJoinClosure', [$closure]);
        $this->assertInstanceOf(Closure::class, $parsedClosure);

        // 执行解析后的闭包，验证返回结果
        $result = $parsedClosure();
        $this->assertInstanceOf(JoinClauseInterface::class, $result);
    }

    public function testJoinWithComplexCondition(): void
    {
        $result = $this->joinQuery->join('posts', 'users.id = posts.user_id AND posts.status = ?', 'LEFT');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['posts', 'users.id = posts.user_id AND posts.status = ?', 'LEFT']], $this->joinQuery->getOptions()['join']);
    }

    public function testJoinWithDifferentJoinTypes(): void
    {
        $this->joinQuery
            ->join('table1', 'condition1', 'INNER')
            ->join('table2', 'condition2', 'LEFT')
            ->join('table3', 'condition3', 'RIGHT')
            ->join('table4', 'condition4', 'FULL');

        $joins = $this->joinQuery->getOptions()['join'];
        $this->assertCount(4, $joins);
        $this->assertEquals('INNER', $joins[0][2]);
        $this->assertEquals('LEFT', $joins[1][2]);
        $this->assertEquals('RIGHT', $joins[2][2]);
        $this->assertEquals('FULL', $joins[3][2]);
    }

    public function testJoinClosureReturnsJoinClause(): void
    {
        $closure = function ($join) {
            $join->on('users.id', '=', 'posts.user_id');
            return $join; // 显式返回 JoinClause 对象
        };

        $result = $this->joinQuery->join('posts', $closure, 'LEFT');
        $this->assertInstanceOf(TestBaseQuery::class, $result);

        $joinEntry = $this->joinQuery->getOptions()['join'][0];
        $this->assertEquals('posts', $joinEntry[0]);
        $this->assertEquals('LEFT', $joinEntry[2]);
        $this->assertInstanceOf(Closure::class, $joinEntry[1]);
    }

    public function testJoinWithEmptyCondition(): void
    {
        $result = $this->joinQuery->join('posts', '', 'INNER');
        $this->assertInstanceOf(TestBaseQuery::class, $result);
        $this->assertEquals([['posts', '', 'INNER']], $this->joinQuery->getOptions()['join']);
    }

    private function invokeMethod($object, string $methodName, array $parameters = []): mixed
    {
        $reflection = new \ReflectionClass($object);
        $method = $reflection->getMethod($methodName);
        $method->setAccessible(true);
        return $method->invokeArgs($object, $parameters);
    }
}