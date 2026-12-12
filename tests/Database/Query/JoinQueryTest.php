<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Query;

use Closure;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Entity\Expression;
use Larmias\Database\Exceptions\QueryException;
use Larmias\Database\Query\Contracts\JoinClauseInterface;
use LarmiasTest\Database\Builder\TestBuilder;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class JoinQueryTest extends TestCase
{
    private TestBaseQuery $joinQuery;

    protected function setUp(): void
    {
        $this->joinQuery = new TestBaseQuery();
        $this->joinQuery->setConnection(Mockery::mock(ConnectionInterface::class));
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

    public function testJoinWithExpressionCondition(): void
    {
        $expression = new Expression('users.id = posts.user_id', [1]);

        $this->joinQuery->join('posts', $expression, 'LEFT');

        $entry = $this->joinQuery->getOptions()['join'][0];
        $this->assertSame($expression, $entry[1]);
    }

    public function testJoinClauseOn(): void
    {
        $result = $this->executeJoinClosure(function (JoinClauseInterface $join) {
            $join->on('users.id', '=', 'posts.user_id');
        });

        $this->assertEquals(
            [['users.id', 'COLUMN', ['=', 'posts.user_id']]],
            array_column($result->getOptions()['where'], 'condition')
        );
        $this->assertEquals(['AND'], array_column($result->getOptions()['where'], 'logic'));
    }

    public function testJoinClauseOrOn(): void
    {
        $result = $this->executeJoinClosure(function (JoinClauseInterface $join) {
            $join->on('users.id', '=', 'posts.user_id')
                ->orOn('users.email', '=', 'posts.email');
        });

        $this->assertEquals(
            [['users.id', 'COLUMN', ['=', 'posts.user_id']], ['users.email', 'COLUMN', ['=', 'posts.email']]],
            array_column($result->getOptions()['where'], 'condition')
        );
        $this->assertEquals(['AND', 'OR'], array_column($result->getOptions()['where'], 'logic'));
    }

    public function testJoinClauseOnWithClosure(): void
    {
        $result = $this->executeJoinClosure(function (JoinClauseInterface $join) {
            $join->on(function ($query) {
                $query->where('a', '=', 1);
            });
        });

        $this->assertInstanceOf(Closure::class, $result->getOptions()['where'][0]['condition']);
    }

    public function testJoinClauseWhere(): void
    {
        $result = $this->executeJoinClosure(function (JoinClauseInterface $join) {
            $join->where('posts.status', '=', 'published');
        });

        $this->assertEquals(
            [['posts.status', '=', 'published']],
            array_column($result->getOptions()['where'], 'condition')
        );
    }

    public function testParseJoinClosureHasConnectionAndBuilder(): void
    {
        $closure = $this->invokeMethod($this->joinQuery, 'parseJoinClosure', [function ($join) {
        }]);

        /** @var JoinClauseInterface $joinClause */
        $joinClause = $closure();

        $this->assertSame($this->joinQuery->getConnection(), $joinClause->getConnection());
        $this->assertInstanceOf(TestBuilder::class, $joinClause->getBuilder());
    }

    public function testJoinBuildSql(): void
    {
        $this->joinQuery->table('users')
            ->alias('u')
            ->leftJoin(['posts' => 'p'], ['p.user_id', 'u.id']);

        $sql = $this->joinQuery->buildPrepare()->getSql();

        $this->assertStringContainsString('LEFT JOIN posts AS p ON p.user_id = u.id', $sql);
    }

    public function testJoinRejectsInvalidJoinType(): void
    {
        $this->expectException(QueryException::class);

        $this->joinQuery->table('users')->join('posts', 'users.id = posts.user_id', 'BOGUS')->buildPrepare();
    }

    /**
     * 执行解析后的 join 闭包.
     */
    private function executeJoinClosure(Closure $closure): JoinClauseInterface
    {
        $parsed = $this->invokeMethod($this->joinQuery, 'parseJoinClosure', [$closure]);

        return $parsed();
    }

    private function invokeMethod($object, string $methodName, array $parameters = []): mixed
    {
        $reflection = new ReflectionClass($object);
        $method = $reflection->getMethod($methodName);
        $method->setAccessible(true);
        return $method->invokeArgs($object, $parameters);
    }
}
