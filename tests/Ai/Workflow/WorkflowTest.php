<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Workflow;

use Larmias\Ai\Agent\Contracts\AgentManagerInterface;
use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Workflow\Contracts\WorkflowManagerInterface;
use Larmias\Ai\Workflow\WorkflowManager;
use Larmias\Config\Config;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ConfigInterface;
use Larmias\Di\Container;
use LarmiasTest\Ai\Fixtures\Workflow\AgentWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\BoomNode;
use LarmiasTest\Ai\Fixtures\Workflow\CountNode;
use LarmiasTest\Ai\Fixtures\Workflow\FailingWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\FakeAgentManager;
use LarmiasTest\Ai\Fixtures\Workflow\GuardWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\TextWorkflow;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Throwable;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class WorkflowTest extends TestCase
{
    public function testStartRunsAndMutatesState(): void
    {
        $workflow = new TextWorkflow();
        $workflow->setWorkflowId('text-1');
        $workflow->setPersistence(new InMemoryPersistence());

        $state = $workflow->start(['input' => 'hello']);

        $this->assertSame('HELLO', $state->get('result'));
        $this->assertNull($workflow->pending());
        $this->assertFalse($workflow->isSuspended());
    }

    public function testCompletedRunCanStartAgain(): void
    {
        $workflow = new TextWorkflow();
        $workflow->setWorkflowId('text-2');
        $workflow->setPersistence(new InMemoryPersistence());

        $this->assertSame('A', $workflow->start(['input' => 'a'])->get('result'));
        $this->assertSame('B', $workflow->start(['input' => 'b'])->get('result'));
    }

    public function testResumeWithoutSuspendedRunIsRefused(): void
    {
        $workflow = new TextWorkflow();
        $workflow->setWorkflowId('text-3');
        $workflow->setPersistence(new InMemoryPersistence());

        $this->expectException(Throwable::class);

        $workflow->resume();
    }

    public function testManagerRequiresWorkflowBaseClass(): void
    {
        $container = $this->container(['bad' => ['class' => stdClass::class]]);

        $this->expectException(AiException::class);

        $this->manager($container)->make('bad', 'run-1');
    }

    public function testAgentNodeChainsOutputsIntoState(): void
    {
        $agents = new FakeAgentManager();
        $container = $this->container([], $agents);
        ApplicationContext::setContainer($container);

        $workflow = new AgentWorkflow();
        $workflow->setWorkflowId('run-1');
        $workflow->setPersistence(new InMemoryPersistence());

        $state = $workflow->start(['input' => '协程调度']);

        $this->assertSame('from-researcher', $state->get('agent_outputs')['researcher']);
        $this->assertSame('from-writer', $state->get('agent_outputs')['writer']);
        $this->assertSame('from-writer', $state->get('last_output'));

        $this->assertCount(2, $agents->made);
        $this->assertSame('run-1:researcher', $agents->made[0]['thread']);
        $this->assertSame('run-1:writer', $agents->made[1]['thread']);
    }

    public function testDownstreamAgentReceivesUpstreamEvent(): void
    {
        $agents = new FakeAgentManager();
        $container = $this->container([], $agents);
        ApplicationContext::setContainer($container);

        $workflow = new AgentWorkflow();
        $workflow->setWorkflowId('run-2');
        $workflow->setPersistence(new InMemoryPersistence());

        $workflow->start(['input' => '主题']);

        $prompt = (string) $agents->made[1]['agent']->received[0]->getContent();

        $this->assertStringContainsString('from-researcher', $prompt);
    }

    public function testManagerAssemblesWorkflow(): void
    {
        $container = $this->container(['report' => [
            'class' => TextWorkflow::class,
            'persistence' => 'memory',
        ]]);

        $manager = $this->manager($container);
        $workflow = $manager->make('report', 'run-9');

        $this->assertInstanceOf(TextWorkflow::class, $workflow);
        $this->assertSame('run-9', $workflow->getWorkflowId());
        $this->assertNotSame($manager->make('report', 'run-9'), $workflow);
    }

    public function testManagerGeneratesRunId(): void
    {
        $container = $this->container(['report' => ['class' => TextWorkflow::class]]);

        $workflow = $this->manager($container)->make('report');

        $this->assertNotEmpty($workflow->getWorkflowId());
        $this->assertStringStartsWith('wf-', (string) $workflow->getWorkflowId());
    }

    public function testRetryReusesCompletedSteps(): void
    {
        $persistence = new InMemoryPersistence();
        BoomNode::$fail = true;
        CountNode::$runs = 0;

        $workflow = new FailingWorkflow();
        $workflow->setWorkflowId('fail-1');
        $workflow->setPersistence($persistence);

        try {
            $workflow->start();
            $this->fail('The node should have thrown.');
        } catch (RuntimeException) {
        }

        $this->assertSame(1, CountNode::$runs);

        BoomNode::$fail = false;

        $retried = new FailingWorkflow();
        $retried->setWorkflowId('fail-1');
        $retried->setPersistence($persistence);

        $state = $retried->retry();

        // 已完成的节点不再执行
        $this->assertSame(1, CountNode::$runs);
        $this->assertSame(1, $state->get('done'));
    }

    public function testBranchRoutesByReturnedEvent(): void
    {
        $workflow = new GuardWorkflow();
        $workflow->setWorkflowId('guard-1');
        $workflow->setPersistence(new InMemoryPersistence());

        $this->assertSame('approved', $workflow->start(['amount' => 500])->get('decision'));

        $rejected = new GuardWorkflow();
        $rejected->setWorkflowId('guard-2');
        $rejected->setPersistence(new InMemoryPersistence());

        $this->assertSame('rejected', $rejected->start(['amount' => 5000])->get('decision'));
    }

    /**
     * @param array<string, mixed> $definitions
     */
    protected function container(array $definitions = [], ?FakeAgentManager $agents = null): Container
    {
        $config = new Config(['ai' => [
            'workflow' => [
                'persistence' => 'memory',
                'definitions' => $definitions,
                'stores' => ['memory' => ['driver' => 'memory']],
            ],
        ]]);

        $container = new Container();
        $container->bind(ConfigInterface::class, $config);

        if ($agents !== null) {
            $container->bind(AgentManagerInterface::class, $agents);
        }

        return $container;
    }

    protected function manager(Container $container): WorkflowManagerInterface
    {
        return new WorkflowManager(
            $container,
            $container->get(ConfigInterface::class),
            new PersistenceFactory($container, $container->get(ConfigInterface::class))
        );
    }
}
