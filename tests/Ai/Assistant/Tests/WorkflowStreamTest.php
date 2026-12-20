<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Tests;

use Larmias\Ai\Agent\Contracts\AgentManagerInterface;
use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Ai\Workflow\WorkflowManager;
use Larmias\Config\Config;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ConfigInterface;
use Larmias\Di\Container;
use LarmiasTest\Ai\Assistant\Tests\Support\RecordingSse;
use LarmiasTest\Ai\Assistant\Support\WorkflowStream;
use LarmiasTest\Ai\Assistant\Workflow\PlanWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\FakeAgentManager;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function array_column;

#[Group('unit')]
/**
 * 对照演示的 SSE 输出：节点进度与最终回答。
 *
 * @internal
 * @coversNothing
 */
class WorkflowStreamTest extends TestCase
{
    public function testEmitsStageFramesForEachNode(): void
    {
        $handler = $this->stream(['expression' => '(128 + 72) * 3']);

        $this->assertSame(
            ['meta', 'stage', 'stage', 'stage', 'stage', 'stage', 'stage', 'delta', 'done'],
            array_column($handler->frames, 'event')
        );
        $this->assertTrue($handler->ended);
    }

    public function testStageCarriesHumanLabelAndDetail(): void
    {
        $handler = $this->stream(['expression' => '10 / 4']);
        $stages = $handler->payloads('stage');

        $this->assertSame('start', $stages[0]['phase']);
        $this->assertSame('取当前时间', $stages[0]['node']);
        $this->assertSame('fetchtime', $stages[0]['key']);

        $this->assertSame('end', $stages[1]['phase']);
        $this->assertStringContainsString('（Asia/Shanghai）', (string) $stages[1]['detail']);

        $this->assertSame('计算表达式', $stages[2]['node']);
        $this->assertStringContainsString('= 2.5', (string) $stages[3]['detail']);

        $this->assertSame('汇总回答', $stages[4]['node']);
        $this->assertSame('from-assistant-summary', (string) $stages[5]['detail']);
    }

    public function testMetaAndDelta(): void
    {
        $handler = $this->stream(['expression' => '1 + 1']);

        $meta = $handler->payloads('meta')[0];

        $this->assertSame('workflow', $meta['mode']);
        $this->assertStringStartsWith('plan-', (string) $meta['thread']);

        $this->assertSame('from-assistant-summary', $handler->payloads('delta')[0]['text']);
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function stream(array $input): RecordingSse
    {
        $agents = new FakeAgentManager();
        ApplicationContext::setContainer($this->container($agents));

        $workflow = $this->manager()->make(PlanWorkflow::class, 'plan-stream-1');

        $handler = new RecordingSse();
        WorkflowStream::run($workflow, $input, $handler);

        return $handler;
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
