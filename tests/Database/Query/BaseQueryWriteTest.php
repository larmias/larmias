<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Query;

use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Contracts\SequenceInterface;
use Larmias\Database\Entity\ExecuteResult;
use LarmiasTest\Database\Builder\TestBuilder;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class BaseQueryWriteTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function testInsertSyncsSequenceWhenKeyIsExplicit(): void
    {
        $connection = $this->newSequenceConnection();
        $connection->shouldReceive('syncSequence')->once()->with('users', 'id');

        $this->assertSame(1, $this->newQuery($connection)->table('users')->insert(['id' => 500, 'name' => 'explicit']));
    }

    public function testInsertGetIdSyncsSequenceWhenKeyIsExplicit(): void
    {
        $connection = $this->newSequenceConnection(new ExecuteResult(rowCount: 1, insertId: '500'));
        $connection->shouldReceive('syncSequence')->once()->with('users', 'id');

        $this->assertSame('500', $this->newQuery($connection)->table('users')->insertGetId(['id' => 500, 'name' => 'explicit']));
    }

    public function testInsertAllSyncsSequenceWhenAnyRowHasKey(): void
    {
        $connection = $this->newSequenceConnection(new ExecuteResult(rowCount: 2));
        $connection->shouldReceive('syncSequence')->once()->with('users', 'id');

        $this->assertSame(2, $this->newQuery($connection)->table('users')->insertAll([
            ['id' => null, 'name' => 'generated'],
            ['name' => 'explicit', 'id' => 700],
        ]));
    }

    public function testInsertDoesNotSyncSequenceWithoutExplicitKey(): void
    {
        $connection = $this->newSequenceConnection();
        $connection->shouldReceive('syncSequence')->never();
        $query = $this->newQuery($connection)->table('users');

        $this->assertSame(1, $query->insert(['name' => 'generated']));
        $this->assertSame(1, $query->insert(['id' => null, 'name' => 'generated']));
        $this->assertNull($query->insertGetId(['name' => 'generated']));
        $this->assertSame(1, $query->insertAll([['name' => 'first'], ['name' => 'second']]));
    }

    public function testInsertOnConnectionWithoutSequenceSupport(): void
    {
        $connection = Mockery::mock(ConnectionInterface::class);
        $connection->shouldReceive('execute')->andReturn(new ExecuteResult(rowCount: 1));

        $this->assertSame(1, $this->newQuery($connection)->table('users')->insert(['id' => 500, 'name' => 'explicit']));
    }

    public function testPaginateCountQueryIsNotLocked(): void
    {
        $captured = [];
        $connection = Mockery::mock(ConnectionInterface::class);
        $connection->shouldReceive('buildSql')->andReturnUsing(function (string $sql) use (&$captured): string {
            $captured[] = $sql;
            return $sql;
        });

        $query = new class extends TestBaseQuery {
            public function value(string $name, mixed $default = null): mixed
            {
                // 统计总数的语句在 value() 内执行
                $this->buildSql();
                return 3;
            }
        };
        $query->setConnection($connection);
        $query->setBuilder(new TestBuilder());

        $query->table('users')->lockForUpdate()->paginate(10, 'page', 1);

        $this->assertCount(1, $captured);
        $this->assertStringContainsString('COUNT(*)', $captured[0]);
        $this->assertStringNotContainsString('FOR UPDATE', $captured[0]);
        // 行数据查询仍然带锁
        $this->assertSame('lockForUpdate', $query->getOptions()['lock']);
    }

    protected function newQuery(ConnectionInterface $connection): TestBaseQuery
    {
        $query = new TestBaseQuery();
        $query->setConnection($connection);
        $query->setBuilder(new TestBuilder());

        return $query;
    }

    protected function newSequenceConnection(?ExecuteResult $result = null): ConnectionInterface
    {
        $connection = Mockery::mock(ConnectionInterface::class, SequenceInterface::class);
        $connection->shouldReceive('execute')->andReturn($result ?? new ExecuteResult(rowCount: 1));

        return $connection;
    }
}
