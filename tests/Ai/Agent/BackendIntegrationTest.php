<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Agent;

use Larmias\Ai\Agent\Memory\CacheMessageStore;
use Larmias\Ai\Agent\Persistence\CachePersistence;
use Larmias\Cache\Cache;
use Larmias\Cache\Driver\File;
use Larmias\Di\Container;
use Larmias\Support\FileSystem;
use NeuronAI\Chat\Messages\UserMessage;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Redis;

use function is_dir;
use function mkdir;
use function proc_open;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class BackendIntegrationTest extends TestCase
{
    public function testFileWorkersCompeteForSameVersionAndMessage(): void
    {
        $dir = LARMIAS_RUNTIME_PATH . '/cas-workers';

        // 上一轮运行留下的控制记录会让 initializeIfAbsent 失败，4 个 worker 全部抢不到锁
        if (is_dir($dir)) {
            (new FileSystem())->deleteDirectory($dir);
        }

        mkdir($dir, 0775, true);

        $processes = [];
        $flow = new CachePersistence(new Cache(new File(new Container(), ['path' => $dir])));
        $flow->initializeIfAbsent('flow', 'control', 'initial');
        for ($i = 0; $i < 4; ++$i) {
            $proc = proc_open(
                [PHP_BINARY, __DIR__ . '/../fixtures/cache_worker.php', $dir, (string) $i],
                [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes
            );
            $processes[] = [$proc, $pipes[1]];
        }
        $winners = 0;
        foreach ($processes as [$proc, $output]) {
            $result = stream_get_contents($output);
            fclose($output);
            self::assertSame(0, proc_close($proc), $result);
            $winners += (int) $result;
        }
        self::assertSame(1, $winners);
        $history = new CacheMessageStore(new Cache(new File(new Container(), ['path' => $dir])));
        self::assertCount(5, $history->loadAll('thread'));
    }

    public function testRedisConditionalWritesAndDuplicateMessage(): void
    {
        if (! getenv('LARMIAS_AI_REDIS_PORT')) {
            self::markTestSkipped('Set LARMIAS_AI_REDIS_PORT to enable the Redis integration test.');
        }
        $redis = new Redis();
        $redis->connect('127.0.0.1', (int) getenv('LARMIAS_AI_REDIS_PORT'));
        $prefix = 'ai-test-' . bin2hex(random_bytes(8));
        $cache = new Cache(new \Larmias\Cache\Driver\Redis(new Container(), [
            'handler' => static fn () => $redis, 'prefix' => $prefix,
        ]));
        $flow = new CachePersistence($cache);
        self::assertTrue($flow->initializeIfAbsent('run', 'version', 'old'));
        self::assertTrue($flow->writeIfUnchanged('run', 'version', 'old', ['version' => 'new']));
        self::assertFalse($flow->deleteIfUnchanged('run', 'version', 'old'));
        self::assertTrue($flow->deleteIfUnchanged('run', 'version', 'new'));
        $history = new CacheMessageStore($cache, ['ttl' => 60]);
        $message = new UserMessage('hello');
        $history->append('thread', $message);
        $history->append('thread', $message);
        self::assertCount(1, $history->loadAll('thread'));
        $history->clear('thread');
    }

    public function testMysqlSchemaSeparatesCaseSensitiveThreads(): void
    {
        if (! getenv('LARMIAS_AI_MYSQL_DSN')) {
            self::markTestSkipped('Set LARMIAS_AI_MYSQL_DSN to enable the MySQL integration test.');
        }
        $db = new PDO(
            getenv('LARMIAS_AI_MYSQL_DSN'),
            getenv('LARMIAS_AI_MYSQL_USER') ?: 'root',
            getenv('LARMIAS_AI_MYSQL_PASSWORD') ?: '',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $sql = dirname(__DIR__, 3) . '/src/ai/publish/sql/';
        $schema = file_get_contents($sql . 'ai_chat_messages.mysql.sql');
        $table = 'ai_test_' . bin2hex(random_bytes(8));
        $schema = str_replace(
            ['CREATE TABLE', 'ai_chat_messages'],
            ['CREATE TEMPORARY TABLE', $table],
            $schema
        );
        $db->exec($schema);
        $insert = "INSERT INTO {$table} (thread_id,message_id,role,payload,created_at) VALUES (?,?,'user','{}',0)";
        $db->prepare($insert)->execute(['ThreadA', 'msgA']);
        $db->prepare($insert)->execute(['threada', 'msgA']);
        $db->prepare($insert)->execute(['ThreadA', 'msga']);
        self::assertSame(2, (int) $db->query("SELECT COUNT(*) FROM {$table} WHERE thread_id='ThreadA'")->fetchColumn());
        $db->exec("DELETE FROM {$table} WHERE thread_id='ThreadA'");
        self::assertSame('threada', $db->query("SELECT thread_id FROM {$table}")->fetchColumn());
    }
}
