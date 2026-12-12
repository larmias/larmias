<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp;

use Larmias\Ai\Agent\AgentManager;
use Larmias\Ai\Agent\Memory\StoreFactory;
use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Ai\Agent\RAG\Embeddings\EmbeddingsFactory;
use Larmias\Ai\Agent\RAG\VectorStore\VectorStoreFactory;
use Larmias\Ai\Agent\Skills\SkillManager;
use Larmias\Ai\Agent\Tools\ToolResolver;
use Larmias\Ai\AiManager;
use Larmias\Ai\Contracts\AiManagerInterface;
use Larmias\Ai\Http\HttpClientFactory;
use Larmias\Ai\Mcp\Client\McpManager;
use Larmias\Ai\Mcp\Client\McpToolkit;
use Larmias\Ai\ProviderFactory;
use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Di\Container;
use LarmiasTest\Ai\Fixtures\SampleAgent;
use LarmiasTest\Ai\Fixtures\SampleService;
use NeuronAI\Tools\Toolkits\ToolkitInterface;
use PHPUnit\Framework\Attributes\Group;

use function array_filter;
use function array_map;
use function array_merge;
use function array_values;

#[Group('unit')]
/**
 * MCP 工具包挂到 Agent 的装配路径。
 *
 * @internal
 * @coversNothing
 */
class AgentMcpWiringTest extends McpTestCase
{
    public function testAgentDeclaredMcpAttachesToolkit(): void
    {
        $this->runInCoroutine(function (): void {
            $agent = $this->manager(
                ['fake' => ['transport' => $this->transport([$this->toolItem('search')])]],
                ['sample' => ['mcp' => ['fake']]]
            )->make('sample', 'thread-1');

            $toolkits = $this->toolkits($agent->getTools());

            $this->assertCount(1, $toolkits);
            $this->assertInstanceOf(McpToolkit::class, $toolkits[0]);
            $this->assertSame(['search'], array_map(static fn ($tool): string => $tool->getName(), $toolkits[0]->tools()));
        });
    }

    public function testServerSideDeclarationAttachesToWildcardAgent(): void
    {
        $this->runInCoroutine(function (): void {
            $agent = $this->manager(
                ['fake' => ['transport' => $this->transport([$this->toolItem('search')]), 'agents' => ['*']]]
            )->make('sample', 'thread-1');

            $this->assertCount(1, $this->toolkits($agent->getTools()));
        });
    }

    public function testAgentWithoutMcpKeepsDeclaredToolsAndOpensNoSession(): void
    {
        $this->runInCoroutine(function (): void {
            $transport = $this->transport([$this->toolItem('search')]);

            $agent = $this->manager(['fake' => ['transport' => $transport]])->make('sample', 'thread-1');

            $this->assertSame([], $this->toolkits($agent->getTools()));
            $this->assertNotSame([], $agent->getTools());
            // 没有 Agent 声明 MCP 服务时不应该建立会话
            $this->assertFalse($transport->isConnected());
        });
    }

    /**
     * @param array<int, mixed> $tools
     * @return array<int, ToolkitInterface>
     */
    protected function toolkits(array $tools): array
    {
        return array_values(array_filter($tools, static fn (mixed $tool): bool => $tool instanceof ToolkitInterface));
    }

    /**
     * @param array<string, mixed> $servers
     * @param array<string, mixed> $agentExtra
     */
    protected function manager(array $servers, array $agentExtra = []): AgentManager
    {
        $config = new Config([
            'ai' => [
                'default' => 'deepseek',
                'providers' => [
                    'deepseek' => ['driver' => 'deepseek', 'key' => 'sk-test', 'model' => 'deepseek-chat'],
                ],
                'agents' => [
                    'sample' => array_merge(
                        ['class' => SampleAgent::class, 'provider' => 'deepseek', 'memory' => 'memory'],
                        $agentExtra['sample'] ?? []
                    ),
                ],
                'skills' => [],
                'mcp' => [
                    'client' => ['timeout' => 30],
                    'servers' => $servers,
                ],
                'memory' => [
                    'default' => 'memory',
                    'stores' => ['memory' => ['driver' => 'memory']],
                ],
                'workflow' => [
                    'persistence' => 'memory',
                    'stores' => ['memory' => ['driver' => 'memory']],
                ],
                'http' => ['client' => 'curl'],
            ],
        ]);

        $container = new Container();
        $container->bind(ConfigInterface::class, $config);
        $container->bind(SampleService::class, new SampleService('wired'));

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
