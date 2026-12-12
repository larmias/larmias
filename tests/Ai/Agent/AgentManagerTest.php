<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Agent;

use Closure;
use Larmias\Ai\Agent\Agent;
use Larmias\Ai\Agent\AgentManager;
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
use LarmiasTest\Ai\Fixtures\SampleAgent;
use LarmiasTest\Ai\Fixtures\SampleService;
use LarmiasTest\Ai\Fixtures\SampleTool;
use NeuronAI\Agent\AgentState;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Providers\Deepseek\Deepseek;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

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
        $method->setAccessible(true);

        // 容器会把 WorkflowState 注入构造函数，装配时需纠正为 AgentState
        $this->assertInstanceOf(AgentState::class, $method->invoke($agent));
    }

    /**
     * 读取受保护的会话存储，验证装配结果.
     */
    protected function storeOf(SampleAgent $agent): mixed
    {
        $reader = Closure::bind(fn () => $this->resolveMessageStore(), $agent, SampleAgent::class);

        return $reader();
    }

    protected function manager(array $overrides = []): AgentManager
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

        $factory = new ProviderFactory($config, new HttpClientFactory($container, $config));
        $ai = new AiManager($config, $factory);

        $container->bind(AiManagerInterface::class, $ai);

        return new AgentManager(
            $container,
            $config,
            $ai,
            new ToolResolver($container),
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
