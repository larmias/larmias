<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Agent;

use Larmias\Ai\Agent\Memory\StoreFactory;
use Larmias\Config\Config;
use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Database\Contracts\DbManagerInterface;
use Larmias\Database\DbManager;
use Larmias\Di\Container;
use Larmias\Engine\Coroutine\ChannelFactory;
use Larmias\Engine\WorkerMan\Coroutine;
use Larmias\Engine\WorkerMan\Coroutine\Channel;
use Larmias\Event\EventDispatcher;
use Larmias\Event\ListenerProvider;
use LarmiasTest\Ai\Fixtures\ArrayContext;
use LarmiasTest\Ai\Fixtures\NullTimer;
use NeuronAI\Chat\Messages\UserMessage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function array_column;
use function bin2hex;
use function defined;
use function explode;
use function file_get_contents;
use function is_file;
use function random_bytes;
use function sort;
use function sys_get_temp_dir;
use function trim;
use function unlink;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class DatabaseThreadIndexTest extends TestCase
{
    /**
     * @var array<int, string>
     */
    protected array $files = [];

    /**
     * @var array<int, DbManager>
     */
    protected array $dbs = [];

    protected function tearDown(): void
    {
        foreach ($this->dbs as $db) {
            $db->connection()->close();
        }

        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->files = [];
        $this->dbs = [];
    }

    public function testAllAggregatesThreadsFromMessages(): void
    {
        $factory = $this->factory();
        $store = $factory->make('history');

        $store->append('thread-a', new UserMessage('a'));
        $store->append('thread-b', new UserMessage('b'));

        $threads = $factory->index('history')->all();
        $ids = array_column($threads, 'id');
        sort($ids);

        self::assertSame(['thread-a', 'thread-b'], $ids);
        self::assertGreaterThan(0, $threads[0]['updated_at']);
    }

    public function testThreadsAreIsolatedPerAgent(): void
    {
        $factory = $this->factory();

        $factory->make('history', 'support')->append('thread-a', new UserMessage('a'));
        $factory->make('history', 'sales')->append('thread-b', new UserMessage('b'));

        self::assertSame(['thread-a'], array_column($factory->index('history', 'support')->all(), 'id'));
        self::assertSame(['thread-b'], array_column($factory->index('history', 'sales')->all(), 'id'));
        self::assertCount(1, $factory->make('history', 'support')->loadAll('thread-a'));
        self::assertCount(0, $factory->make('history', 'sales')->loadAll('thread-a'));
    }

    protected function factory(): StoreFactory
    {
        $dir = defined('LARMIAS_RUNTIME_PATH') ? LARMIAS_RUNTIME_PATH : sys_get_temp_dir();
        $file = $dir . '/larmias-ai-threads-' . bin2hex(random_bytes(6)) . '.db';
        $this->files[] = $file;
        $container = new Container();
        $container->bind(ContextInterface::class, new ArrayContext());
        $container->bind(TimerInterface::class, new NullTimer());
        $container->bind(ChannelFactoryInterface::class, ChannelFactory::class);
        $container->bind(CoroutineInterface::class, new Coroutine());

        ChannelFactory::setDriver(Channel::class);

        $db = new DbManager($container, [
            'default' => 'sqlite',
            'connections' => [
                'sqlite' => ['type' => 'sqlite', 'database' => $file, 'prefix' => ''],
            ],
        ]);
        $this->dbs[] = $db;
        $db->setEventDispatcher(new EventDispatcher(new ListenerProvider()));

        $schema = (string) file_get_contents(dirname(__DIR__, 3) . '/src/ai/publish/sql/ai_chat_messages.sqlite.sql');

        foreach (explode(';', $schema) as $sql) {
            $sql = trim($sql);

            if ($sql !== '') {
                $db->connection()->execute($sql);
            }
        }

        $container->bind(DbManagerInterface::class, $db);

        return new StoreFactory($container, new Config(['ai' => ['memory' => ['stores' => [
            'history' => ['driver' => 'database'],
        ]]]]));
    }
}
