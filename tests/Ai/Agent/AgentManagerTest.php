<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Agent;

use Closure;
use Larmias\Ai\Agent\Agent;
use Larmias\Ai\Agent\AgentManager;
use Larmias\Ai\Agent\Events\AgentRunFinished;
use Larmias\Ai\Agent\Memory\StoreFactory;
use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Ai\Agent\RAG\Embeddings\EmbeddingsFactory;
use Larmias\Ai\Agent\RAG\VectorStore\VectorStoreFactory;
use Larmias\Ai\Agent\Skills\SkillManager;
use Larmias\Ai\Agent\Tools\ToolResolver;
use Larmias\Ai\AiManager;
use Larmias\Ai\Contracts\AiManagerInterface;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\Mcp\Client\McpManager;
use Larmias\Ai\ProviderFactory;
use Larmias\Cache\Cache;
use Larmias\Cache\Driver\Memory;
use Larmias\Config\Config;
use Larmias\Contracts\CacheInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Di\Container;
use LarmiasTest\Ai\Assistant\Support\MockProvider;
use LarmiasTest\Ai\Assistant\Tools\CalcTool;
use LarmiasTest\Ai\Fixtures\CollectingDispatcher;
use LarmiasTest\Ai\Fixtures\RecordingLogger;
use LarmiasTest\Ai\Fixtures\RecordingMiddleware;
use LarmiasTest\Ai\Fixtures\SampleAgent;
use LarmiasTest\Ai\Fixtures\SampleService;
use LarmiasTest\Ai\Fixtures\SampleTool;
use LarmiasTest\Ai\Fixtures\SequenceProvider;
use LarmiasTest\Ai\Fixtures\StructuredAnswer;
use LarmiasTest\Ai\Fixtures\StructuredProvider;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Middleware\Summarization;
use NeuronAI\Agent\Middleware\ToolSearchMiddleware;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Chat\Messages\AssistantMessage;
use NeuronAI\Chat\Messages\ToolCallMessage;
use NeuronAI\Chat\Messages\Usage;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Exceptions\AgentException;
use NeuronAI\Providers\Deepseek\Deepseek;
use NeuronAI\Tools\FrontendTool;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Workflow\WorkflowRunSnapshot;
use NeuronAI\Workflow\WorkflowStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use stdClass;

