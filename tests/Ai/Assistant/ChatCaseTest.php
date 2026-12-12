<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant;

use Closure;
use Larmias\Ai\Agent\Contracts\AgentManagerInterface;
use Larmias\Ai\Agent\Memory\CacheMessageStore;
use Larmias\Ai\Agent\Memory\StoreFactory;
use Larmias\Ai\Providers\AiServiceProvider;
use Larmias\Cache\Cache;
use Larmias\Cache\Contracts\CacheManagerInterface;
use Larmias\Cache\Driver\Memory;
use Larmias\Cache\Providers\CacheServiceProvider;
use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Di\Container;
use Larmias\Event\EventDispatcher;
use Larmias\Event\ListenerProvider;
use LarmiasTest\Ai\Assistant\Agent\ChatAgent;
use LarmiasTest\Ai\Assistant\Support\ChatHistory;
use LarmiasTest\Ai\Assistant\Support\DemoConfig;
use LarmiasTest\Ai\Assistant\Support\MockProvider;
use LarmiasTest\Ai\Assistant\Support\ThreadIndex;
use LarmiasTest\Ai\Assistant\Tools\CalcTool;
use LarmiasTest\Ai\Assistant\Tools\ClockTool;
use LarmiasTest\TestCase;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Providers\OpenAILike;
use PHPUnit\Framework\Attributes\Group;
use Psr\EventDispatcher\EventDispatcherInterface;

#[Group('unit')]
/**
 * 案例的离线测试：工具、配置装配与会话存储，均不发起真实模型请求。
 *
 * @internal
 * @coversNothing
 */
class ChatCaseTest extends TestCase
{
    private string $storage;

    private Container $testContainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->testContainer = new Container();
        $container = $this->testContainer;
        $container->bind(ConfigInterface::class, new Config([]));
        $container->bind(EventDispatcherInterface::class, new EventDispatcher(new ListenerProvider()));
        $this->storage = LARMIAS_RUNTIME_PATH . '/assistant-test-' . bin2hex(random_bytes(6));

        // 单测不启动引擎，这里补上案例依赖的服务提供者
        if (! $container->has(AgentManagerInterface::class)) {
            (new AiServiceProvider($container))->register();
        }

        if (! $container->has(CacheManagerInterface::class)) {
            (new CacheServiceProvider($container))->register();
        }

        DemoConfig::register($container, $this->storage);
    }

    public function testCalcToolEvaluatesExpression(): void
    {
        $tool = new CalcTool();

        $this->assertSame('(128 + 72) * 3 = 600', $tool('(128 + 72) * 3'));
        $this->assertSame('10 / 4 = 2.5', $tool('10 / 4'));
        $this->assertSame('-(2 + 4) = -6', $tool('-(2 + 4)'));
    }

    public function testCalcToolRejectsUnsafeInput(): void
    {
        $tool = new CalcTool();

        $this->assertStringContainsString('表达式无效', $tool('system("rm -rf /")'));
        $this->assertStringContainsString('表达式无效', $tool('1a + 2'));
        $this->assertStringContainsString('计算失败', $tool('1 + * 2'));
    }

    public function testClockToolFallsBackToDefaultTimezone(): void
    {
        $tool = new ClockTool();

        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}（Asia\/Shanghai）$/u',
            $tool('Not/AZone')
        );
    }

    public function testAssistantIsAssembledFromCaseConfig(): void
    {
        $agent = $this->manager()->make(DemoConfig::AGENT, 'case-thread');

        $this->assertInstanceOf(ChatAgent::class, $agent);
        $this->assertSame('case-thread', $agent->getThreadId());
        $this->assertInstanceOf(
            DemoConfig::isMock() ? MockProvider::class : OpenAILike::class,
            $agent->getProvider()
        );

        $tools = $agent->getTools();
        $this->assertCount(2, $tools);
        $this->assertInstanceOf(ClockTool::class, $tools[0]);
        $this->assertInstanceOf(CalcTool::class, $tools[1]);
    }

    public function testAssistantUsesSharedCacheStore(): void
    {
        $agent = $this->manager()->make(DemoConfig::AGENT, 'case-thread');

        // 会话必须落在共享缓存，否则跨请求（每次新建 Agent）就丢失上下文
        $reader = Closure::bind(fn () => $this->resolveMessageStore(), $agent, ChatAgent::class);

        $this->assertInstanceOf(CacheMessageStore::class, $reader());
    }

    public function testMockProviderRequestsToolForArithmetic(): void
    {
        $provider = new MockProvider();
        $message = $provider->chat(new UserMessage('帮我算一下 (128 + 72) * 3'))->message();

        $this->assertInstanceOf(ToolCallMessage::class, $message);

        $calls = $message->getToolCalls();
        $this->assertCount(1, $calls);
        $this->assertSame('calculate', $calls[0]->getName());
        $this->assertSame('(128 + 72) * 3', $calls[0]->getInputs()['expression']);
    }

    public function testMockProviderStreamsTextChunks(): void
    {
        $provider = new MockProvider();
        $generator = $provider->stream(new UserMessage('你好'));

        $text = '';

        foreach ($generator as $chunk) {
            if ($chunk instanceof TextChunk) {
                $text .= $chunk->content;
            }
        }

        $this->assertStringContainsString('你好', $text);
        $this->assertSame($text, (string) $generator->getReturn()->message()->getContent());
    }

    public function testAssistantStorageLivesUnderAppRuntime(): void
    {
        $path = DemoConfig::storagePath();
        $expected = dirname(__DIR__, 2) . '/App/runtime/assistant';

        $this->assertSame($expected, $path);

        /** @var ConfigInterface $config */
        $config = $this->container()->get(ConfigInterface::class);
        $this->assertSame(
            $this->storage . '/cache',
            $config->get('cache.stores.' . DemoConfig::CACHE_STORE . '.path')
        );
        $this->assertSame(
            $this->storage . '/flow',
            $config->get('ai.workflow.stores.' . DemoConfig::WORKFLOW_STORE . '.directory')
        );
    }

    public function testThreadIndexTracksAndForgetsThreads(): void
    {
        $index = new ThreadIndex($this->memoryCache());

        $index->touch('thread-a', '第一条标题');
        $index->touch('thread-b', '第二条标题');
        $index->touch('thread-a', '不应覆盖标题');

        $all = $index->all();

        $this->assertSame(['thread-a', 'thread-b'], array_keys($all));
        $this->assertSame('第一条标题', $all['thread-a']['title']);

        $index->forget('thread-a');
        $this->assertSame(['thread-b'], array_keys($index->all()));
    }

    public function testChatHistoryReadsStoredMessages(): void
    {
        /** @var StoreFactory $stores */
        $stores = $this->container()->get(StoreFactory::class);
        $store = $stores->make(DemoConfig::MEMORY);

        $store->append('history-thread', new UserMessage('问题'));
        $store->append('history-thread', new AssistantMessage('回答'));

        $this->assertSame([
            ['role' => 'user', 'content' => '问题'],
            ['role' => 'assistant', 'content' => '回答'],
        ], ChatHistory::messages($store, 'history-thread'));
    }

    protected function container(): Container
    {
        return $this->testContainer;
    }

    protected function manager(): AgentManagerInterface
    {
        return $this->container()->get(AgentManagerInterface::class);
    }

    private function memoryCache(): Cache
    {
        $container = Container::getInstance();

        return new Cache(
            new Memory($container, ['prefix' => 'assistant-test:']),
            'memory',
            new EventDispatcher(new ListenerProvider())
        );
    }
}
