<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Agent;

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
use Larmias\Config\Config;
use Larmias\Contracts\ConfigInterface;
use Larmias\Di\Container;
use LarmiasTest\Ai\Fixtures\SampleAgent;
use LarmiasTest\Ai\Fixtures\SampleService;
use LarmiasTest\Ai\Fixtures\Skill\DemoToolkit;
use LarmiasTest\Ai\Fixtures\Skill\NotAToolkit;
use NeuronAI\Tools\Toolkits\ToolkitInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
/**
 * 技能（工具包）的配置化挂载。
 *
 * @internal
 * @coversNothing
 */
class SkillManagerTest extends TestCase
{
    public function testAgentSideDeclarationAttachesToolkit(): void
    {
        $agent = $this->manager(
            ['sample' => ['skills' => ['stamp']]],
            ['stamp' => ['toolkit' => DemoToolkit::class]]
        )->make('sample', 'thread-1');

        $toolkits = $this->toolkits($agent->getTools());

        $this->assertCount(1, $toolkits);
        $this->assertInstanceOf(DemoToolkit::class, $toolkits[0]);
    }

    public function testSkillSideDeclarationAttachesToolkit(): void
    {
        $agent = $this->manager([], ['stamp' => ['toolkit' => DemoToolkit::class, 'agents' => ['sample']]])
            ->make('sample', 'thread-1');

        $this->assertCount(1, $this->toolkits($agent->getTools()));
    }

    public function testWildcardAttachesToAnyAgent(): void
    {
        $agent = $this->manager([], ['stamp' => ['toolkit' => DemoToolkit::class, 'agents' => ['*']]])
            ->make('sample', 'thread-1');

        $this->assertCount(1, $this->toolkits($agent->getTools()));
    }

    public function testBothSidesDeclaringAttachesOnce(): void
    {
        $agent = $this->manager(
            ['sample' => ['skills' => ['stamp']]],
            ['stamp' => ['toolkit' => DemoToolkit::class, 'agents' => ['sample']]]
        )->make('sample', 'thread-1');

        $this->assertCount(1, $this->toolkits($agent->getTools()));
    }

    public function testAgentWithoutSkillsKeepsDeclaredTools(): void
    {
        $agent = $this->manager()->make('sample', 'thread-1');

        $this->assertSame([], $this->toolkits($agent->getTools()));
        $this->assertCount(1, $agent->getTools());
    }

    public function testUnknownSkillIsRejected(): void
    {
        $this->expectException(AiException::class);

        $this->manager(['sample' => ['skills' => ['ghost']]])->make('sample', 'thread-1');
    }

    public function testSkillMustBeToolkit(): void
    {
        $this->expectException(AiException::class);

        $this->manager([], ['stamp' => ['toolkit' => NotAToolkit::class, 'agents' => ['sample']]])
            ->make('sample', 'thread-1');
    }

    public function testNamesMergeBothSides(): void
    {
        $config = $this->config(
            ['sample' => ['skills' => ['alpha']]],
            ['beta' => ['toolkit' => DemoToolkit::class, 'agents' => ['sample']], 'gamma' => ['toolkit' => DemoToolkit::class, 'agents' => ['other']]]
        );

        $manager = new SkillManager(new Container(), $config);

        $this->assertSame(['alpha', 'beta'], $manager->names('sample'));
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
     * @param array<string, mixed> $agents
     * @param array<string, mixed> $skills
     */
    protected function manager(array $agents = [], array $skills = []): AgentManager
    {
        $config = $this->config($agents, $skills);
        $container = new Container();
        $container->bind(ConfigInterface::class, $config);
        $container->bind(SampleService::class, new SampleService('skill-service'));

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

    /**
     * @param array<string, mixed> $agents
     * @param array<string, mixed> $skills
     */
    protected function config(array $agents, array $skills = []): Config
    {
        $agentDefaults = [
            'sample' => [
                'class' => SampleAgent::class,
                'provider' => 'deepseek',
                'memory' => 'memory',
            ],
        ];

        foreach ($agents as $name => $extra) {
            $agentDefaults[$name] = array_merge($agentDefaults[$name] ?? ['class' => SampleAgent::class, 'memory' => 'memory'], $extra);
        }

        return new Config([
            'ai' => [
                'default' => 'deepseek',
                'providers' => [
                    'deepseek' => ['driver' => 'deepseek', 'key' => 'sk-test', 'model' => 'deepseek-chat'],
                ],
                'agents' => $agentDefaults,
                'skills' => $skills,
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
    }
}
