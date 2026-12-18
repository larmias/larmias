<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Builder;

use Larmias\Database\Exceptions\QueryException;
use Larmias\Database\Query\Builder\SqliteBuilder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SqliteBuilderTest extends TestCase
{
    public function testParseLimitUsesOffsetSyntax(): void
    {
        $builder = new SqliteBuilder();

        $this->assertSame(' LIMIT ? ', $builder->parseLimit(10));
        $this->assertSame([10], $builder->getBindings());

        $builder = new SqliteBuilder();

        // 绑定顺序必须与 LIMIT ? OFFSET ? 的占位顺序一致
        $this->assertSame(' LIMIT ? OFFSET ? ', $builder->parseLimit(10, 20));
        $this->assertSame([10, 20], $builder->getBindings());
    }

    public function testParseLimitWithoutLimitUsesNegativeLimit(): void
    {
        $builder = new SqliteBuilder();

        // SQLite 的 OFFSET 必须配合 LIMIT，负数表示不限行数
        $this->assertSame(' LIMIT -1 OFFSET ? ', $builder->parseLimit(null, 20));
        $this->assertSame([20], $builder->getBindings());
    }

    public function testParseLimitIsEmptyWithoutLimitAndOffset(): void
    {
        $this->assertSame('', (new SqliteBuilder())->parseLimit(null));
        $this->assertSame('', (new SqliteBuilder())->parseLimit(null, 0));
    }

    public function testParseLimitZeroReturnsNoRows(): void
    {
        $builder = new SqliteBuilder();

        $this->assertSame(' LIMIT ? ', $builder->parseLimit(0));
        $this->assertSame([0], $builder->getBindings());

        $builder = new SqliteBuilder();

        $this->assertSame(' LIMIT ? ', $builder->parseLimit(0, 0));
        $this->assertSame([0], $builder->getBindings());

        $builder = new SqliteBuilder();

        $this->assertSame(' LIMIT ? OFFSET ? ', $builder->parseLimit(0, 1));
        $this->assertSame([0, 1], $builder->getBindings());

        $builder = new SqliteBuilder();

        $this->assertSame(' LIMIT -1 OFFSET ? ', $builder->parseLimit(null, 1));
        $this->assertSame([1], $builder->getBindings());
    }

    public function testUpdateWithLimitUsesRowidSubquery(): void
    {
        $prepare = (new SqliteBuilder())->update([
            'table' => 'users',
            'data' => ['status' => 1],
            'where' => ['AND' => [['status', '=', 0]]],
            'order' => [['id' => 'ASC']],
            'limit' => 0,
        ]);

        $this->assertStringContainsString('UPDATE users SET status = ? WHERE rowid IN ( SELECT users.rowid FROM users WHERE status = ? ORDER BY id ASC LIMIT ? )', $prepare->getSql());
        $this->assertSame([1, 0, 0], $prepare->getBindings());
    }

    public function testDeleteWithLimitUsesRowidSubquery(): void
    {
        $prepare = (new SqliteBuilder())->delete([
            'table' => 'users',
            'where' => ['AND' => [['status', '=', 0]]],
            'limit' => 0,
        ]);

        $this->assertStringContainsString('DELETE FROM users WHERE rowid IN ( SELECT users.rowid FROM users WHERE status = ? LIMIT ? )', $prepare->getSql());
        $this->assertSame([0, 0], $prepare->getBindings());
    }

    public function testWriteJoinIsRejected(): void
    {
        $this->expectException(QueryException::class);

        (new SqliteBuilder())->delete([
            'table' => 'users',
            'join' => [['posts', ['posts.user_id', '=', 'users.id'], 'INNER']],
            'where' => ['AND' => [['users.id', '=', 1]]],
        ]);
    }

    public function testParseLimitRejectsNegativeValues(): void
    {
        $this->expectException(QueryException::class);

        (new SqliteBuilder())->parseLimit(null, -1);
    }

    public function testParseLockIsIgnored(): void
    {
        $this->assertSame('', (new SqliteBuilder())->parseLock('lockForUpdate'));
        $this->assertSame('', (new SqliteBuilder())->parseLock('sharedLock'));
    }

    public function testWhereInKeepsIntegerListInline(): void
    {
        $builder = new SqliteBuilder();

        $this->assertSame('flag IN (0,1)', $builder->parseWhereOp(['flag', 'IN', [0, 1]]));
        $this->assertSame([], $builder->getBindings());
    }
}
