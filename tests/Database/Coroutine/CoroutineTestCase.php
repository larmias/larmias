<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Coroutine;

use Closure;
use Larmias\Contracts\ConfigInterface;
use Larmias\Database\Connections\Connection;
use LarmiasTest\TestCase as BaseTestCase;
use PDO;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Swoole\Coroutine\WaitGroup;
use Throwable;

use function array_column;
use function array_filter;
use function array_map;
use function array_merge;
use function count;
use function fwrite;
use function is_array;
use function ksort;
use function microtime;
use function sprintf;
use function str_ends_with;
use function uniqid;

use const PHP_EOL;

/**
 * 协程数据库测试基类.
 *
 * 每个用例使用独立的连接代理（连接名唯一、心跳关闭、池参数可控）与只记录不转发的事件分发器，
 * 不与其它测试共享 DbManager；数据准备与落库核对走用例自己的旁观连接，不经过被测连接池.
 */
abstract class CoroutineTestCase extends BaseTestCase
{
    protected const ACCOUNT_TABLE = 't_co_account';

    protected const LOG_TABLE = 't_co_log';

    /**
     * 当前用例使用的驱动：mysql | pgsql | sqlite.
     */
    protected static string $driver = 'mysql';

    /**
     * 旁观连接：准备数据、核对最终落库结果.
     */
    protected ?PDO $observer = null;

    protected ExposedDbProxy $proxy;

    /**
     * @var array<string, ExposedDbProxy>
     */
    protected array $proxies = [];

    /**
     * @var array<string, mixed>
     */
    protected array $connectionConfig = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireEngine('swoole');
        $this->requireExtension('pdo_' . static::$driver);

        /** @var array<string, mixed> $database */
        $database = $this->container()->get(ConfigInterface::class)->get('database', []);
        $connection = $database['connections'][static::$driver] ?? null;
        if (! is_array($connection)) {
            $this->markTestSkipped('tests/App/config/database.php 缺少 ' . static::$driver . ' 连接配置');
        }
        $this->connectionConfig = $connection;

