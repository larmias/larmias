<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Larmias\Database\Connections\SqliteConnection;
use Larmias\Database\Query\Builder\SqliteBuilder;
use Larmias\Database\Query\Query;
use Larmias\Testing\TestCase;
use PHPUnit\Framework\Attributes\Group;

use function array_column;
use function array_map;

/**
 * 真实执行的分页用例：内存 SQLite 不依赖外部服务，用来守住 LIMIT / OFFSET 的绑定顺序.
 *
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SqliteQueryTest extends TestCase
{
    /**
     * 分页测试专用表.
     */
    protected const TABLE = 't_sqlite_query';

    protected Query $query;

    protected function setUp(): void
    {
        $this->requireExtension('pdo_sqlite');

        $connection = new SqliteConnection(['database' => ':memory:']);
        $connection->execute('CREATE TABLE ' . self::TABLE . ' (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            score INTEGER NOT NULL DEFAULT 0
        )');
        for ($id = 1; $id <= 5; $id++) {
            $connection->execute('INSERT INTO ' . self::TABLE . ' (name, score) VALUES (?, ?)', ['name' . $id, $id * 10]);
        }

        $this->query = new Query();
        $this->query->setConnection($connection);
        $this->query->setBuilder(new SqliteBuilder());
    }

    public function testLimitWithOffsetReturnsRequestedRows(): void
    {
        $this->assertSame([2, 3], $this->ids($this->rows()->limit(2)->offset(1)->get()));
        $this->assertSame([5], $this->ids($this->rows()->limit(2)->offset(4)->get()));
    }

    public function testPageReturnsRequestedPage(): void
    {
        $this->assertSame([1, 2], $this->ids($this->rows()->page(1, 2)->get()));
        $this->assertSame([3, 4], $this->ids($this->rows()->page(2, 2)->get()));
        $this->assertSame([5], $this->ids($this->rows()->page(3, 2)->get()));
    }

    public function testPaginateReturnsRequestedPage(): void
    {
        $page = $this->rows()->paginate(2, 'page', 2);

        $this->assertSame(5, $page->total());
        $this->assertSame([3, 4], $this->ids($page->items()));
    }

    public function testOffsetWithoutLimitSkipsRows(): void
    {
        $this->assertSame([4, 5], $this->ids($this->rows()->offset(3)->get()));
    }

    public function testLimitWithoutOffset(): void
    {
        $this->assertSame([1, 2], $this->ids($this->rows()->limit(2)->get()));
    }

    public function testInsertGetIdReturnsGeneratedKey(): void
    {
        $this->assertSame(6, (int) $this->query->table(self::TABLE)->insertGetId(['name' => 'name6']));
        $this->assertSame(6, $this->query->table(self::TABLE)->count());
    }

    public function testExplicitKeyIsKeptAsIs(): void
    {
        $this->assertSame(1, $this->query->table(self::TABLE)->insert(['id' => 50, 'name' => 'explicit']));
        $this->assertSame('explicit', $this->query->table(self::TABLE)->where('id', 50)->value('name'));
    }

    protected function rows(): Query
    {
        return $this->query->table(self::TABLE)->where('id', '>', 0)->orderBy('id');
    }

    /**
     * @param iterable $rows
     * @return array<int, int>
     */
    protected function ids(iterable $rows): array
    {
        return array_map('intval', array_column(is_array($rows) ? $rows : iterator_to_array($rows), 'id'));
    }
}
