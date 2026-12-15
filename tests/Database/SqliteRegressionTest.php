<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Larmias\Contracts\ContainerInterface;
use Larmias\Database\Connections\SqliteConnection;
use Larmias\Database\DbManager;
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
