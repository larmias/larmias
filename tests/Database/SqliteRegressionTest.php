<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Larmias\Contracts\ContainerInterface;
use Larmias\Database\Connections\SqliteConnection;
use Larmias\Database\Contracts\QueryInterface;
use Larmias\Database\DbManager;
use Larmias\Database\Exceptions\QueryException;
use Larmias\Database\Query\Builder\SqliteBuilder;
use Larmias\Database\Query\Query;
use Larmias\Testing\TestCase;
use PHPUnit\Framework\Attributes\Group;

use function array_column;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SqliteRegressionTest extends TestCase
{
    protected const TABLE = 't_sqlite_regression';

    protected function setUp(): void
    {
        $this->requireExtension('pdo_sqlite');
    }

    public function testPaginateDistinctCountAndOriginalQueryOptions(): void
    {
        $connection = $this->newConnection();
        $connection->execute('CREATE TABLE ' . self::TABLE . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category TEXT NOT NULL,
            score INTEGER NOT NULL DEFAULT 0
        )');
        $connection->execute('INSERT INTO ' . self::TABLE . ' (category, score) VALUES
            (\'a\', 1), (\'a\', 1), (\'b\', 2), (\'b\', 2), (\'c\', 3), (\'d\', 4)');

        $query = $this->newQuery($connection)->table(self::TABLE)
            ->field('category')->distinct()->orderBy('category')->offset(0)->limit(50);

        $page = $query->paginate(2, 'page', 1);

        $this->assertSame(4, $page->total());
        $this->assertSame(['a', 'b'], array_column($page->items(), 'category'));
        $this->assertSame(['category'], $query->getOptions()['field']);
        $this->assertSame(50, $query->getOptions()['limit']);
        $this->assertSame(0, $query->getOptions()['offset']);
        $this->assertTrue($query->getOptions()['distinct']);
    }

    public function testPaginateGroupWithHavingAlias(): void
    {
        $connection = $this->newConnection();
        $connection->execute('CREATE TABLE ' . self::TABLE . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            category TEXT NOT NULL
        )');
        $connection->execute('INSERT INTO ' . self::TABLE . ' (category) VALUES
            (\'a\'), (\'a\'), (\'a\'), (\'b\'), (\'b\'), (\'c\')');

        $query = $this->newQuery($connection)->table(self::TABLE)
            ->field('category')
            ->fieldRaw('COUNT(*) AS total')
            ->groupBy('category')
            ->having('total > 1');

        $page = $query->paginate(1, 'page', 1);

        $this->assertSame(2, $page->total());
        $this->assertSame('a', $page->items()[0]['category']);
        $this->assertSame(2, $query->count());
    }

    public function testChunkAppliesOffsetOnceAndDoesNotSkipDuplicateCursorValues(): void
    {
        $connection = $this->newConnection();
        $connection->execute('CREATE TABLE ' . self::TABLE . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            score INTEGER NOT NULL
        )');
        $connection->execute('INSERT INTO ' . self::TABLE . ' (name, score) VALUES
            (\'first\', 1), (\'second\', 1), (\'third\', 2), (\'fourth\', 2), (\'fifth\', 3)');

        $names = [];
        $this->newQuery($connection)->table(self::TABLE)->offset(1)
            ->chunk(2, function ($rows) use (&$names): bool {
                foreach ($rows as $row) {
                    $names[] = $row['name'];
                }
                return true;
            }, 'score');

        $this->assertSame(['second', 'third', 'fourth', 'fifth'], $names);

        $descIds = [];
        foreach ($this->newQuery($connection)->table(self::TABLE)->lazy(2, 'score', 'desc') as $row) {
            $descIds[] = (int) $row['id'];
        }
        $this->assertSame([5, 4, 3, 2, 1], $descIds);
    }

    public function testValueAndPluckWithQualifiedColumns(): void
    {
        $connection = $this->newConnection();
        $connection->execute('CREATE TABLE ' . self::TABLE . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kind TEXT NOT NULL
        )');
        $connection->execute('INSERT INTO ' . self::TABLE . ' (kind) VALUES (\'a\'), (\'b\')');

        $query = $this->newQuery($connection)->table(self::TABLE)->orderBy('id');
        $this->assertSame('a', $query->value(self::TABLE . '.kind'));
        $this->assertSame([1 => 'a', 2 => 'b'], $query->pluck(self::TABLE . '.kind', self::TABLE . '.id')->toArray());
    }

    public function testPluckKeepsKeyMappingWhenValueIsEmpty(): void
    {
        $connection = $this->newConnection();
        $connection->execute('CREATE TABLE ' . self::TABLE . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            kind TEXT NOT NULL
        )');
        $connection->execute('INSERT INTO ' . self::TABLE . " (kind) VALUES ('a'), ('b')");

        $rows = $this->newQuery($connection)->table(self::TABLE)->orderBy('id')->pluck(null, 'id')->toArray();
        $this->assertSame([
            1 => ['id' => 1, 'kind' => 'a'],
            2 => ['id' => 2, 'kind' => 'b'],
        ], $rows);

        $emptyValues = $this->newQuery($connection)->table(self::TABLE)->orderBy('id')->pluck('', 'id')->toArray();
        $this->assertSame([1 => null, 2 => null], $emptyValues);
    }

    public function testDistinctCountUsesFieldAndGroupCountIgnoresDistinct(): void
    {
        $connection = $this->newConnection();
        $connection->execute('CREATE TABLE ' . self::TABLE . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            grp TEXT NOT NULL
        )');
        $connection->execute('INSERT INTO ' . self::TABLE . " (grp) VALUES ('a'), ('a'), ('b'), ('c'), ('c')");

        $newQuery = fn (): Query => $this->newQuery($connection)->table(self::TABLE);
        $this->assertSame(5, $newQuery()->distinct()->count());
        $this->assertSame(3, $newQuery()->distinct()->count('grp'));
        $this->assertSame(3, $newQuery()->distinct()->field('grp')->count());
        $this->assertSame(3, $newQuery()->distinct()->field('grp')->count('grp'));
        $this->assertSame(3, $newQuery()->distinct()->groupBy('grp')->count());
        $this->assertSame(3, $newQuery()->distinct()->field('grp')->groupBy('grp')->count());
    }

    public function testPrivateMemorySchemaCacheIsIsolatedPerConnection(): void
    {
        $first = $this->newConnection();
        $first->execute('CREATE TABLE shared_name (id INTEGER PRIMARY KEY, only_first TEXT)');

        $second = $this->newConnection();
        $second->execute('CREATE TABLE shared_name (id INTEGER PRIMARY KEY, only_second TEXT)');

        $this->assertSame(['id', 'only_first'], $first->getSchemaInfo('shared_name')['fields']);
        $this->assertSame(['id', 'only_second'], $second->getSchemaInfo('shared_name')['fields']);
        $this->assertSame(['id', 'only_first'], $first->getSchemaInfo('shared_name')['fields']);
    }

    public function testDbManagerConfigSupportsScalars(): void
    {
        $manager = new DbManager($this->createMock(ContainerInterface::class), [
            'default' => 'sqlite',
            'timeout' => 5,
            'connections' => [],
        ]);

        $this->assertSame('sqlite', $manager->getConfig('default'));
        $this->assertSame(5, $manager->getConfig('timeout'));
        $this->assertNull($manager->getConfig('missing'));
        $this->assertSame('fallback', $manager->getConfig('missing', 'fallback'));
    }

    public function testLimitZeroDoesNotExpandReadOrWriteScope(): void
    {
        $connection = $this->newConnection();
        $connection->execute('CREATE TABLE ' . self::TABLE . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            score INTEGER NOT NULL DEFAULT 0
        )');
        $connection->execute('INSERT INTO ' . self::TABLE . " (name, score) VALUES ('a', 1), ('b', 2), ('c', 3)");

        $this->assertSame([], $this->newQuery($connection)->table(self::TABLE)->limit(0)->get()->toArray());
        $this->assertSame([], $this->newQuery($connection)->table(self::TABLE)->limit(0)->offset(1)->get()->toArray());
        $this->assertSame(['a', 'b', 'c'], array_column(
            $this->newQuery($connection)->table(self::TABLE)->orderBy('id')->get()->toArray(),
            'name'
        ));

        $this->assertSame(0, $this->newQuery($connection)->table(self::TABLE)->where('id', '>', 0)->limit(0)->update(['score' => 99]));
        $this->assertSame(0, $this->newQuery($connection)->table(self::TABLE)->where('id', '>', 0)->limit(0)->delete());
        $this->assertSame([1, 2, 3], array_column(
            $this->newQuery($connection)->table(self::TABLE)->orderBy('id')->get()->toArray(),
            'score'
        ));

        $this->assertSame(1, $this->newQuery($connection)->table(self::TABLE)->where('id', '>', 0)->orderBy('id')->limit(1)->update(['score' => 50]));
        $this->assertSame([50, 2, 3], array_column(
            $this->newQuery($connection)->table(self::TABLE)->orderBy('id')->get()->toArray(),
            'score'
        ));
    }

    public function testInsertAllAlignsValuesByFieldName(): void
    {
        $connection = $this->newConnection();
        $connection->execute('CREATE TABLE ' . self::TABLE . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            score INTEGER NOT NULL DEFAULT 0
        )');

        $result = $this->newQuery($connection)->table(self::TABLE)->insertAll([
            ['name' => 'a', 'score' => 10],
            ['score' => 20, 'name' => 'b'],
        ]);

        $this->assertSame(2, $result);
        $rows = $this->newQuery($connection)->table(self::TABLE)->orderBy('id')->get()->toArray();
        $this->assertSame(['a', 'b'], array_column($rows, 'name'));
        $this->assertSame([10, 20], array_column($rows, 'score'));
    }

    public function testInsertAllRejectsMismatchedRowBeforeExecuting(): void
    {
        $connection = $this->newConnection();
        $connection->execute('CREATE TABLE ' . self::TABLE . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            score INTEGER NOT NULL DEFAULT 0
        )');

        $cases = [
            'missing field' => [[['name' => 'a', 'score' => 1], ['name' => 'b']], 2],
            'extra field' => [[['name' => 'a', 'score' => 1], ['name' => 'b', 'score' => 2, 'extra' => 3]], 2],
            'empty row' => [[['name' => 'a', 'score' => 1], []], 2],
            'non array row' => [[['name' => 'a', 'score' => 1], 'bad'], 2],
        ];

        foreach ($cases as $label => [$rows, $rowNumber]) {
            try {
                $this->newQuery($connection)->table(self::TABLE)->insertAll($rows);
                $this->fail($label . ' should throw QueryException');
            } catch (QueryException $e) {
                $this->assertStringContainsString('row ' . $rowNumber, $e->getMessage(), $label);
            }
        }

        $this->assertSame(0, $this->newQuery($connection)->table(self::TABLE)->count());
    }

    public function testSoftDeleteFiltersWithQualifiedFieldAndUpdatesPlainColumn(): void
    {
        $connection = $this->newConnection();
        $connection->execute('CREATE TABLE ' . self::TABLE . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            deleted INTEGER NOT NULL DEFAULT 0
        )');
        $connection->execute('INSERT INTO ' . self::TABLE . " (name, deleted) VALUES ('a', 0), ('b', 1), ('c', 0)");

        $active = $this->newQuery($connection)->table(self::TABLE)
            ->useSoftDelete('{table}.deleted', ['=', 0], 1)
            ->orderBy('id')
            ->get()
            ->toArray();
        $this->assertSame(['a', 'c'], array_column($active, 'name'));

        $aliased = $this->newQuery($connection)->table([self::TABLE => 'u'])
            ->useSoftDelete('{table}.deleted', ['=', 0], 1)
            ->orderBy('u.id')
            ->get()
            ->toArray();
        $this->assertSame(['a', 'c'], array_column($aliased, 'name'));

        $query = $this->newQuery($connection)->table(self::TABLE)
            ->where('id', 1)
            ->useSoftDelete('{table}.deleted', ['=', 0], 1);
        $prepare = $query->buildPrepare(QueryInterface::BUILD_SQL_DELETE);
        $this->assertStringContainsString('SET deleted = ?', $prepare->getSql());
        $this->assertStringNotContainsString('SET ' . self::TABLE . '.deleted', $prepare->getSql());

        $this->assertSame(1, $query->delete());
        $rows = $this->newQuery($connection)->table(self::TABLE)->orderBy('id')->get()->toArray();
        $this->assertSame([1, 1, 0], array_column($rows, 'deleted'));
    }

    public function testWhereExistsAndNotExistsExecuteCorrectly(): void
    {
        $connection = $this->newConnection();
        $connection->execute('CREATE TABLE t_users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $connection->execute('CREATE TABLE t_orders (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, amount INTEGER NOT NULL DEFAULT 0)');
        $connection->execute("INSERT INTO t_users (id, name) VALUES (1, 'u1'), (2, 'u2'), (3, 'u3')");
        $connection->execute('INSERT INTO t_orders (id, user_id, amount) VALUES (1, 1, 10), (2, 2, 20)');

        $existsNames = $this->newQuery($connection)->table('t_users')
            ->whereExists('SELECT 1 FROM t_orders WHERE t_orders.user_id = t_users.id')
            ->orderBy('id')
            ->pluck('name')
            ->toArray();
        $this->assertSame(['u1', 'u2'], $existsNames);

        $notExistsNames = $this->newQuery($connection)->table('t_users')
            ->whereNotExists('SELECT 1 FROM t_orders WHERE t_orders.user_id = t_users.id')
            ->orderBy('id')
            ->pluck('name')
            ->toArray();
        $this->assertSame(['u3'], $notExistsNames);

        $closureNames = $this->newQuery($connection)->table('t_users')
            ->whereExists(function (Query $query): void {
                $query->table('t_orders')->whereColumn('t_orders.user_id', 't_users.id');
            })
            ->orderBy('id')
            ->pluck('name')
            ->toArray();
        $this->assertSame(['u1', 'u2'], $closureNames);
    }

    public function testHavingKeepsCallOrder(): void
    {
        $connection = $this->newConnection();
        $connection->execute('CREATE TABLE ' . self::TABLE . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, grp TEXT NOT NULL, v INTEGER NOT NULL)');
        $connection->execute('INSERT INTO ' . self::TABLE . " (grp, v) VALUES ('a', 1), ('a', 2), ('b', 100), ('b', 200), ('c', 5)");

        $sql = $this->newQuery($connection)->table(self::TABLE)
            ->groupBy('grp')
            ->having('COUNT(*) > 1')
            ->orHaving('SUM(v) > 100')
            ->having('MIN(v) = 1')
            ->buildPrepare()
            ->getSql();
        $this->assertStringContainsString(' Having COUNT(*) > 1 OR SUM(v) > 100 AND MIN(v) = 1', $sql);

        $rows = $this->newQuery($connection)->table(self::TABLE)
            ->field('grp')
            ->fieldRaw('COUNT(*) AS total')
            ->groupBy('grp')
            ->having('COUNT(*) > 1')
            ->orHaving('SUM(v) > 100')
            ->orderBy('grp')
            ->get()
            ->toArray();
        $this->assertSame(['a', 'b'], array_column($rows, 'grp'));
    }

    public function testWhereExplicitNullExecutesAsIsNull(): void
    {
        $connection = $this->newConnection();
        $connection->execute('CREATE TABLE ' . self::TABLE . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, deleted INTEGER NULL)');
        $connection->execute('INSERT INTO ' . self::TABLE . " (name, deleted) VALUES ('a', NULL), ('b', 0), ('c', 1)");

        $namespace = fn () => $this->newQuery($connection)->table(self::TABLE);

        $this->assertSame(['a'], array_column($namespace()->where('deleted', null)->get()->toArray(), 'name'));
        $this->assertSame(['a'], array_column($namespace()->where('deleted', '=', null)->get()->toArray(), 'name'));
        $this->assertSame(['b', 'c'], array_column($namespace()->where('deleted', '!=', null)->orderBy('id')->get()->toArray(), 'name'));
        $this->assertSame(['b', 'c'], array_column($namespace()->where('deleted', '<>', null)->orderBy('id')->get()->toArray(), 'name'));
        $this->assertSame(['a'], array_column($namespace()->where(['deleted' => null])->get()->toArray(), 'name'));

        $prepare = $namespace()->where('deleted', '=', null)->buildPrepare();
        $this->assertStringContainsString('deleted IS NULL', $prepare->getSql());
        $this->assertSame([], $prepare->getBindings());
    }

    public function testSqliteAttachedDatabaseSchemaIsReadSeparately(): void
    {
        $connection = $this->newConnection();
        $connection->execute("ATTACH DATABASE ':memory:' AS aux");
        $connection->execute('CREATE TABLE main.users (id INTEGER PRIMARY KEY, only_main TEXT)');
        $connection->execute('CREATE TABLE aux.users (id INTEGER PRIMARY KEY, only_aux TEXT)');
        $connection->execute('CREATE TABLE "weird name" ("id" INTEGER PRIMARY KEY, "col one" TEXT)');

        $this->assertSame(['id', 'only_main'], $connection->getSchemaInfo('users')['fields']);
        $this->assertSame(['id', 'only_aux'], $connection->getSchemaInfo('aux.users')['fields']);
        $this->assertSame(['id', 'only_main'], $connection->getSchemaInfo('users')['fields']);
        $this->assertSame(['id', 'only_aux'], $connection->getSchemaInfo('aux.users')['fields']);
        $this->assertSame(['id', 'col one'], $connection->getSchemaInfo('weird name')['fields']);
    }

    public function testSqliteAutoIncrementOnlyForRowidAlias(): void
    {
        $connection = $this->newConnection();
        $connection->execute("ATTACH DATABASE ':memory:' AS aux");
        $connection->execute('CREATE TABLE t_rowid (id INTEGER PRIMARY KEY, name TEXT)');
        $connection->execute('CREATE TABLE t_auto (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $connection->execute('CREATE TABLE t_wo (id INTEGER PRIMARY KEY, name TEXT) WITHOUT ROWID');
        $connection->execute('CREATE TABLE t_comp (a INTEGER, b INTEGER, PRIMARY KEY (a, b))');
        $connection->execute('CREATE TABLE t_desc (id INTEGER PRIMARY KEY DESC, name TEXT)');
        $connection->execute('CREATE TABLE aux.t_wo (id INTEGER PRIMARY KEY, name TEXT) WITHOUT ROWID');

        $this->assertSame(['id'], $connection->getSchemaInfo('t_rowid')['autoIncr']);
        $this->assertSame(['id'], $connection->getSchemaInfo('t_auto')['autoIncr']);
        $this->assertSame([], $connection->getSchemaInfo('t_wo')['autoIncr']);
        $this->assertSame(['id'], $connection->getSchemaInfo('t_wo')['primaryKey']);
        $this->assertSame([], $connection->getSchemaInfo('t_comp')['autoIncr']);
        $this->assertSame(['a', 'b'], $connection->getSchemaInfo('t_comp')['primaryKey']);
        $this->assertSame([], $connection->getSchemaInfo('t_desc')['autoIncr']);
        $this->assertSame([], $connection->getSchemaInfo('aux.t_wo')['autoIncr']);
    }

    public function testSqlitePrivateMemoryUriCacheIsIsolatedPerConnection(): void
    {
        foreach (['file::memory:?cache=private', 'file:named_private?mode=memory&cache=private'] as $database) {
            $first = $this->newConnectionWithDatabase($database);
            $first->execute('CREATE TABLE shared_name (id INTEGER PRIMARY KEY, only_first TEXT)');
            $second = $this->newConnectionWithDatabase($database);
            $second->execute('CREATE TABLE shared_name (id INTEGER PRIMARY KEY, only_second TEXT)');

            $this->assertSame(['id', 'only_first'], $first->getSchemaInfo('shared_name')['fields'], $database);
            $this->assertSame(['id', 'only_second'], $second->getSchemaInfo('shared_name')['fields'], $database);
            $this->assertSame(['id', 'only_first'], $first->getSchemaInfo('shared_name')['fields'], $database);

            $first->close();
            $second->close();
        }
    }

    public function testSqliteSharedMemoryUriSharesSchema(): void
    {
        $database = 'file:shared_schema_test?mode=memory&cache=shared';
        $first = $this->newConnectionWithDatabase($database);
        $first->execute('CREATE TABLE shared_table (id INTEGER PRIMARY KEY, value TEXT)');
        $first->execute("INSERT INTO shared_table (value) VALUES ('x')");

        $second = $this->newConnectionWithDatabase($database);
        $this->assertSame(['id', 'value'], $second->getSchemaInfo('shared_table')['fields']);
        $this->assertSame('x', $second->query('SELECT value FROM shared_table')->getResultSet()[0]['value'] ?? null);

        $first->close();
        $second->close();
    }

    public function testSqliteSchemaCacheFlushedOnReconnectAndForceRefresh(): void
    {
        $connection = $this->newConnection();
        $connection->execute('CREATE TABLE t_reconnect (id INTEGER PRIMARY KEY, a TEXT)');
        $this->assertSame(['id', 'a'], $connection->getSchemaInfo('t_reconnect')['fields']);

        $connection->close();
        $connection->connect();
        $connection->execute('CREATE TABLE t_reconnect (id INTEGER PRIMARY KEY, b TEXT)');
        $this->assertSame(['id', 'b'], $connection->getSchemaInfo('t_reconnect')['fields']);

        $connection->execute('ALTER TABLE t_reconnect ADD COLUMN c TEXT');
        $this->assertSame(['id', 'b'], $connection->getSchemaInfo('t_reconnect')['fields']);
        $this->assertSame(['id', 'b', 'c'], $connection->getSchemaInfo('t_reconnect', true)['fields']);
    }

    protected function newConnectionWithDatabase(string $database): SqliteConnection
    {
        $connection = new SqliteConnection(['database' => $database]);
        $connection->connect();
        return $connection;
    }

    protected function newConnection(): SqliteConnection
    {
        $connection = new SqliteConnection(['database' => ':memory:']);
        $connection->connect();
        return $connection;
    }

    protected function newQuery(SqliteConnection $connection): Query
    {
        $query = new Query();
        $query->setConnection($connection);
        $query->setBuilder(new SqliteBuilder());
        return $query;
    }
}
