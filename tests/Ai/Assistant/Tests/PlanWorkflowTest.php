<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Tests;

use Larmias\Ai\Agent\Contracts\AgentManagerInterface;
use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Ai\Workflow\WorkflowManager;
use Larmias\Cache\Contracts\CacheManagerInterface;
use Larmias\Config\Config;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\CacheInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Di\Container;
use LarmiasTest\Ai\Assistant\Agent\SummaryAgent;
use LarmiasTest\Ai\Assistant\Support\DemoConfig;
use LarmiasTest\Ai\Assistant\Workflow\PlanWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\FakeAgentManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('unit')]
/**
 * 对照演示的工作流：固定三步，前两步不调用模型。
 *
 * @internal
 * @coversNothing
 */
class PlanWorkflowTest extends TestCase
{
    public function testRunsThreeStagesInOrder(): void
    {
        $agents = new FakeAgentManager();
        ApplicationContext::setContainer($this->container($agents));

        $workflow = $this->manager()->make(PlanWorkflow::class, 'plan-1');
        $state = $workflow->start(['expression' => '(128 + 72) * 3']);

        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}（Asia\/Shanghai）$/u',
            (string) $state->get('time')
        );
        $this->assertSame('(128 + 72) * 3', $state->get('expression'));
        $this->assertStringContainsString('= 600', (string) $state->get('calculation'));
        $this->assertSame('from-assistant-summary', $state->get('last_output'));
        $this->assertArrayHasKey('summarize', (array) $state->get('agent_outputs'));
    }

    public function testOnlyLastStageUsesModel(): void
    {
        $agents = new FakeAgentManager();
        ApplicationContext::setContainer($this->container($agents));

        $this->manager()->make(PlanWorkflow::class, 'plan-2')
            ->start(['expression' => '10 / 4']);

        // 三个阶段里只有汇总节点会装配 Agent，且用的是不带工具的汇总 Agent
        $this->assertCount(1, $agents->made);
        $this->assertSame('plan-2:plan-summary', $agents->made[0]['thread']);
    }

    public function testDownstreamPromptCarriesBothStages(): void
    {
        $agents = new FakeAgentManager();
        ApplicationContext::setContainer($this->container($agents));

        $state = $this->manager()->make(PlanWorkflow::class, 'plan-3')
            ->start(['expression' => '2 * 21']);

        $prompt = (string) $agents->made[0]['agent']->received[0]->getContent();

        $this->assertStringContainsString((string) $state->get('time'), $prompt);
        $this->assertStringContainsString('2 * 21', $prompt);
        $this->assertStringContainsString('= 42', $prompt);
    }

    public function testInvalidExpressionDoesNotBreakTheRun(): void
    {
        $agents = new FakeAgentManager();
        ApplicationContext::setContainer($this->container($agents));

        $state = $this->manager()->make(PlanWorkflow::class, 'plan-4')
            ->start(['expression' => 'system("rm -rf /")']);

        $this->assertStringContainsString('表达式无效', (string) $state->get('calculation'));
        $this->assertSame('from-assistant-summary', $state->get('last_output'));
    }

    public function testDemoConfigRegistersSummaryAgentWithoutTools(): void
    {
        $container = new Container();
        $container->bind(ConfigInterface::class, new Config([]));

        $caches = $this->createMock(CacheManagerInterface::class);
        $caches->method('get')->with(DemoConfig::CACHE_STORE)->willReturn($this->createStub(CacheInterface::class));
        $container->bind(CacheManagerInterface::class, $caches);
        DemoConfig::register($container);

        /** @var ConfigInterface $config */
        $config = $container->get(ConfigInterface::class);

        $this->assertSame(SummaryAgent::class, $config->get('ai.agents.' . DemoConfig::SUMMARY_AGENT . '.class'));
        $this->assertSame(PlanWorkflow::class, $config->get('ai.workflow.definitions.' . DemoConfig::PLAN . '.class'));
    }

    protected function container(FakeAgentManager $agents): Container
    {
        $config = new Config(['ai' => [
            'workflow' => [
                'persistence' => 'memory',
                'definitions' => [],
                'stores' => ['memory' => ['driver' => 'memory']],
            ],
        ]]);

        $container = new Container();
        $container->bind(ConfigInterface::class, $config);
        $container->bind(AgentManagerInterface::class, $agents);

        return $container;
    }

    protected function manager(): WorkflowManager
    {
        $container = ApplicationContext::getContainer();

        /** @var ConfigInterface $config */
        $config = $container->get(ConfigInterface::class);

        return new WorkflowManager($container, $config, new PersistenceFactory($container, $config));
    }
}
