<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Workflow;

use Closure;
use Larmias\Ai\Agent\Contracts\AgentManagerInterface;
use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Workflow\Contracts\WorkflowAutoResumeInterface;
use Larmias\Ai\Workflow\Contracts\WorkflowManagerInterface;
use Larmias\Ai\Workflow\Middleware\RetryMiddleware;
use Larmias\Ai\Workflow\Nodes\AgentNode;
use Larmias\Ai\Workflow\Nodes\ParallelNode;
use Larmias\Ai\Workflow\Workflow;
use Larmias\Ai\Workflow\WorkflowManager;
use Larmias\Ai\Workflow\WorkflowTimer;
use Larmias\Cache\Cache;
use Larmias\Cache\Driver\Memory;
use Larmias\Config\Config;
use Larmias\Context\ApplicationContext;
use Larmias\Contracts\CacheInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TimerInterface;
use Larmias\Di\Container;
use LarmiasTest\Ai\Bot\Stub\FakeCoroutine;
use LarmiasTest\Ai\Fixtures\FakeChannelFactory;
use LarmiasTest\Ai\Fixtures\RecordingMiddleware;
use LarmiasTest\Ai\Fixtures\Workflow\AgentStreamWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\AgentWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\ApprovalExpiresNodeFixture;
use LarmiasTest\Ai\Fixtures\Workflow\ApprovalExpiresWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\ApprovalWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\BoomNode;
use LarmiasTest\Ai\Fixtures\Workflow\BranchA;
use LarmiasTest\Ai\Fixtures\Workflow\BranchANode;
use LarmiasTest\Ai\Fixtures\Workflow\CountNode;
use LarmiasTest\Ai\Fixtures\Workflow\DelayWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\FailingWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\FakeAgentManager;
use LarmiasTest\Ai\Fixtures\Workflow\FakeTimer;
use LarmiasTest\Ai\Fixtures\Workflow\GuardWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\InterruptWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\ParallelFork;
use LarmiasTest\Ai\Fixtures\Workflow\ParallelWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\RetryAfterResumeNode;
use LarmiasTest\Ai\Fixtures\Workflow\RetryAfterResumeWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\RetryMiddlewareWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\RetryNode;
use LarmiasTest\Ai\Fixtures\Workflow\RetryStreamNode;
use LarmiasTest\Ai\Fixtures\Workflow\RetryStreamWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\RetryWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\SettingsNode;
use LarmiasTest\Ai\Fixtures\Workflow\SettingsWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\SharedPersistenceFactory;
use LarmiasTest\Ai\Fixtures\Workflow\StreamWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\TextWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\WaitExpiresWorkflow;
use LarmiasTest\Ai\Fixtures\Workflow\WaitWorkflow;
use NeuronAI\Agent\Interrupt\ApprovalRequest;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Exceptions\WorkflowException;
use NeuronAI\Workflow\Events\ParallelEvent;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Executor\SequentialBranchRunner;
use NeuronAI\Workflow\Interrupt\SleepUntilRequest;
use NeuronAI\Workflow\Interrupt\WaitForEventRequest;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use NeuronAI\Workflow\WorkflowState;
use NeuronAI\Workflow\WorkflowStatus;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Throwable;

use function array_key_first;
use function function_exists;
use function implode;
use function iterator_to_array;
use function uniqid;

use const LARMIAS_RUNTIME_PATH;

#[Group('unit')]
/**
 * @internal
 * @coversNothing
 */
class WorkflowTest extends TestCase
{
    protected ?InMemoryPersistence $sharedPersistence = null;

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