        $this->observer = $this->connectObserver();
        $this->dropTables();
        $this->createTables();
        $this->proxy = $this->makeProxy();
    }

    protected function tearDown(): void
    {
        foreach ($this->proxies as $proxy) {
            $this->closePool($proxy);
        }
        $this->proxies = [];
        CoLogModel::$onCreating = null;

        if ($this->observer !== null) {
            try {
                $this->dropTables();
            } catch (Throwable) {
            }
            $this->observer = null;
        }

        parent::tearDown();
    }

    /**
     * 测试入口下 PHPUnit 本身不在协程里，每次 runInCoroutine() 都是一个独立的协程运行时；
     * 协程内创建的 PDO 与协程通道必须在运行时结束前关闭，否则 Windows 下析构会段错误.
     * @throws Throwable
     */
    protected function runInCoroutine(callable $callback): mixed
    {
        return parent::runInCoroutine(function () use ($callback): mixed {
            try {
                return $callback();
            } finally {
                foreach ($this->proxies as $proxy) {
                    $this->closePool($proxy);
                }
            }
        });
    }

    /**
     * 创建独立的连接代理：连接名唯一、心跳关闭、池参数由用例指定.
     * @param array<string, mixed> $overrides
     */
    protected function makeProxy(array $overrides = []): ExposedDbProxy
    {
        $config = array_merge($this->connectionConfig, $overrides);
        $config['name'] = 'co_' . static::$driver . '_' . uniqid();
        $config['pool'] = array_merge([
            'min_active' => 0,
            'max_active' => 10,
            'wait_timeout' => 0.5,
            'heartbeat' => 0.0,
            'max_idle_time' => 60.0,
            'max_lifetime' => 0.0,
        ], $overrides['pool'] ?? []);

        $proxy = new ExposedDbProxy($this->container(), $config);
        $proxy->recorder = new RecordingDispatcher();
        $proxy->setEventDispatcher($proxy->recorder);

        $this->proxies[$config['name']] = $proxy;
        return $proxy;
    }

    /**
     * 所有 worker 协程创建完毕后同时放行，异常收集后由调用方断言.
     *
     * 完成信号在最先注册的 defer 里发出：defer 是 LIFO 的，它晚于协程内注册的其它 defer
     * （例如事务兜底回滚），而 WaitGroup::done() 会在内部立刻切回等待方，
     * 用 finally 发信号会让断言跑在协程收尾之前.
     * @param callable(int): mixed $worker
     * @return array<int, array{cid: int, result: mixed, error: ?Throwable}>
     */
    protected function runConcurrently(int $count, callable $worker, float $timeout = 20.0): array
    {
        $gate = new Channel($count);
        $group = new WaitGroup();
        $results = [];

        for ($i = 0; $i < $count; ++$i) {
            $group->add();
            Coroutine::create(function () use ($i, $worker, &$results, $group, $gate): void {
                $cid = Coroutine::getCid();
                Coroutine::defer(static function () use ($group): void {
                    $group->done();
                });
                try {
                    $gate->pop(5);
                    $results[$i] = ['cid' => $cid, 'result' => $worker($i), 'error' => null];
                } catch (Throwable $e) {
                    $results[$i] = ['cid' => $cid, 'result' => null, 'error' => $e];
                }
            });
        }

        for ($i = 0; $i < $count; ++$i) {
            $gate->push(true);
        }
        $gate->close();

        $group->wait($timeout);
        ksort($results);
        return $results;
    }

    /**
     * 并发结果里的异常摘要.
     * @param array<int, array{cid: int, result: mixed, error: ?Throwable}> $results
     * @return array<int, string>
     */
    protected function errorsOf(array $results): array
    {
        $errors = [];
        foreach ($results as $i => $item) {
            if ($item['error'] !== null) {
                $errors[$i] = $item['error']::class . ': ' . $item['error']->getMessage();
            }
        }
        return $errors;
    }

    /**
     * 池内每条创建过的连接都已归还，且总数不超过 max_active.
     */
    protected function assertPoolBalanced(ExposedDbProxy $proxy, string $message = ''): void
    {
        $pool = $proxy->dbPool();
        $created = $pool->getConnectionCount();
        $idle = $pool->getIdleCount();
        $prefix = $message !== '' ? $message . '：' : '';
        $this->assertSame($created, $idle, sprintf('%s池内共 %d 条连接，空闲 %d 条，有连接借出后没有归还', $prefix, $created, $idle));
        $this->assertLessThanOrEqual((int) ($proxy->poolOptions()['max_active'] ?? 10), $created, $prefix . '创建的连接数超过 max_active');
    }

    /**
     * 当前协程上下文里没有残留的事务与连接.
     */
    protected function assertContextClean(ExposedDbProxy $proxy): void
    {
        $this->assertFalse($proxy->hasActiveTransaction(), '当前协程仍处于事务中');
        $this->assertFalse($proxy->dbContext()->has($proxy->getContextKey()), '上下文里残留了事务连接');
        $this->assertFalse($proxy->dbContext()->has($proxy->getTransactionContextKey()), '上下文里残留了事务对象');
    }

    /**
     * 当前协程触发过的事务事件次数.
     * @return array<string, int>
     */
    protected function eventCounts(ExposedDbProxy $proxy, int $cid): array
    {
        return $proxy->recorder->eventCountsOf($cid);
    }

    /**
     * 捕获回调抛出的异常消息，没抛出时返回空串.
     */
    protected function captureMessage(callable $callback): string
    {
        try {
            $callback();
        } catch (Throwable $e) {
            return $e::class . ': ' . $e->getMessage();
        }
        return '';
    }

    /**
     * 事务连接的真实事务状态（直接读上下文里的连接对象，不经过代理的活跃性检查）.
     * 上下文里没有事务连接时返回 null.
     */
    protected function physicalInTransaction(ExposedDbProxy $proxy): ?bool
    {
        $connection = $proxy->dbContext()->get($proxy->getContextKey());
        return $connection instanceof Connection ? $connection->inTransaction() : null;
    }

    /**
     * 强制让出执行权，制造协程交错.
     */
    protected function pause(float $seconds = 0.01): void
    {
        Coroutine::sleep($seconds);
    }

    /**
     * 两方握手用的通道：各方 push 自己的、pop 对方的，保证双方都已持锁再继续.
     * @return array{0: Channel, 1: Channel}
     */
    protected function handshake(): array
    {
        return [new Channel(1), new Channel(1)];
    }

    /**
     * 输出一条观察记录，供报告引用.
     */
    protected function note(string $message): void
    {
        fwrite(STDOUT, '[observe] ' . $message . PHP_EOL);
    }

    /**
     * 准备账户行.
     */
    protected function seedAccounts(int $count, int $balance = 100): void
    {
        $statement = $this->observer->prepare('INSERT INTO ' . self::ACCOUNT_TABLE . ' (id, worker, balance) VALUES (?, 0, ?)');
        for ($i = 1; $i <= $count; ++$i) {
            $statement->execute([$i, $balance]);
        }
    }

    /**
     * 准备日志行.
     */
    protected function seedLogs(int $count): void
    {
        $statement = $this->observer->prepare('INSERT INTO ' . self::LOG_TABLE . ' (worker, mark) VALUES (?, ?)');
        for ($i = 0; $i < $count; ++$i) {
            $statement->execute([$i, 'seed-' . $i]);
        }
    }

    /**
     * 旁观连接看到的全部余额.
     * @return array<int, int>
     */
    protected function balances(): array
    {
        $rows = $this->observer->query('SELECT id, balance FROM ' . self::ACCOUNT_TABLE . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        return array_map('intval', array_column($rows, 'balance', 'id'));
    }

    /**
     * 旁观连接看到的全部日志标记.
     * @return array<int, string>
     */
    protected function marks(): array
    {
        return array_column($this->observer->query('SELECT mark FROM ' . self::LOG_TABLE . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'mark');
    }

    /**
     * 通过代理读取余额（事务内走事务连接，事务外临时借用）.
     */
    protected function balanceOf(ExposedDbProxy $proxy, int $id): int
    {
        return (int) $proxy->query('SELECT balance FROM ' . self::ACCOUNT_TABLE . ' WHERE id = ?', [$id])->getResultSet()[0]['balance'];
    }

    protected function insertLog(ExposedDbProxy $proxy, int $worker, string $mark): void
    {
        $proxy->execute('INSERT INTO ' . self::LOG_TABLE . ' (worker, mark) VALUES (?, ?)', [$worker, $mark]);
    }

    /**
     * 当前语句落在的物理连接 id（只在事务内或 max_active=1 时有意义）.
     */
    protected function connectionId(ExposedDbProxy $proxy): int
    {
        $sql = static::$driver === 'pgsql' ? 'SELECT pg_backend_pid() AS id' : 'SELECT CONNECTION_ID() AS id';
        return (int) $proxy->query($sql)->getResultSet()[0]['id'];
    }

    protected function closePool(ExposedDbProxy $proxy): void
    {
        $pool = $proxy->dbPool();
        $pool->close();
        if (Coroutine::getCid() > 0) {
            // close() 在协程内会把回收连接的工作交给新协程，让出一次让它跑完
            $this->pause(0.02);
            if ($pool->getIdleCount() !== 0) {
                $this->note(sprintf('连接池关闭后仍有 %d 条空闲连接', $pool->getIdleCount()));
            }
        }
    }

    protected function connectObserver(): PDO
    {
        $config = $this->connectionConfig;
        if (static::$driver === 'sqlite') {
            return new PDO('sqlite::memory:');
        }

        $dsn = match (static::$driver) {
            'pgsql' => sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']),
            default => sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $config['host'], $config['port'], $config['database']),
        };

        try {
            return new PDO($dsn, (string) $config['username'], (string) $config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (Throwable $e) {
            $this->markTestSkipped(static::$driver . ' 不可用：' . $e->getMessage());
        }
    }

    protected function createTables(): void
    {
        if (static::$driver === 'sqlite') {
            // 内存库没有可供旁观连接访问的持久表，用例自己建表
            return;
        }

        $ddl = match (static::$driver) {
            'pgsql' => [
                'CREATE TABLE ' . self::ACCOUNT_TABLE . ' (id INTEGER PRIMARY KEY, worker INTEGER NOT NULL DEFAULT 0, balance INTEGER NOT NULL DEFAULT 0)',
                'CREATE TABLE ' . self::LOG_TABLE . ' (id SERIAL PRIMARY KEY, worker INTEGER NOT NULL DEFAULT 0, mark VARCHAR(40) NOT NULL DEFAULT \'\')',
            ],
            default => [
                'CREATE TABLE ' . self::ACCOUNT_TABLE . ' (id INT UNSIGNED NOT NULL, worker INT NOT NULL DEFAULT 0, balance INT NOT NULL DEFAULT 0, PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
                'CREATE TABLE ' . self::LOG_TABLE . ' (id INT UNSIGNED NOT NULL AUTO_INCREMENT, worker INT NOT NULL DEFAULT 0, mark VARCHAR(40) NOT NULL DEFAULT \'\', PRIMARY KEY (id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
            ],
        };
        foreach ($ddl as $sql) {
            $this->observer->exec($sql);
        }
    }

    protected function dropTables(): void
    {
        if (static::$driver === 'sqlite') {
            return;
        }

        foreach ([self::LOG_TABLE, self::ACCOUNT_TABLE] as $table) {
            $this->observer->exec('DROP TABLE IF EXISTS ' . $table);
        }
    }

    /**
     * 在独立协程里执行并在当前协程等待结果；结果在最先注册的 defer 里送回，保证晚于子协程内的其它 defer.
     * @return array{cid: int, result: mixed, error: ?Throwable, seconds: float, timed_out: bool}
     */
    protected function runInChild(Closure $callback, float $timeout = 10.0): array
    {
        $channel = new Channel(1);
        $started = microtime(true);
        $cid = Coroutine::create(static function () use ($callback, $channel): void {
            $outcome = null;
            Coroutine::defer(static function () use ($channel, &$outcome): void {
                $channel->push($outcome);
            });
            try {
                $outcome = ['result' => $callback(), 'error' => null];
            } catch (Throwable $e) {
                $outcome = ['result' => null, 'error' => $e];
            }
        });
        $outcome = $channel->pop($timeout);
        return [
            'cid' => $cid,
            'result' => is_array($outcome) ? $outcome['result'] : null,
            'error' => is_array($outcome) ? $outcome['error'] : null,
            'seconds' => microtime(true) - $started,
            'timed_out' => ! is_array($outcome),
        ];
    }

    /**
     * 指定协程准备过的语句次数（每次重试都会重新 prepare）.
     */
    protected function statementAttemptsOf(ExposedDbProxy $proxy, int $cid): int
    {
        return count(array_filter($proxy->recorder->records, static fn (array $record): bool => $record['cid'] === $cid && str_ends_with($record['event'], 'StatementPrepared')));
    }
}
