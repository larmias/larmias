<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Larmias\Contracts\ConfigInterface;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Contracts\DbManagerInterface;
use Larmias\Database\DbManager;
use Larmias\Database\Exceptions\QueryException;
use Larmias\Database\Model;
use Larmias\Database\Query\Query;
use PHPUnit\Framework\Attributes\Group;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function extension_loaded;
use function getenv;

/**
 * 通过连接池在 PostgreSQL 上真实执行查询构造器的用例.
 *
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class PgsqlQueryTest extends TestCase
{
    /**
     * 查询测试专用表.
     */
    protected const TABLE = 't_pgsql_query_test';

    protected DbManager $manager;

    protected function setUp(): void
    {
        $database = getenv('DB_PGSQL_DATABASE');

        if (!extension_loaded('pdo_pgsql') || $database === false || $database === '') {
            $this->markTestSkipped('pdo_pgsql 未加载或未配置 DB_PGSQL_DATABASE');
        }

        parent::setUp();

        // 连接池心跳是 Swoole 定时器，会让 Swoole\Coroutine\run() 无法退出，这里使用关闭心跳的独立连接池
        $container = $this->container();
        $config = $container->get(ConfigInterface::class)->get('database', []);
        $config['default'] = 'pgsql';
        foreach ($config['connections'] ?? [] as $name => $connection) {
            $config['connections'][$name]['pool']['heartbeat'] = 0.0;
        }

        $this->manager = new DbManager($container, $config);
        $this->manager->setEventDispatcher($container->get(EventDispatcherInterface::class));

        // 在协程外预热连接池
        $query = $this->newQuery();
        $query->execute('DROP TABLE IF EXISTS ' . self::TABLE);
        $query->execute('CREATE TABLE ' . self::TABLE . ' (
            id serial PRIMARY KEY,
            name varchar(50) NOT NULL,
            score integer NOT NULL DEFAULT 0,
            flag boolean NOT NULL DEFAULT false,
            create_time timestamp without time zone DEFAULT NULL
        )');
        $query->table(self::TABLE)->insertAll([
            ['name' => 'first', 'score' => 10],
            ['name' => 'second', 'score' => 20],
            ['name' => 'third', 'score' => 30],
            ['name' => 'fourth', 'score' => 40],
            ['name' => 'fifth', 'score' => 50],
        ]);
    }

    protected function tearDown(): void
    {
        try {
            $this->newQuery()->execute('DROP TABLE IF EXISTS ' . self::TABLE);
            $this->newQuery()->execute('DROP TABLE IF EXISTS ' . self::TABLE . '_code');
        } catch (Throwable) {
        }

        parent::tearDown();
    }

    public function testLimitOffsetAndPageReturnRequestedRows(): void
    {
        $this->runInCoroutine(function () {
            $this->assertSame([2, 3], $this->ids($this->rows()->limit(2)->offset(1)->get()->toArray()));
            $this->assertSame([3, 4], $this->ids($this->rows()->page(2, 2)->get()->toArray()));
            $this->assertSame([4, 5], $this->ids($this->rows()->offset(3)->get()->toArray()));

            $page = $this->rows()->paginate(2, 'page', 3);
            $this->assertSame(5, $page->total());
            $this->assertSame([5], $this->ids($page->items()));
        });
    }

    public function testUpdateWithLimitAndOffsetUpdatesRequestedRows(): void
    {
        $this->runInCoroutine(function () {
            $affected = $this->rows()->limit(2)->offset(1)->update(['score' => 1]);

            $this->assertSame(2, $affected);
            $this->assertSame(
                [2, 3],
                $this->ids($this->newQuery()->table(self::TABLE)->where('score', 1)->orderBy('id')->get()->toArray())
            );
        });
    }

    public function testLocks(): void
    {
        $this->runInCoroutine(function () {
            // 普通的加锁查询与分页可以正常执行
            $this->manager->connection()->transaction(function () {
                $this->assertSame([1, 2], $this->ids($this->rows()->limit(2)->lockForUpdate()->get()->toArray()));
                $this->assertSame(5, $this->rows()->lockForUpdate()->paginate(2, 'page', 1)->total());
            });

            // 行锁不能与聚合、分组同用，直接拒绝而不是生成无法执行的语句
            $attempts = [
                fn() => $this->newQuery()->table(self::TABLE)->lockForUpdate()->count(),
                fn() => $this->rows()->groupBy('flag')->lockForUpdate()->get(),
            ];

            foreach ($attempts as $attempt) {
                try {
                    $attempt();
                    $this->fail('PostgreSQL 不允许行锁与聚合、分组同用');
                } catch (QueryException $e) {
                    $this->assertStringContainsString('FOR UPDATE', $e->getMessage());
                }
            }
        });
    }

    public function testGeneratedIdsContinueAfterExplicitIds(): void
    {
        $this->runInCoroutine(function () {
            $this->assertSame(500, (int)$this->table()->insertGetId(['id' => 500, 'name' => 'explicit']));
            $this->assertSame(501, (int)$this->table()->insertGetId(['name' => 'generated']));

            $this->table()->insert(['id' => 600, 'name' => 'explicit']);
            $this->assertSame(601, (int)$this->table()->insertGetId(['name' => 'generated']));

            $this->table()->insertAll([
                ['id' => 700, 'name' => 'explicit'],
                ['id' => 701, 'name' => 'explicit'],
            ]);
            $this->assertSame(702, (int)$this->table()->insertGetId(['name' => 'generated']));

            // 显式写入较小的 id 不会把序列回退
            $this->table()->where('id', 1)->delete();
            $this->table()->insert(['id' => 1, 'name' => 'explicit']);
            $this->assertSame(703, (int)$this->table()->insertGetId(['name' => 'generated']));
        });
    }

    public function testInsertGetIdReturnsWrittenKey(): void
    {
        $this->runInCoroutine(function () {
            $id = $this->table()->insertGetId(['name' => 'generated']);

            $this->assertSame((string)$id, (string)$this->table()->where('name', 'generated')->value('id'));
            $this->assertSame('500', $this->table()->insertGetId(['id' => 500, 'name' => 'explicit']));

            // 没有 RETURNING 的写入拿不到本次主键，而不是会话里旧的序列值
            $result = $this->manager->connection()->execute(
                'INSERT INTO ' . self::TABLE . ' (name) VALUES (?)',
                ['plain']
            );
            $this->assertSame(1, $result->getRowCount());
            $this->assertNull($result->getInsertId());
        });
    }

    public function testPrimaryKeyWithoutSequenceIsLeftAlone(): void
    {
        $table = self::TABLE . '_code';

        $this->runInCoroutine(function () use ($table) {
            $this->newQuery()->execute('CREATE TABLE ' . $table . ' (code varchar(40) PRIMARY KEY, name text NOT NULL)');

            $this->assertSame(1, $this->newQuery()->table($table)->insert(['code' => 'a', 'name' => 'first']));
            $this->assertSame(
                'b',
                $this->newQuery()->table($table)->setPrimaryKey('code')->insertGetId(['code' => 'b', 'name' => 'second'])
            );
            $this->assertSame(
                1,
                $this->newQuery()->table($table)->setPrimaryKey('code')->insertAll([['code' => 'c', 'name' => 'third']])
            );
            $this->assertSame(3, $this->newQuery()->table($table)->count());
        });
    }

    public function testModelGeneratedIdsContinueAfterExplicitIds(): void
    {
        $manager = $this->manager;

        $this->runInCoroutine(function () use ($manager) {
            // 表只存在于 PostgreSQL：表结构和读写都走当前用例的连接管理器
            $class = new class($manager) extends Model {
                protected ?string $table = 't_pgsql_query_test';

                public function __construct(private DbManagerInterface $testManager, array $data = [])
                {
                    parent::__construct($data);
                }

                public function getConnection(): ConnectionInterface
                {
                    return $this->testManager->connection($this->connection);
                }
            };
            $class = $class::class;
            // 构造函数里带主键的模型会被视为已存在的记录，显式指定主键新增要走 save($data)
            $explicit = new $class($manager);
            $explicit->save(['id' => 800, 'name' => 'explicit']);
            $this->assertTrue($explicit->isExists());
            $this->assertSame('explicit', $this->table()->where('id', 800)->value('name'));

            $generated = new $class($manager, ['name' => 'generated']);
            $generated->save();

            $this->assertSame(801, $generated->id);
            $this->assertSame(802, (int)$this->table()->insertGetId(['name' => 'after model']));
        });
    }

    public function testModelWithoutIncrementingKeyIsLeftAlone(): void
    {
        $table = self::TABLE . '_code';
        $manager = $this->manager;

        $this->runInCoroutine(function () use ($table, $manager) {
            $this->newQuery()->execute('CREATE TABLE ' . $table . ' (
                code varchar(40) PRIMARY KEY,
                name text NOT NULL,
                create_time timestamp without time zone DEFAULT NULL
            )');

            $class = new class($manager) extends Model {
                protected ?string $table = 't_pgsql_query_test_code';

                protected string $primaryKey = 'code';

                protected bool $incrementing = false;

                public function __construct(private DbManagerInterface $testManager, array $data = [])
                {
                    parent::__construct($data);
                }

                public function getConnection(): ConnectionInterface
                {
                    return $this->testManager->connection($this->connection);
                }

                public function generateUniqueId(): string
                {
                    return 'code-' . bin2hex(random_bytes(4));
                }
            };

            $class = $class::class;

            $first = new $class($manager, ['name' => 'first']);
            $first->save();
            $second = new $class($manager, ['name' => 'second']);
            $second->save();

            $this->assertSame(2, $this->newQuery()->table($table)->count());
            $this->assertNotSame($first->code, $second->code);
        });
    }

    public function testWhereInOnBooleanColumn(): void
    {
        $this->runInCoroutine(function () {
            $this->newQuery()->table(self::TABLE)->where('id', '<=', 2)->update(['flag' => true]);

            // 整数列表走绑定，布尔列才能与参数比较
            $this->assertSame([1, 2, 3, 4, 5], $this->ids($this->rows()->whereIn('flag', [0, 1])->get()->toArray()));
            $this->assertSame([1, 2], $this->ids($this->rows()->whereIn('flag', [1])->get()->toArray()));
        });
    }

    protected function table(): Query
    {
        return $this->newQuery()->table(self::TABLE);
    }

    protected function rows(): Query
    {
        return $this->table()->where('id', '>', 0)->orderBy('id');
    }

    /**
     * @param iterable $rows
     * @return array<int, int>
     */
    protected function ids(iterable $rows): array
    {
        $rows = is_array($rows) ? $rows : iterator_to_array($rows);

        return array_map('intval', array_column($rows, 'id'));
    }
}