    public function testAgentNodeAppendsInstructionToAgentInstructions(): void
    {
        $agents = new FakeAgentManager();
        $container = $this->container([], $agents);
        ApplicationContext::setContainer($container);

        $workflow = new class extends Workflow {
            protected function nodes(): array
            {
                return [
                    new class('researcher', '只输出中文') extends AgentNode {
                        public function __invoke(StartEvent $event, WorkflowState $state): StopEvent
                        {
                            $this->runAgent($event, $state);

                            return new StopEvent();
                        }
                    },
                ];
            }
        };
        $workflow->setWorkflowId('instruction-1');
        $workflow->setPersistence(new InMemoryPersistence());

        $workflow->start(['input' => '主题']);

        $instructions = $agents->made[0]['agent']->getInstructions()->getContent();
        $this->assertStringContainsString('只输出中文', (string) $instructions);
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

    public function testManagerResolvesSettingsByWorkflowClass(): void
    {
        $container = $this->container(['report' => ['class' => TextWorkflow::class]]);

        $workflow = $this->manager($container)->make(TextWorkflow::class, 'run-class');

        $this->assertInstanceOf(TextWorkflow::class, $workflow);
        $this->assertSame('report', $workflow->getDefinitionName());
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

    public function testManagerAppliesRunSettings(): void
    {
        $container = $this->container(['settings' => [
            'class' => SettingsWorkflow::class,
            'max_steps' => 7,
            'lease_timeout' => 120,
            'retain_completion' => true,
            'tag' => 'batch-1',
        ]]);

        /** @var SettingsWorkflow $workflow */
        $workflow = $this->manager($container)->make('settings', 'run-settings');

        $this->assertSame(7, $workflow->configuredMaxSteps());
        $this->assertSame(120, $workflow->configuredLeaseTimeout());
        $this->assertTrue($workflow->retainsCompletion());
        $this->assertSame('batch-1', $workflow->configuredTag());
    }

    public function testManagerRunsConfiguredMiddleware(): void
    {
        RecordingMiddleware::reset();

        $container = $this->container(['settings' => [
            'class' => SettingsWorkflow::class,
            'middleware' => [RecordingMiddleware::class],
            'node_middleware' => [SettingsNode::class => [RecordingMiddleware::class]],
        ]]);

        $this->manager($container)->make('settings', 'run-middleware')->start(['input' => 'a']);

        $this->assertSame(2, RecordingMiddleware::$before);
        $this->assertSame(2, RecordingMiddleware::$after);
    }

    public function testManagerRejectsInvalidMiddleware(): void
    {
        $container = $this->container(['settings' => [
            'class' => SettingsWorkflow::class,
            'middleware' => [stdClass::class],
        ]]);

        $this->expectException(AiException::class);

        $this->manager($container)->make('settings', 'run-bad');
    }

    public function testRetryableNodeRetriesUntilSuccess(): void
    {
        RetryNode::reset();
        RetryNode::$failures = 2;
        RetryWorkflow::$attempts = 3;
        RetryWorkflow::$delay = 0;
        RetryWorkflow::$filter = null;

        $workflow = new RetryWorkflow();
        $workflow->setWorkflowId('retry-1');
        $workflow->setPersistence(new InMemoryPersistence());

        $state = $workflow->start();

        $this->assertSame(3, RetryNode::$runs);
        $this->assertSame(3, $state->get('done'));
    }

    public function testRetryableNodeGivesUpAfterAttempts(): void
    {
        RetryNode::reset();
        RetryNode::$failures = 5;
        RetryWorkflow::$attempts = 2;
        RetryWorkflow::$delay = 0;
        RetryWorkflow::$filter = null;

        $workflow = new RetryWorkflow();
        $workflow->setWorkflowId('retry-2');
        $workflow->setPersistence(new InMemoryPersistence());

        try {
            $workflow->start();
            $this->fail('The node should have thrown.');
        } catch (RuntimeException) {
        }

        $this->assertSame(2, RetryNode::$runs);
    }

    public function testRetryableNodeFilterStopsRetry(): void
    {
        RetryNode::reset();
        RetryNode::$failures = 5;
        RetryWorkflow::$attempts = 3;
        RetryWorkflow::$delay = 0;
        RetryWorkflow::$filter = static fn (Throwable $e): bool => ! $e instanceof RuntimeException;

        $workflow = new RetryWorkflow();
        $workflow->setWorkflowId('retry-3');
        $workflow->setPersistence(new InMemoryPersistence());

        try {
            $workflow->start();
            $this->fail('The node should have thrown.');
        } catch (RuntimeException) {
        }

        $this->assertSame(1, RetryNode::$runs);
    }

    public function testRetryMiddlewareAppliesNodePolicy(): void
    {
        RetryNode::reset();
        RetryNode::$failures = 2;

        $container = $this->container(
            ['retry' => [
                'class' => RetryMiddlewareWorkflow::class,
                'node_middleware' => [RetryNode::class => [RetryMiddleware::class]],
            ]],
            null,
            ['retry' => ['attempts' => 3, 'delay' => 0]]
        );

        $workflow = $this->manager($container)->make('retry', 'retry-middleware');

        $state = $workflow->start();

        $this->assertSame(3, RetryNode::$runs);
        $this->assertSame(3, $state->get('done'));
    }

    public function testRetryableStreamNodeReplaysAfterFailure(): void
    {
        RetryStreamNode::reset();
        RetryStreamNode::$failures = 1;

        $workflow = new RetryStreamWorkflow();
        $workflow->setWorkflowId('retry-stream');
        $workflow->setPersistence(new InMemoryPersistence());

        $stream = $workflow->startStream();
        $chunks = iterator_to_array($stream);
        $state = $stream->getReturn();

        $this->assertSame(2, RetryStreamNode::$runs);
        // 失败尝试的分片被丢弃，只保留成功尝试的输出
        $this->assertCount(1, $chunks);
        $this->assertSame('chunk-2', $chunks[0]->content ?? null);
        $this->assertSame(2, $state->get('done'));
    }

    public function testRetryAfterResumeKeepsTheDeliveredAnswer(): void
    {
        $workflow = new RetryAfterResumeWorkflow();

        RetryAfterResumeNode::reset();
        RetryAfterResumeNode::$failures = 2;

        $workflow->setWorkflowId('retry-resume');
        $workflow->setPersistence(new InMemoryPersistence());

        $state = $workflow->start();

        $this->assertTrue($state->isInterrupted());

        $resumed = $workflow->resume(['answer' => 'ok']);

        $this->assertSame(3, RetryAfterResumeNode::$runs);
        $this->assertSame('ok', $resumed->get('answer'));
    }

    public function testParallelWorkflowJoinsBranchResults(): void
    {
        $workflow = new ParallelWorkflow();
        $workflow->setWorkflowId('parallel-1');
        $workflow->setPersistence(new InMemoryPersistence());

        $state = $workflow->start(['input' => 'x']);

        $this->assertSame(['a' => 'A:x', 'b' => 'B:x'], $state->get('branches'));
    }

    public function testParallelWorkflowSupportsAsyncBranchRunner(): void
    {
        $container = $this->container(['parallel' => [
            'class' => ParallelWorkflow::class,
            'branch_runner' => 'async',
        ]]);

        if (! function_exists('Amp\async')) {
            $this->expectException(AiException::class);

            $this->manager($container)->make('parallel', 'parallel-async');

            return;
        }

        $workflow = $this->manager($container)->make('parallel', 'parallel-async');

        $state = $workflow->start(['input' => 'y']);

        $this->assertSame(['a' => 'A:y', 'b' => 'B:y'], $state->get('branches'));
    }

    public function testParallelWorkflowAcceptsCustomBranchRunner(): void
    {
        $container = $this->container(['parallel' => [
            'class' => ParallelWorkflow::class,
            'branch_runner' => SequentialBranchRunner::class,
        ]]);

        $workflow = $this->manager($container)->make('parallel', 'parallel-custom');

        $state = $workflow->start(['input' => 'z']);

        $this->assertSame(['a' => 'A:z', 'b' => 'B:z'], $state->get('branches'));
    }

    public function testParallelAutoFallsBackWithoutCoroutine(): void
    {
        $container = $this->container(['parallel' => [
            'class' => ParallelWorkflow::class,
            'branch_runner' => 'auto',
        ]]);

        $workflow = $this->manager($container)->make('parallel', 'parallel-auto');

        $state = $workflow->start(['input' => 'q']);

        $this->assertSame(['a' => 'A:q', 'b' => 'B:q'], $state->get('branches'));
    }

    public function testEngineBranchRunnerUsesCoroutineBindings(): void
    {
        FakeCoroutine::$created = 0;

        $container = $this->container(['parallel' => [
            'class' => ParallelWorkflow::class,
            'branch_runner' => 'engine',
        ]]);

        $container->bind(CoroutineInterface::class, new FakeCoroutine());
        $container->bind(ChannelFactoryInterface::class, new FakeChannelFactory());

        $workflow = $this->manager($container)->make('parallel', 'parallel-engine');
        $stream = $workflow->startStream(['input' => 'z']);
        $chunks = iterator_to_array($stream);
        $state = $stream->getReturn();

        $this->assertCount(2, $chunks);
        $this->assertSame(['a' => 'A:z', 'b' => 'B:z'], $state->get('branches'));
        $this->assertSame(2, FakeCoroutine::$created);
    }

    public function testAutoFallsBackToSequentialForFilePersistence(): void
    {
        FakeCoroutine::$created = 0;

        $container = $this->container(
            ['parallel' => [
                'class' => ParallelWorkflow::class,
                'branch_runner' => 'auto',
                'persistence' => 'file',
            ]],
            null,
            ['stores' => [
                'file' => [
                    'driver' => 'file',
                    'directory' => LARMIAS_RUNTIME_PATH . '/workflow-file-' . uniqid(),
                ],
            ]]
        );

        $container->bind(CoroutineInterface::class, new FakeCoroutine());
        $container->bind(ChannelFactoryInterface::class, new FakeChannelFactory());

        $workflow = $this->manager($container)->make('parallel', 'parallel-file-auto');
        $state = $workflow->start(['input' => 'f']);

        $this->assertSame(['a' => 'A:f', 'b' => 'B:f'], $state->get('branches'));
        $this->assertSame(0, FakeCoroutine::$created);
    }

    public function testEngineBranchRunnerRejectsFilePersistence(): void
    {
        $container = $this->container(
            ['parallel' => [
                'class' => ParallelWorkflow::class,
                'branch_runner' => 'engine',
                'persistence' => 'file',
            ]],
            null,
            ['stores' => [
                'file' => [
                    'driver' => 'file',
                    'directory' => LARMIAS_RUNTIME_PATH . '/workflow-file-' . uniqid(),
                ],
            ]]
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('concurrency-safe');

        $this->manager($container)->make('parallel', 'parallel-file-engine');
    }

    public function testEngineBranchRunnerRejectsCachePersistence(): void
    {
        $container = $this->container(
            ['parallel' => [
                'class' => ParallelWorkflow::class,
                'branch_runner' => 'engine',
                'persistence' => 'cache',
            ]],
            null,
            ['stores' => ['cache' => ['driver' => 'cache']]]
        );

        $container->bind(CacheInterface::class, new Cache(new Memory(new Container(), [])));

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('concurrency-safe');

        $this->manager($container)->make('parallel', 'parallel-cache-engine');
    }

    public function testAutoFallsBackToSequentialForCachePersistence(): void
    {
        FakeCoroutine::$created = 0;

        $container = $this->container(
            ['parallel' => [
                'class' => ParallelWorkflow::class,
                'branch_runner' => 'auto',
                'persistence' => 'cache',
            ]],
            null,
            ['stores' => ['cache' => ['driver' => 'cache']]]
        );

        $container->bind(CacheInterface::class, new Cache(new Memory(new Container(), [])));
        $container->bind(CoroutineInterface::class, new FakeCoroutine());
        $container->bind(ChannelFactoryInterface::class, new FakeChannelFactory());

        $workflow = $this->manager($container)->make('parallel', 'parallel-cache-auto');
        $state = $workflow->start(['input' => 'c']);

        $this->assertSame(['a' => 'A:c', 'b' => 'B:c'], $state->get('branches'));
        $this->assertSame(0, FakeCoroutine::$created);
    }

    public function testAsyncBranchRunnerRejectsFilePersistence(): void
    {
        $container = $this->container(
            ['parallel' => [
                'class' => ParallelWorkflow::class,
                'branch_runner' => 'async',
                'persistence' => 'file',
            ]],
            null,
            ['stores' => [
                'file' => [
                    'driver' => 'file',
                    'directory' => LARMIAS_RUNTIME_PATH . '/workflow-file-' . uniqid(),
                ],
            ]]
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('concurrency-safe');

        $this->manager($container)->make('parallel', 'parallel-file-async');
    }

    public function testEngineBranchRunnerRequiresCoroutineSupport(): void
    {
        $container = $this->container(['parallel' => [
            'class' => ParallelWorkflow::class,
            'branch_runner' => 'engine',
        ]]);

        $workflow = $this->manager($container)->make('parallel', 'parallel-engine-missing');

        $this->expectException(AiException::class);

        $workflow->start(['input' => 'x']);
    }

    public function testEngineBranchRunnerPropagatesBranchFailure(): void
    {
        BranchANode::$fail = true;

        try {
            $container = $this->container(['parallel' => [
                'class' => ParallelWorkflow::class,
                'branch_runner' => 'engine',
            ]]);

            $container->bind(CoroutineInterface::class, new FakeCoroutine());
            $container->bind(ChannelFactoryInterface::class, new FakeChannelFactory());

            $workflow = $this->manager($container)->make('parallel', 'parallel-engine-fail');

            $this->expectException(RuntimeException::class);

            $workflow->start(['input' => 'z']);
        } finally {
            BranchANode::$fail = false;
        }
    }

    public function testParallelForkRejectsDuplicateBranchNames(): void
    {
        $node = new class extends ParallelNode {
            public function forkItems(iterable $items, Closure $factory): ParallelEvent
            {
                return $this->forkEach(ParallelFork::class, $items, $factory);
            }
        };

        $this->expectException(WorkflowException::class);

        $node->forkItems(['x', 'y'], static fn (): array => ['dup', new BranchA('x')]);
    }

    public function testWaitNodeSuspendsAndResumes(): void
    {
        $workflow = new WaitWorkflow();
        $workflow->setWorkflowId('wait-1');
        $workflow->setPersistence(new InMemoryPersistence());

        $state = $workflow->start();

        $this->assertTrue($state->isInterrupted());

        $request = $workflow->pending();

        $this->assertInstanceOf(WaitForEventRequest::class, $request);
        $this->assertSame('decision', $request->getEventName());

        $resumed = $workflow->resume(['answer' => 'ok']);

        $this->assertSame('ok', $resumed->get('answer'));
    }

    public function testDelayNodeResumesWhenWakeTimeIsDue(): void
    {
        $workflow = new DelayWorkflow();
        $workflow->setWorkflowId('delay-1');
        $workflow->setPersistence(new InMemoryPersistence());

        $state = $workflow->start();

        $this->assertTrue($state->isInterrupted());
        $this->assertInstanceOf(SleepUntilRequest::class, $workflow->pending());

        $resumed = $workflow->resume();

        $this->assertTrue($resumed->get('woke'));
    }

    public function testTimerAutoResumesDelayWorkflow(): void
    {
        $container = $this->container(['delay' => [
            'class' => DelayWorkflow::class,
            'retain_completion' => true,
        ]]);

        [$manager, $timer] = $this->autoResumeManager($container);

        $workflow = $manager->make('delay', 'delay-auto');
        $state = $workflow->start();

        $this->assertTrue($state->isInterrupted());
        $this->assertCount(1, $timer->timers);

        $timer->fire(array_key_first($timer->timers));

        $snapshot = $manager->status('delay', 'delay-auto');

        $this->assertNotNull($snapshot);
        $this->assertSame(WorkflowStatus::Completed, $snapshot->status);
        $this->assertCount(0, $timer->timers);
    }

    public function testTimerAutoResumesExpiredWait(): void
    {
        $container = $this->container(['wait' => [
            'class' => WaitExpiresWorkflow::class,
            'retain_completion' => true,
        ]]);

        [$manager, $timer] = $this->autoResumeManager($container);

        $state = $manager->make('wait', 'wait-expires')->start();

        $this->assertTrue($state->isInterrupted());
        $this->assertCount(1, $timer->timers);

        $timer->fire(array_key_first($timer->timers));

        $snapshot = $manager->status('wait', 'wait-expires');

        $this->assertNotNull($snapshot);
        $this->assertSame(WorkflowStatus::Completed, $snapshot->status);
    }

    public function testTimerAutoResumeCanBeDisabled(): void
    {
        $container = $this->container(
            ['delay' => ['class' => DelayWorkflow::class]],
            null,
            ['timer' => ['auto_resume' => false]]
        );

        [$manager, $timer] = $this->autoResumeManager($container);

        $manager->make('delay', 'delay-no-auto')->start();

        $this->assertCount(0, $timer->timers);
    }

    public function testApprovalNodeCarriesActionsAndDecisions(): void
    {
        $workflow = new ApprovalWorkflow();
        $workflow->setWorkflowId('approval-1');
        $workflow->setPersistence(new InMemoryPersistence());

        $state = $workflow->start();

        $this->assertTrue($state->isInterrupted());

        $request = $workflow->pending();

        $this->assertInstanceOf(ApprovalRequest::class, $request);
        $this->assertSame('确认继续？', $request->getMessage());
        $this->assertSame('review', $request->getActions()[0]->id);

        $resumed = $workflow->resume(['review' => 'approve']);

        $this->assertSame('approve', $resumed->get('decision'));
    }

    public function testExpiredApprovalIsNotTreatedAsApproved(): void
    {
        ApprovalExpiresNodeFixture::$decision = null;

        $container = $this->container(['approval' => [
            'class' => ApprovalExpiresWorkflow::class,
            'retain_completion' => true,
        ]]);

        [$manager, $timer] = $this->autoResumeManager($container);

        $state = $manager->make('approval', 'approval-expires')->start();

        $this->assertTrue($state->isInterrupted());
        $this->assertCount(1, $timer->timers);

        $timer->fire(array_key_first($timer->timers));

        $snapshot = $manager->status('approval', 'approval-expires');

        $this->assertNotNull($snapshot);
        $this->assertSame(WorkflowStatus::Completed, $snapshot->status);
        $this->assertSame('timeout', ApprovalExpiresNodeFixture::$decision);
    }

    public function testManagerStatusAndAcknowledgeRetainedCompletion(): void
    {
        $container = $this->container(['report' => [
            'class' => TextWorkflow::class,
            'retain_completion' => true,
            'tag' => 'batch-1',
        ]]);

        $manager = $this->sharedManager($container);
        $manager->make('report', 'run-keep')->start(['input' => 'a']);

        $snapshot = $manager->status('report', 'run-keep');

        $this->assertNotNull($snapshot);
        $this->assertSame(WorkflowStatus::Completed, $snapshot->status);
        $this->assertSame('batch-1', $snapshot->tag);

        $manager->acknowledge('report', 'run-keep');

        $this->assertNull($manager->status('report', 'run-keep'));
    }

    public function testManagerResumesSuspendedRun(): void
    {
        $container = $this->container(['ask' => ['class' => InterruptWorkflow::class]]);
        $manager = $this->sharedManager($container);

        $state = $manager->make('ask', 'run-ask')->start();

        $this->assertTrue($state->isInterrupted());
        $this->assertNotNull($manager->status('ask', 'run-ask'));

        $resumed = $manager->resume('ask', ['answer' => 'ok'], 'run-ask');

        $this->assertSame('ok', $resumed->get('answer'));
        $this->assertNull($manager->status('ask', 'run-ask'));
    }

    public function testManagerAbandonsSuspendedRun(): void
    {
        $container = $this->container(['ask' => ['class' => InterruptWorkflow::class]]);
        $manager = $this->sharedManager($container);

        $manager->make('ask', 'run-abandon')->start();

        $this->assertTrue($manager->abandon('ask', 'run-abandon'));
        $this->assertNull($manager->status('ask', 'run-abandon'));
    }

    public function testStartStreamYieldsRawChunks(): void
    {
        $workflow = new StreamWorkflow();
        $workflow->setWorkflowId('stream-1');
        $workflow->setPersistence(new InMemoryPersistence());

        $events = iterator_to_array($workflow->startStream());

        $this->assertCount(2, $events);
        $this->assertInstanceOf(TextChunk::class, $events[0]);
        $this->assertSame('hello ', $events[0]->content);
    }

    public function testStartStreamSseFramesDeltasAndDone(): void
    {
        $workflow = new StreamWorkflow();
        $workflow->setWorkflowId('stream-2');
        $workflow->setPersistence(new InMemoryPersistence());

        $body = implode('', iterator_to_array($workflow->startStreamSse()));

        $this->assertStringContainsString("event: delta\ndata: {\"text\":\"hello \"}", $body);
        $this->assertStringContainsString('event: done', $body);
        $this->assertStringContainsString('"status":"completed"', $body);
    }

    public function testStreamSseReportsNodeFailure(): void
    {
        BoomNode::$fail = true;

        $workflow = new FailingWorkflow();
        $workflow->setWorkflowId('stream-error');
        $workflow->setPersistence(new InMemoryPersistence());

        $body = implode('', iterator_to_array($workflow->startStreamSse()));

        $this->assertStringContainsString('event: error', $body);
        $this->assertStringContainsString('boom', $body);
        $this->assertStringNotContainsString('event: done', $body);
    }

    public function testAgentNodeStreamsChunksIntoState(): void
    {
        $container = $this->container([], new FakeAgentManager());
        ApplicationContext::setContainer($container);

        $workflow = new AgentStreamWorkflow();
        $workflow->setWorkflowId('agent-stream');
        $workflow->setPersistence(new InMemoryPersistence());

        $frames = [];
        $stream = $workflow->startStreamSse();

        foreach ($stream as $frame) {
            $frames[] = $frame;
        }

        $state = $stream->getReturn();
        $body = implode('', $frames);

        $this->assertStringContainsString('event: delta', $body);
        $this->assertStringContainsString('"text":"part-1"', $body);
        $this->assertNotNull($state);
        $this->assertSame('part-1part-2', $state->get('last_output'));
        $this->assertSame('part-1part-2', $state->get('agent_outputs')['researcher']);
    }

    public function testStreamSseEmitsInterruptAndSuspendedStatus(): void
    {
        $workflow = new InterruptWorkflow();
        $workflow->setWorkflowId('stream-interrupt');
        $workflow->setPersistence(new InMemoryPersistence());

        $body = implode('', iterator_to_array($workflow->startStreamSse()));

        $this->assertStringContainsString('event: interrupt', $body);
        $this->assertStringContainsString('"status":"suspended"', $body);
    }

    /**
     * @param array<string, mixed> $definitions
     * @param array<string, mixed> $workflow
     */
    protected function container(array $definitions = [], ?FakeAgentManager $agents = null, array $workflow = []): Container
    {
        $config = new Config(['ai' => [
            'workflow' => $workflow + [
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

    /**
     * 多次 make() 共享同一个内存持久化，验证跨调用生命周期.
     */
    protected function sharedManager(Container $container): WorkflowManagerInterface
    {
        $this->sharedPersistence ??= new InMemoryPersistence();

        return new WorkflowManager(
            $container,
            $container->get(ConfigInterface::class),
            new SharedPersistenceFactory(
                $container,
                $container->get(ConfigInterface::class),
                $this->sharedPersistence
            )
        );
    }

    /**
     * @return array{0: WorkflowManagerInterface, 1: FakeTimer}
     */
    protected function autoResumeManager(Container $container): array
    {
        $timer = new FakeTimer();
        $container->bind(TimerInterface::class, $timer);
        $container->bind(
            WorkflowAutoResumeInterface::class,
            new WorkflowTimer($container, $container->get(ConfigInterface::class))
        );

        $manager = $this->sharedManager($container);
        $container->bind(WorkflowManagerInterface::class, $manager);

        return [$manager, $timer];
    }
}
