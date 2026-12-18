<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Builder;

use Larmias\Database\Contracts\SqlPrepareInterface;
use Larmias\Database\Entity\Expression;
use Larmias\Database\Entity\SqlPrepare;
use Larmias\Database\Exceptions\QueryException;
use Larmias\Database\Query\Builder\PgsqlBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function preg_replace;
use function sprintf;
use function trim;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class PgsqlBuilderTest extends TestCase
{
    public function testEscapeField(): void
    {
        $builder = new PgsqlBuilder();

        $this->assertSame('"name"', $builder->escapeField('name'));
        $this->assertSame('"t1"."name"', $builder->escapeField('t1.name'));
        $this->assertSame('"t1"."name" as "tname"', $builder->escapeField('t1.name as tname'));
        $this->assertSame('*', $builder->escapeField('*'));
        $this->assertSame('"t1".*', $builder->escapeField('t1.*'));
    }

    public function testEscapeFieldRejectsInvalidIdentifier(): void
    {
        $this->expectException(QueryException::class);

        (new PgsqlBuilder())->escapeField('name;drop table users');
    }

    public function testParseLimitUsesOffsetSyntax(): void
    {
        $builder = new PgsqlBuilder();

        $this->assertSame(' LIMIT ? ', $builder->parseLimit(10));
        $this->assertSame([10], $builder->getBindings());

        $builder = new PgsqlBuilder();

        // 绑定顺序必须与 LIMIT ? OFFSET ? 的占位顺序一致
        $this->assertSame(' LIMIT ? OFFSET ? ', $builder->parseLimit(10, 20));
        $this->assertSame([10, 20], $builder->getBindings());
    }

    public function testParseLimitWithoutLimitKeepsOffset(): void
    {
        $builder = new PgsqlBuilder();

        $this->assertSame(' LIMIT ALL OFFSET ? ', $builder->parseLimit(null, 20));
        $this->assertSame([20], $builder->getBindings());
    }

    public function testParseLimitIsEmptyWithoutLimitAndOffset(): void
    {
        $this->assertSame('', (new PgsqlBuilder())->parseLimit(null));
        $this->assertSame('', (new PgsqlBuilder())->parseLimit(null, 0));
    }

    public function testParseLimitZeroReturnsNoRows(): void
    {
        $builder = new PgsqlBuilder();

        $this->assertSame(' LIMIT ? ', $builder->parseLimit(0));
        $this->assertSame([0], $builder->getBindings());

        $builder = new PgsqlBuilder();

        $this->assertSame(' LIMIT ? ', $builder->parseLimit(0, 0));
        $this->assertSame([0], $builder->getBindings());

        $builder = new PgsqlBuilder();

        $this->assertSame(' LIMIT ? OFFSET ? ', $builder->parseLimit(0, 5));
        $this->assertSame([0, 5], $builder->getBindings());
    }

    public function testParseLimitRejectsNegativeValues(): void
    {
        $this->expectException(QueryException::class);

        (new PgsqlBuilder())->parseLimit(null, -1);
    }

    public function testWhereInBindsIntegerList(): void
    {
        $builder = new PgsqlBuilder();

        // 布尔列、字符串列不能与内联的整数字面量比较，整数列表同样走绑定
        $this->assertSame('"flag" IN (?,?)', $builder->parseWhereOp(['flag', 'IN', [0, 1]]));
        $this->assertSame([0, 1], $builder->getBindings());

        $builder = new PgsqlBuilder();

        $this->assertSame('"flag" NOT IN (?,?)', $builder->parseWhereOp(['flag', 'NOT IN', [1, 2]]));
        $this->assertSame([1, 2], $builder->getBindings());

        $this->assertSame('1 = 0', (new PgsqlBuilder())->parseWhereOp(['flag', 'IN', []]));
    }

    public function testSelectKeepsLockForPlainRows(): void
    {
        $prepare = (new PgsqlBuilder())->select([
            'table' => 'users',
            'where' => ['AND' => [['status', '=', 1]]],
            'lock' => 'sharedLock',
        ]);

        $this->assertSame('SELECT * FROM "users" WHERE "status" = ? FOR SHARE', $this->normalize($prepare->getSql()));
        $this->assertSame([1], $prepare->getBindings());
    }

    #[DataProvider('lockConflictProvider')]
    public function testSelectRejectsLockWithUnsupportedClauses(array $options, string $conflict): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage(sprintf('PostgreSQL does not support FOR UPDATE with %s', $conflict));

        (new PgsqlBuilder())->select(['table' => 'users', 'lock' => 'lockForUpdate'] + $options);
    }

    public static function lockConflictProvider(): array
    {
        return [
            'aggregate field' => [['field' => [new Expression('COUNT(*) "larmias_count"')]], 'aggregate or window functions'],
            'group' => [['field' => ['status'], 'group' => [['status']]], 'GROUP BY'],
            'having' => [['having' => ['AND' => ['COUNT(*) > 1']]], 'HAVING'],
            'union' => [['union' => [
                'type' => 'UNION',
                'list' => [fn () => new StubQuery(['table' => 'users'], new SqlPrepare('SELECT "id" FROM "users" WHERE "status" = ?', [0]))],
            ]], 'UNION'],
            'distinct' => [['distinct' => true], 'DISTINCT'],
        ];
    }

    public function testUpdateWithLimitAndOffsetUsesCtid(): void
    {
        $prepare = (new PgsqlBuilder())->update([
            'table' => 'users',
            'data' => ['status' => 1],
            'where' => ['AND' => [['status', '=', 0]]],
            'order' => [['id' => 'ASC']],
            'limit' => 10,
            'offset' => 20,
        ]);

        $this->assertSame(
            'UPDATE "users" SET "status" = ? WHERE "ctid" IN ( SELECT "users"."ctid" FROM "users" WHERE "status" = ? ORDER BY "id" ASC LIMIT ? OFFSET ? )',
            $this->normalize($prepare->getSql())
        );
        $this->assertSame([1, 0, 10, 20], $prepare->getBindings());
    }

    public function testParseLock(): void
    {
        $builder = new PgsqlBuilder();

        $this->assertSame(' FOR UPDATE ', $builder->parseLock('lockForUpdate'));
        $this->assertSame(' FOR SHARE ', $builder->parseLock('sharedLock'));
        $this->assertSame('', $builder->parseLock(''));
    }

    public function testParseForceIndexIsIgnored(): void
    {
        $this->assertSame('', (new PgsqlBuilder())->parseForceIndex('idx_name'));
    }

    public function testNullSafeOperator(): void
    {
        $builder = new PgsqlBuilder();

        $this->assertSame('"deleted" IS NOT DISTINCT FROM ?', $builder->parseWhereOp(['deleted', '<=>', 1]));
        $this->assertSame([1], $builder->getBindings());
    }

    public function testInsertReturningPrimaryKey(): void
    {
        $prepare = $this->insert(['name' => 'John'], ['primary_key' => 'id', 'returning' => true]);

        $this->assertSame('INSERT INTO "users"("name") VALUES (?) RETURNING "id"', $prepare->getSql());
        $this->assertSame(['John'], $prepare->getBindings());
    }

    public function testInsertWithoutReturning(): void
    {
        $prepare = $this->insert(['name' => 'John']);

        $this->assertSame('INSERT INTO "users"("name") VALUES (?)', trim($prepare->getSql()));
    }

    public function testUpdate(): void
    {
        $prepare = (new PgsqlBuilder())->update([
            'table' => 'users',
            'data' => ['name' => 'Jane'],
            'where' => ['AND' => [['id', '=', 1]]],
        ]);

        $this->assertSame('UPDATE "users" SET "name" = ? WHERE "id" = ?', $this->normalize($prepare->getSql()));
        $this->assertSame(['Jane', 1], $prepare->getBindings());
    }

    public function testUpdateWithLimitUsesCtid(): void
    {
        $prepare = (new PgsqlBuilder())->update([
            'table' => 'users',
            'data' => ['status' => 1],
            'where' => ['AND' => [['status', '=', 0]]],
            'order' => [['id' => 'ASC']],
            'limit' => 10,
        ]);

        $this->assertSame(
            'UPDATE "users" SET "status" = ? WHERE "ctid" IN ( SELECT "users"."ctid" FROM "users" WHERE "status" = ? ORDER BY "id" ASC LIMIT ? )',
            $this->normalize($prepare->getSql())
        );
        $this->assertSame([1, 0, 10], $prepare->getBindings());
    }

    public function testUpdateWithLimitZeroUsesCtid(): void
    {
        $prepare = (new PgsqlBuilder())->update([
            'table' => 'users',
            'data' => ['status' => 1],
            'where' => ['AND' => [['status', '=', 0]]],
            'limit' => 0,
        ]);

        $this->assertSame(
            'UPDATE "users" SET "status" = ? WHERE "ctid" IN ( SELECT "users"."ctid" FROM "users" WHERE "status" = ? LIMIT ? )',
            $this->normalize($prepare->getSql())
        );
        $this->assertSame([1, 0, 0], $prepare->getBindings());
    }

    public function testDeleteWithLimitZeroUsesCtid(): void
    {
        $prepare = (new PgsqlBuilder())->delete([
            'table' => 'users',
            'where' => ['AND' => [['status', '=', 0]]],
            'limit' => 0,
        ]);

        $this->assertSame(
            'DELETE FROM "users" WHERE "ctid" IN ( SELECT "users"."ctid" FROM "users" WHERE "status" = ? LIMIT ? )',
            $this->normalize($prepare->getSql())
        );
        $this->assertSame([0, 0], $prepare->getBindings());
    }

    public function testUpdateWithAliasUsesCtid(): void
    {
        $prepare = (new PgsqlBuilder())->update([
            'table' => ['users' => 'u'],
            'alias' => ['users' => 'u'],
            'data' => ['status' => 1],
            'where' => ['AND' => [['u.id', '=', 1]]],
            'limit' => 1,
        ]);

        $this->assertSame(
            'UPDATE "users" AS "u" SET "status" = ? WHERE "ctid" IN ( SELECT "u"."ctid" FROM "users" AS "u" WHERE "u"."id" = ? LIMIT ? )',
            $this->normalize($prepare->getSql())
        );
    }

    public function testDelete(): void
    {
        $prepare = (new PgsqlBuilder())->delete([
            'table' => 'users',
            'where' => ['AND' => [['id', '=', 1]]],
        ]);

        $this->assertSame('DELETE FROM "users" WHERE "id" = ?', $this->normalize($prepare->getSql()));
        $this->assertSame([1], $prepare->getBindings());
    }

    public function testDeleteWithLimitUsesCtid(): void
    {
        $prepare = (new PgsqlBuilder())->delete([
            'table' => 'users',
            'where' => ['AND' => [['status', '=', 0]]],
            'order' => [['id' => 'ASC']],
            'limit' => 10,
        ]);

        $this->assertSame(
            'DELETE FROM "users" WHERE "ctid" IN ( SELECT "users"."ctid" FROM "users" WHERE "status" = ? ORDER BY "id" ASC LIMIT ? )',
            $this->normalize($prepare->getSql())
        );
        $this->assertSame([0, 10], $prepare->getBindings());
    }

    public function testUpdateRejectsLock(): void
    {
        $this->expectException(QueryException::class);

        (new PgsqlBuilder())->update([
            'table' => 'users',
            'data' => ['name' => 'Jane'],
            'where' => ['AND' => [['id', '=', 1]]],
            'lock' => 'lockForUpdate',
        ]);
    }

    public function testDeleteRejectsLock(): void
    {
        $this->expectException(QueryException::class);

        (new PgsqlBuilder())->delete([
            'table' => 'users',
            'where' => ['AND' => [['id', '=', 1]]],
            'lock' => 'lockForUpdate',
        ]);
    }

    public function testUpdateRejectsMultiTable(): void
    {
        $this->expectException(QueryException::class);

        (new PgsqlBuilder())->update([
            'table' => ['users', 'accounts'],
            'data' => ['name' => 'Jane'],
            'where' => ['AND' => [['users.id', '=', 1]]],
        ]);
    }

    public function testUpdateRequiresWhere(): void
    {
        $this->expectException(QueryException::class);

        (new PgsqlBuilder())->update([
            'table' => 'users',
            'data' => ['name' => 'Jane'],
        ]);
    }

    public function testUpdateRejectsEmptyCondition(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Update condition cannot be empty');

        (new PgsqlBuilder())->update([
            'table' => 'users',
            'data' => ['name' => 'Jane'],
            'where' => [['logic' => 'AND', 'condition' => '']],
        ]);
    }

    public function testDeleteRequiresWhere(): void
    {
        $this->expectException(QueryException::class);

        (new PgsqlBuilder())->delete([
            'table' => 'users',
        ]);
    }

    public function testDeleteRejectsEmptyCondition(): void
    {
        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Delete condition cannot be empty');

        (new PgsqlBuilder())->delete([
            'table' => 'users',
            'where' => [['logic' => 'AND', 'condition' => '']],
        ]);
    }

    private function insert(array $data, array $extra = []): SqlPrepareInterface
    {
        return (new PgsqlBuilder())->insert([
            'table' => 'users',
            'data' => $data,
        ] + $extra);
    }

    private function normalize(string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $sql));
    }
}
