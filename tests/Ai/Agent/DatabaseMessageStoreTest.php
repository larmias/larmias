<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Agent;

use Larmias\Ai\Agent\Memory\MessageUsageStoreInterface;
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
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Usage;
use NeuronAI\Chat\Messages\UserMessage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function defined;
use function explode;
use function file_get_contents;
use function is_file;
use function random_bytes;
use function sys_get_temp_dir;
use function trim;
use function unlink;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class DatabaseMessageStoreTest extends TestCase
{
    use StoreContract;

    protected ?string $file = null;

    protected ?DbManager $db = null;

    protected function tearDown(): void
    {
        $this->db?->connection()->close();

        if ($this->file !== null && is_file($this->file)) {
            unlink($this->file);
        }

        $this->file = null;
        $this->db = null;
    }

    public function testUsageAggregatesMessagesIncludingArchived(): void
    {
        $store = $this->store();
        self::assertInstanceOf(MessageUsageStoreInterface::class, $store);

        $store->append('usage', new UserMessage('hello'));
        $store->append('usage', (new AssistantMessage('a'))->setUsage(new Usage(10, 5, 2, 1)));
        $store->append('usage', (new AssistantMessage('b'))->setUsage(new Usage(7, 3, 1, 0)));
        $store->archive('usage', 1);

        self::assertSame([
            'input' => 17,
            'output' => 8,
            'cached' => 3,
            'reasoning' => 1,
            'total' => 25,
            'messages' => 3,
        ], $store->usage('usage'));
    }

    protected function store(): MessageStoreInterface
    {
        $dir = defined('LARMIAS_RUNTIME_PATH') ? LARMIAS_RUNTIME_PATH : sys_get_temp_dir();
        $file = $dir . '/larmias-ai-' . bin2hex(random_bytes(6)) . '.db';
        $this->file = $file;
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
        $this->db = $db;
        $db->setEventDispatcher(new EventDispatcher(new ListenerProvider()));

        $schema = (string) file_get_contents(dirname(__DIR__, 3) . '/src/ai/publish/sql/ai_chat_messages.sqlite.sql');

        foreach (explode(';', $schema) as $sql) {
            $sql = trim($sql);

            if ($sql !== '') {
                $db->connection()->execute($sql);
            }
        }

        $container->bind(DbManagerInterface::class, $db);
        $config = new Config(['ai' => ['memory' => ['stores' => [
            'history' => ['driver' => 'database'],
        ]]]]);
        return (new StoreFactory($container, $config))->make('history');
    }
}