use function array_column;
use function bin2hex;
use function gc_collect_cycles;
use function random_bytes;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class AgentManagerTest extends TestCase
{
    public function testMakeByAlias(): void
    {
        $agent = $this->manager()->make('sample', 'thread-1');

        $this->assertInstanceOf(SampleAgent::class, $agent);
        $this->assertSame('thread-1', $agent->getThreadId());
        $this->assertInstanceOf(InMemoryMessageStore::class, $this->storeOf($agent));
        $this->assertInstanceOf(Deepseek::class, $agent->getProvider());
    }

    public function testMakeByClassName(): void
    {
        $agent = $this->manager()->make(SampleAgent::class, 'thread-2');

        $this->assertSame('thread-2', $agent->getThreadId());
    }

    public function testToolsAreResolvedFromContainer(): void
    {
        $agent = $this->manager()->make('sample', 'thread-1');
        $tools = $agent->getTools();

        $this->assertCount(1, $tools);
        $this->assertInstanceOf(SampleTool::class, $tools[0]);
        $this->assertSame('bound-service', $tools[0]());
    }

    public function testThreadFallsBackToRandomId(): void
    {
        $agent = $this->manager()->make('sample');

        $this->assertNotEmpty($agent->getThreadId());
        $this->assertStringStartsWith('agent-', (string) $agent->getThreadId());
    }

    public function testEachMakeReturnsNewInstance(): void
    {
        $manager = $this->manager();

        $this->assertNotSame($manager->make('sample', 'a'), $manager->make('sample', 'a'));
    }

    public function testUnknownAgentThrows(): void
    {
        $this->expectException(AiException::class);

        $this->manager()->make('not-configured');
    }

    public function testPendingRequiresSharedConversationStore(): void
    {
        $manager = $this->manager([
            'ai.workflow.persistence' => 'shared',
            'ai.workflow.stores.shared' => ['driver' => 'cache'],
        ]);

        $this->expectExceptionMessage('ai.memory');

        // 进程内会话存储无法支撑跨请求恢复，应提前给出明确错误
        $manager->pending('sample', 'thread-1');
    }

    public function testPendingRejectsMemoryStateWithSharedMessages(): void
    {
        $manager = $this->manager([
            'ai.agents.sample.memory' => 'shared',
            'ai.memory.stores.shared' => ['driver' => 'cache'],
        ]);
        $this->expectExceptionMessage('ai.workflow.persistence');
        $manager->pending('sample', 'thread');
    }

    public function testApprovalCanResumeInFreshAgentAndReturnFinalStreamState(): void
    {
        $manager = $this->manager([
            'ai.agents.sample.class' => ReviewedCalculationAgent::class,
            'ai.providers.deepseek' => ['driver' => MockProvider::class],
            'ai.agents.sample.memory' => 'shared',
            'ai.memory.stores.shared' => ['driver' => 'cache'],
            'ai.workflow.persistence' => 'shared',
            'ai.workflow.stores.shared' => ['driver' => 'cache'],
        ]);
        $stream = $manager->stream('sample', '10 + 20', 'approval-run');
        iterator_to_array($stream);
        self::assertTrue($stream->getReturn()->isInterrupted());
        $pending = $manager->pending('sample', 'approval-run');
        self::assertCount(1, $pending);
        $resume = $manager->decideStream('sample', 'approval-run', [$pending[0]->id => 'approve']);
        iterator_to_array($resume);
        self::assertStringContainsString('30', $resume->getReturn()->getMessage()->getContent());
    }

    public function testStateIsAgentState(): void
    {
        $agent = $this->manager()->make('sample', 'thread-1');

        $method = new ReflectionMethod($agent, 'newState');

        // 容器会把 WorkflowState 注入构造函数，装配时需纠正为 AgentState
        $this->assertInstanceOf(AgentState::class, $method->invoke($agent));
    }

    public function testHistoryIsPagedByMessageId(): void
    {
        $manager = $this->sharedMemoryManager('history-thread');
        $store = $this->storeOf($manager->make('sample', 'history-thread'));

        for ($i = 1; $i <= 5; ++$i) {
            $message = $i % 2 === 1
                ? new UserMessage('message-' . $i)
                : (new AssistantMessage('message-' . $i))->setUsage(new Usage(10, 5, 2, 1));

            $store->append('history-thread', $message);
        }

        $latest = $manager->history('sample', 'history-thread', 2);
        self::assertCount(2, $latest);
        self::assertSame('message-4', $latest[0]->getContent());

        $page = $manager->history('sample', 'history-thread', 2, $latest[0]->getId());
        self::assertCount(2, $page);
        self::assertSame('message-2', $page[0]->getContent());
    }

    public function testUsageSumsArchivedMessages(): void
    {
        $manager = $this->sharedMemoryManager('usage-thread');
        $store = $this->storeOf($manager->make('sample', 'usage-thread'));

        $store->append('usage-thread', new UserMessage('hello'));
        $store->append('usage-thread', (new AssistantMessage('a'))->setUsage(new Usage(10, 5, 2, 1)));
        $store->append('usage-thread', (new AssistantMessage('b'))->setUsage(new Usage(10, 5, 2, 1)));

        // 归档消息仍然计入累计用量，账单不因上下文裁剪而丢失
        $store->archive('usage-thread', 1);

        self::assertSame([
            'input' => 20,
            'output' => 10,
            'cached' => 4,
            'reasoning' => 2,
            'total' => 30,
            'messages' => 3,
        ], $manager->usage('sample', 'usage-thread'));
    }

    public function testClearRemovesMessages(): void
    {
        $manager = $this->sharedMemoryManager('clear-thread');
        $this->storeOf($manager->make('sample', 'clear-thread'))->append('clear-thread', new UserMessage('hello'));

        self::assertCount(1, $manager->history('sample', 'clear-thread'));

        $manager->clear('sample', 'clear-thread');

        self::assertSame([], $manager->history('sample', 'clear-thread'));
    }

    public function testStructuredUsesConfiguredOutputClass(): void
    {
        $manager = $this->manager([
            'ai.providers.deepseek' => [
                'driver' => StructuredProvider::class,
                'payload' => '{"title":"hello","score":9}',
            ],
            'ai.agents.sample.output_class' => StructuredAnswer::class,
        ]);

        $result = $manager->structured('sample', 'hello', threadId: 'structured-thread');

        self::assertInstanceOf(StructuredAnswer::class, $result);
        self::assertSame('hello', $result->title);
        self::assertSame(9, $result->score);
    }

    public function testStructuredAcceptsExplicitClass(): void
    {
        $manager = $this->manager([
            'ai.providers.deepseek' => [
                'driver' => StructuredProvider::class,
                'payload' => '{"title":"explicit","score":1}',
            ],
        ]);

        $result = $manager->structured('sample', 'hello', StructuredAnswer::class);

        self::assertInstanceOf(StructuredAnswer::class, $result);
        self::assertSame('explicit', $result->title);
    }

    public function testStructuredRequiresOutputClass(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('output_class');

        $this->manager()->structured('sample', 'hello');
    }

    public function testStructuredRetriesInvalidJson(): void
    {
        $manager = $this->manager([
            'ai.providers.deepseek' => [
                'driver' => StructuredProvider::class,
                'payload' => 'not-json',
            ],
        ]);

        $this->expectException(AgentException::class);

        $manager->structured('sample', 'hello', StructuredAnswer::class, 0);
    }

    public function testChatDispatchesRunFinishedEvent(): void
    {
        $dispatcher = new CollectingDispatcher();
        $manager = $this->manager([
            'ai.providers.deepseek' => ['driver' => StructuredProvider::class, 'payload' => 'ok'],
        ], $dispatcher);

        $manager->chat('sample', 'hello', 'event-thread');

        $events = $dispatcher->of(AgentRunFinished::class);

        self::assertCount(1, $events);
        self::assertSame(SampleAgent::class, $events[0]->agent);
        self::assertSame('event-thread', $events[0]->threadId);
        self::assertFalse($events[0]->interrupted);
        self::assertSame(7, $events[0]->usage['input']);
        self::assertSame(3, $events[0]->usage['output']);
        // 本轮经手两条消息：用户消息与助手回复
        self::assertSame(2, $events[0]->usage['messages']);
    }

    public function testStreamDispatchesRunFinishedEvent(): void
    {
        $dispatcher = new CollectingDispatcher();
        $manager = $this->manager([
            'ai.providers.deepseek' => ['driver' => StructuredProvider::class, 'payload' => 'ok'],
        ], $dispatcher);

        iterator_to_array($manager->stream('sample', 'hello', 'stream-thread'));

        self::assertCount(1, $dispatcher->of(AgentRunFinished::class));
    }

    public function testAbandonedStreamStillRecordsThreadActivity(): void
    {
        $manager = $this->manager($this->indexedConfig());
        $stream = $manager->stream('sample', 'early-stop', 'stream-break');

        $stream->current();
        unset($stream);
        gc_collect_cycles();

        self::assertSame(['stream-break'], array_column($manager->threads('sample'), 'id'));
    }

    public function testStructuredDispatchesRunFinishedEvent(): void
    {
        $dispatcher = new CollectingDispatcher();
        $manager = $this->manager([
            'ai.providers.deepseek' => [
                'driver' => StructuredProvider::class,
                'payload' => '{"title":"x","score":2}',
            ],
            'ai.agents.sample.output_class' => StructuredAnswer::class,
        ], $dispatcher);

        $manager->structured('sample', 'hello', threadId: 'structured-event');

        $events = $dispatcher->of(AgentRunFinished::class);

        self::assertCount(1, $events);
        self::assertSame('structured-event', $events[0]->threadId);
    }

    public function testApprovalResumeDispatchesRunFinishedEvent(): void
    {
        $dispatcher = new CollectingDispatcher();
        $manager = $this->manager([
            'ai.agents.sample.class' => ReviewedCalculationAgent::class,
            'ai.providers.deepseek' => ['driver' => MockProvider::class],
            'ai.agents.sample.memory' => 'shared',
            'ai.memory.stores.shared' => ['driver' => 'cache'],
            'ai.workflow.persistence' => 'shared',
            'ai.workflow.stores.shared' => ['driver' => 'cache'],
        ], $dispatcher);

        iterator_to_array($manager->stream('sample', '10 + 20', 'approval-event'));

        $pending = $manager->pending('sample', 'approval-event');
        self::assertCount(1, $pending);

        $manager->decide('sample', 'approval-event', [$pending[0]->id => 'approve']);

        $events = $dispatcher->of(AgentRunFinished::class);

        // 首次运行因审批中断派发一次，恢复执行后再次派发
        self::assertCount(2, $events);
        self::assertTrue($events[0]->interrupted);
        self::assertFalse($events[1]->interrupted);
    }

    public function testThreadsListsIndexedSessionsAndForgets(): void
    {
        $manager = $this->manager($this->indexedConfig());

        $manager->chat('sample', 'first question', 'thread-a');
        $manager->chat('sample', 'second question', 'thread-a');
        $manager->chat('sample', 'another', 'thread-b');

        $threads = $manager->threads('sample');
        self::assertCount(2, $threads);

        $byId = [];
        foreach ($threads as $thread) {
            $byId[$thread['id']] = $thread;
        }

        // 标题只取首次出现的用户消息，后续运行不会覆盖
        self::assertSame('first', $byId['thread-a']['title']);

        $manager->forgetThread('sample', 'thread-b');

        self::assertSame(['thread-a'], array_column($manager->threads('sample'), 'id'));
        self::assertSame([], $manager->history('sample', 'thread-b'));
    }

    public function testThreadIndexKeepsConfiguredMaximum(): void
    {
        $config = $this->indexedConfig();
        $config['ai.memory.stores.shared']['index']['max'] = 2;

        $manager = $this->manager($config);
        $manager->chat('sample', 'one', 'cap-a');
        $manager->chat('sample', 'two', 'cap-b');
        $manager->chat('sample', 'three', 'cap-c');

        self::assertCount(2, $manager->threads('sample'));
    }

    public function testThreadsAreIsolatedPerAgent(): void
    {
        $config = $this->indexedConfig();
        $config['ai.agents.other'] = [
            'class' => SampleAgent::class,
            'provider' => 'deepseek',
            'memory' => 'shared',
        ];

        $manager = $this->manager($config);

        $manager->chat('sample', 'support question', 'thread-a');
        $manager->chat('other', 'sales question', 'thread-b');

        self::assertSame(['thread-a'], array_column($manager->threads('sample'), 'id'));
        self::assertSame(['thread-b'], array_column($manager->threads('other'), 'id'));

        // 同一个线程标识在不同 Agent 下互不可见
        self::assertSame([], $manager->history('other', 'thread-a'));
        self::assertSame([], $manager->history('sample', 'thread-b'));

        // 忘记线程不会影响另一个 Agent 的索引
        $manager->forgetThread('sample', 'thread-b');

        self::assertSame(['thread-b'], array_column($manager->threads('other'), 'id'));
    }

    public function testConfiguredMiddlewareIsApplied(): void
    {
        RecordingMiddleware::reset();

        $manager = $this->manager([
            'ai.providers.deepseek' => ['driver' => StructuredProvider::class, 'payload' => 'ok'],
            'ai.agents.sample.middleware' => [RecordingMiddleware::class],
        ]);

        $manager->chat('sample', 'hello', 'middleware-thread');

        self::assertGreaterThan(0, RecordingMiddleware::$before);
        self::assertGreaterThan(0, RecordingMiddleware::$after);
    }

    public function testSummarizeIsMounted(): void
    {
        $manager = $this->manager([
            'ai.providers.deepseek' => ['driver' => StructuredProvider::class, 'payload' => 'ok'],
            'ai.agents.sample.summarize' => ['max_tokens' => 1000, 'messages_to_keep' => 3],
        ]);

        $middlewares = $this->middlewareOf($manager->make('sample', 'summarize-thread'));

        self::assertCount(1, $middlewares);
        self::assertInstanceOf(Summarization::class, $middlewares[0]);
    }

    public function testToolSearchPoolsTools(): void
    {
        $manager = $this->manager([
            'ai.providers.deepseek' => ['driver' => StructuredProvider::class, 'payload' => 'ok'],
            'ai.agents.sample.tool_search' => ['top_n' => 2, 'pool' => [CalcTool::class]],
        ]);

        $middlewares = $this->middlewareOf($manager->make('sample', 'tool-search-thread'));

        self::assertCount(1, $middlewares);
        self::assertInstanceOf(ToolSearchMiddleware::class, $middlewares[0]);
    }

    public function testToolSearchRejectsToolAlsoDeclaredInTools(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('tool_search.pool');

        $this->manager([
            'ai.agents.sample.tool_search' => ['pool' => [SampleTool::class]],
        ])->make('sample', 'tool-search-thread');
    }

    public function testInvalidMiddlewareThrows(): void
    {
        $this->expectException(AiException::class);

        $this->manager([
            'ai.agents.sample.middleware' => [stdClass::class],
        ])->make('sample', 'middleware-thread');
    }

    public function testInstructionsCanBeCached(): void
    {
        $cached = $this->manager(['ai.agents.sample.instructions_cache' => true])->make('sample', 'cache-thread');
        $plain = $this->manager()->make('sample', 'cache-thread');

        self::assertTrue($cached->getInstructions()->isCached());
        self::assertFalse($plain->getInstructions()->isCached());
    }

    public function testStatusReportsSuspendedRunAndAbandonRequiresSettling(): void
    {
        $manager = $this->approvalManager();

        iterator_to_array($manager->stream('sample', '10 + 20', 'status-thread'));

        $run = $manager->status('sample', 'status-thread');

        self::assertInstanceOf(WorkflowRunSnapshot::class, $run);
        self::assertSame(WorkflowStatus::Suspended, $run->status);

        // 审批未决的运行不能直接丢弃，必须先把决定提交掉
        $this->expectException(AgentException::class);
        $manager->abandon('sample', 'status-thread');
    }

    public function testAbandonWithoutRunReturnsFalse(): void
    {
        self::assertFalse($this->manager()->abandon('sample', 'unknown-thread'));
    }

    public function testSubmitToolResultsResumesDeferredTool(): void
    {
        SequenceProvider::reset(
            new ToolCallMessage(null, [
                new ToolCall('open_page', 'call_open', ['url' => 'https://example.com'], null, true),
            ]),
            new AssistantMessage('页面已打开'),
        );

        $manager = $this->manager([
            'ai.agents.sample.class' => FrontendAgent::class,
            'ai.providers.deepseek' => ['driver' => SequenceProvider::class],
            'ai.agents.sample.memory' => 'shared',
            'ai.memory.stores.shared' => ['driver' => 'cache'],
            'ai.workflow.persistence' => 'shared',
            'ai.workflow.stores.shared' => ['driver' => 'cache'],
        ]);

        $manager->chat('sample', '打开页面', 'tool-thread');

        $pending = $manager->pendingToolResults('sample', 'tool-thread');
        self::assertCount(1, $pending);
        self::assertSame('open_page', $pending[0]->getName());

        $state = $manager->submitToolResults('sample', 'tool-thread', [
            'call_open' => ['result' => 'ok'],
        ]);

        self::assertSame('页面已打开', $state->getMessage()?->getContent());
    }

    public function testAgentWritesLogRecords(): void
    {
        $logger = new RecordingLogger();
        $manager = $this->manager([
            'ai.providers.deepseek' => ['driver' => StructuredProvider::class, 'payload' => 'ok'],
            'ai.logging' => ['enabled' => true, 'level' => 'debug'],
        ], null, $logger);

        $manager->chat('sample', 'hello', 'log-thread');

        self::assertNotEmpty($logger->records);
        self::assertSame('debug', $logger->records[0]['level']);
        self::assertContains('agent.run.finished', array_column($logger->records, 'message'));
    }

    /**
     * 读取受保护的会话存储，验证装配结果.
     */
    protected function storeOf(object $agent): mixed
    {
        $reader = Closure::bind(fn () => $this->resolveMessageStore(), $agent, $agent::class);

        return $reader();
    }

    /**
     * 审批场景的共享存储配置.
     */
    protected function approvalManager(?EventDispatcherInterface $dispatcher = null): AgentManager
    {
        return $this->manager([
            'ai.agents.sample.class' => ReviewedCalculationAgent::class,
            'ai.providers.deepseek' => ['driver' => MockProvider::class],
            'ai.agents.sample.memory' => 'shared',
            'ai.memory.stores.shared' => ['driver' => 'cache'],
            'ai.workflow.persistence' => 'shared',
            'ai.workflow.stores.shared' => ['driver' => 'cache'],
        ], $dispatcher);
    }

    /**
     * 读取受保护的全量中间件列表，验证配置装配结果.
     * @return array<int, mixed>
     */
    protected function middlewareOf(object $agent): array
    {
        $reader = Closure::bind(fn (): array => $this->globalMiddleware, $agent, $agent::class);

        return $reader();
    }

    /**
     * 共享缓存会话 + 开启线程索引的配置.
     * @return array<string, mixed>
     */
    protected function indexedConfig(): array
    {
        return [
            'ai.agents.sample.memory' => 'shared',
            'ai.memory.stores.shared' => [
                'driver' => 'cache',
                'prefix' => 'ai:indexed:' . bin2hex(random_bytes(4)) . ':',
                'index' => [
                    'enabled' => true,
                    'prefix' => 'ai:indexed-list:' . bin2hex(random_bytes(4)) . ':',
                    'max' => 10,
                    'title_length' => 5,
                ],
            ],
            'ai.providers.deepseek' => ['driver' => StructuredProvider::class, 'payload' => 'ok'],
        ];
    }

    /**
     * 会话存储换成共享缓存后端，便于跨实例读写同一个线程.
     */
    protected function sharedMemoryManager(string $threadId): AgentManager
    {
        return $this->manager([
            'ai.agents.sample.memory' => 'shared',
            'ai.memory.stores.shared' => [
                'driver' => 'cache',
                'prefix' => 'ai:test:' . $threadId . ':',
            ],
        ]);
    }

    protected function manager(array $overrides = [], ?EventDispatcherInterface $dispatcher = null, ?LoggerInterface $logger = null): AgentManager
    {
        $config = new Config([
            'ai' => [
                'default' => 'deepseek',
                'providers' => [
                    'deepseek' => [
                        'driver' => 'deepseek',
                        'key' => 'sk-test',
                        'model' => 'deepseek-chat',
                    ],
                ],
                'agents' => [
                    'sample' => [
                        'class' => SampleAgent::class,
                        'provider' => 'deepseek',
                        'memory' => 'memory',
                    ],
                ],
                'memory' => [
                    'default' => 'memory',
                    'stores' => [
                        'memory' => ['driver' => 'memory'],
                    ],
                ],
                'workflow' => [
                    'persistence' => 'memory',
                    'stores' => [
                        'memory' => ['driver' => 'memory'],
                    ],
                ],
                'http' => ['client' => 'curl'],
            ],
        ]);

        foreach ($overrides as $key => $value) {
            $config->set($key, $value);
        }
        $container = new Container();
        $container->bind(
            CacheInterface::class,
            new Cache(new Memory($container, ['prefix' => bin2hex(random_bytes(6))]))
        );
        $container->bind(ConfigInterface::class, $config);
        $container->bind(SampleService::class, new SampleService('bound-service'));

        if ($dispatcher !== null) {
            $container->bind(EventDispatcherInterface::class, $dispatcher);
        }

        if ($logger !== null) {
            $container->bind(LoggerInterface::class, $logger);
        }

        $factory = new ProviderFactory($config, new HttpClientFactory($container, $config));
        $ai = new AiManager($config, $factory);

        $container->bind(AiManagerInterface::class, $ai);

        return new AgentManager(
            $container,
            $config,
            $ai,
            new ToolResolver($container, $config),
            new StoreFactory($container, $config),
            new PersistenceFactory($container, $config),
            new SkillManager($container, $config),
            new EmbeddingsFactory($container, $config),
            new VectorStoreFactory($container, $config),
            new McpManager($container, $config, new HttpClientFactory($container, $config))
        );
    }
}

class ReviewedCalculationAgent extends Agent
{
    protected function tools(): array
    {
        return [(new CalcTool())->requireApproval()];
    }
}

class FrontendAgent extends Agent
{
    protected function tools(): array
    {
        return [new FrontendTool('open_page', '打开页面', [
            'type' => 'object',
            'properties' => ['url' => ['type' => 'string']],
            'required' => ['url'],
        ])];
    }
}
