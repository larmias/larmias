<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow;

use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Workflow\Contracts\WorkflowAutoResumeInterface;
use Larmias\Ai\Workflow\Contracts\WorkflowManagerInterface;
use Larmias\Ai\Workflow\Executor\EngineBranchRunner;
use Larmias\Ai\Workflow\Persistence\ConcurrentPersistenceInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use NeuronAI\Workflow\Executor\AsyncBranchRunner;
use NeuronAI\Workflow\Executor\BranchRunner;
use NeuronAI\Workflow\Executor\SequentialBranchRunner;
use NeuronAI\Workflow\Middleware\WorkflowMiddleware;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use NeuronAI\Workflow\Persistence\PersistenceInterface;
use NeuronAI\Workflow\WorkflowRunSnapshot;
use NeuronAI\Workflow\WorkflowState;
use Psr\EventDispatcher\EventDispatcherInterface;

use function array_key_exists;
use function bin2hex;
use function class_exists;
use function function_exists;
use function is_array;
use function is_string;
use function random_bytes;
use function sprintf;
use function strtolower;

/**
 * 工作流装配器：负责运行状态持久化、运行标识、运行参数与事件注入。
 */
class WorkflowManager implements WorkflowManagerInterface
{
    public function __construct(
        protected ContainerInterface $container,
        protected ConfigInterface $config,
        protected PersistenceFactory $persistence,
    ) {
    }

    /**
     * @throws AiException
     */
    public function make(string $name, ?string $runId = null, bool $requireRunId = false, bool $withRunSettings = true): Workflow
    {
        // 允许直接用类名装配，仍按配置里的别名命中 persistence / run / max_steps 等设置
        $key = $this->resolveName($name);
        $settings = (array) $this->config->get('ai.workflow.definitions.' . $key, []);
        $class = (string) ($settings['class'] ?? $name);

        if (! class_exists($class)) {
            throw new AiException(sprintf('AI workflow [%s] is not configured: class [%s] does not exist.', $name, $class));
        }

        $workflow = $this->container->make($class, [], true);

        if (! $workflow instanceof Workflow) {
            throw new AiException(sprintf('AI workflow [%s] must extend %s.', $class, Workflow::class));
        }

        $persistence = $this->persistence->make(isset($settings['persistence']) ? (string) $settings['persistence'] : null);

        $resolved = $runId === null || $runId === '' ? $this->resolveRunId($settings) : $runId;

        if ($resolved === null) {
            // 只读与恢复类调用不能落到随机标识上，否则操作会静默作用在空分区
            if ($requireRunId) {
                throw new AiException(sprintf(
                    'AI workflow [%s] needs a run id: pass it explicitly or configure a context key.',
                    $name
                ));
            }

            $resolved = 'wf-' . bin2hex(random_bytes(8));
        }

        $workflow->setWorkflowId($resolved);
        $workflow->setPersistence($persistence);
        $workflow->setDefinitionName($key);

        if ($this->container->has(WorkflowAutoResumeInterface::class) || $this->container->exists(WorkflowAutoResumeInterface::class)) {
            $autoResume = $this->container->get(WorkflowAutoResumeInterface::class);

            if ($autoResume instanceof WorkflowAutoResumeInterface) {
                $workflow->setAutoResume($autoResume);
            }
        }

        if ($this->container->has(EventDispatcherInterface::class)) {
            /** @var EventDispatcherInterface $dispatcher */
            $dispatcher = $this->container->get(EventDispatcherInterface::class);

            $workflow->setEventDispatcher($dispatcher);
        }

        // 只读调用不需要运行期设置：分支执行器配置有误时 status() 不应该跟着失败
        if ($withRunSettings) {
            $this->applySettings($workflow, $settings, $persistence);
        }

        return $workflow;
    }

    /**
     * @throws AiException
     */
    public function status(string $name, ?string $runId = null): ?WorkflowRunSnapshot
    {
        return $this->make($name, $runId, true, false)->inspect();
    }

    /**
     * @param null|array<string, mixed> $payload
     * @throws AiException
     */
    public function resume(string $name, ?array $payload = null, ?string $runId = null): WorkflowState
    {
        return $this->make($name, $runId, true)->resume($payload);
    }

    /**
     * @throws AiException
     */
    public function abandon(string $name, ?string $runId = null): bool
    {
        return $this->make($name, $runId, true)->abandon();
    }

    /**
     * @throws AiException
     */
    public function acknowledge(string $name, ?string $runId = null): void
    {
        $workflow = $this->make($name, $runId, true, false);
        $snapshot = $workflow->inspect();

        if ($snapshot === null) {
            return;
        }

        $workflow->acknowledge($snapshot->runId);
    }

    /**
     * 配置别名或类名：类名能反查到别名时返回别名.
     */
    protected function resolveName(string $name): string
    {
        if ($this->config->get('ai.workflow.definitions.' . $name) !== null) {
            return $name;
        }

        foreach ((array) $this->config->get('ai.workflow.definitions', []) as $alias => $settings) {
            if (is_array($settings) && ($settings['class'] ?? null) === $name) {
                return (string) $alias;
            }
        }

        return $name;
    }

    /**
     * 运行标识优先级：显式传入 > 配置的上下文字段；都拿不到时返回 null，由调用方决定生成还是报错.
     * @param array<string, mixed> $settings
     */
    protected function resolveRunId(array $settings): ?string
    {
        $key = isset($settings['run']) ? (string) $settings['run'] : '';

        if ($key !== '' && $this->container->has(ContextInterface::class)) {
            /** @var ContextInterface $context */
            $context = $this->container->get(ContextInterface::class);
            $value = $context->get($key);

            if ($value !== null && $value !== '') {
                return (string) $value;
            }
        }

        return null;
    }

    /**
     * 应用运行参数与中间件配置.
     * @param array<string, mixed> $settings
     * @throws AiException
     */
    protected function applySettings(Workflow $workflow, array $settings, PersistenceInterface $persistence): void
    {
        if (! empty($settings['max_steps'])) {
            $workflow->setMaxSteps((int) $settings['max_steps']);
        }

        if (array_key_exists('lease_timeout', $settings)) {
            $workflow->setLeaseTimeout($settings['lease_timeout'] === null ? null : (int) $settings['lease_timeout']);
        }

        if (isset($settings['retain_completion'])) {
            $workflow->retainCompletionUntilAcknowledged((bool) $settings['retain_completion']);
        }

        if (isset($settings['tag']) && (string) $settings['tag'] !== '') {
            $workflow->setRunTag((string) $settings['tag']);
        }

        $workflow->setBranchRunner($this->branchRunner($settings['branch_runner'] ?? 'auto', $persistence));

        $this->applyMiddleware($workflow, $settings);
    }

    /**
     * 解析分支执行器：auto / engine / sequential / async，或实现 BranchRunner 的类名.
     * @throws AiException
     */
    protected function branchRunner(mixed $runner, PersistenceInterface $persistence): BranchRunner
    {
        if ($runner instanceof BranchRunner) {
            return $runner;
        }

        if (! is_string($runner) || $runner === '') {
            throw new AiException('AI workflow branch_runner must be auto, engine, sequential, async or a class name.');
        }

        $name = strtolower($runner);
        $concurrent = $this->persistenceSupportsConcurrency($persistence);

        if ($name === 'auto') {
            return $concurrent
                ? new EngineBranchRunner($this->container, true)
                : new SequentialBranchRunner();
        }

        if ($name === 'engine' || $name === 'coroutine') {
            if (! $concurrent) {
                throw new AiException(
                    'AI workflow branch_runner [engine] requires a concurrency-safe persistence backend '
                    . 'whose commits do not yield the coroutine (in-memory).'
                );
            }

            return new EngineBranchRunner($this->container, false);
        }

        if ($name === 'sequential' || $name === 'sync') {
            return new SequentialBranchRunner();
        }

        if ($name === 'async' || $name === 'concurrent' || $name === 'parallel') {
            if (! $concurrent) {
                throw new AiException(
                    'AI workflow branch_runner [async] requires a concurrency-safe persistence backend '
                    . 'whose commits do not yield the coroutine (in-memory).'
                );
            }

            if (! function_exists('Amp\async')) {
                throw new AiException('AI workflow branch_runner [async] requires amphp/amp.');
            }

            return new AsyncBranchRunner();
        }

        if (! class_exists($runner)) {
            throw new AiException(sprintf('AI workflow branch runner [%s] does not exist.', $runner));
        }

        $instance = $this->container->make($runner, [], true);

        if (! $instance instanceof BranchRunner) {
            throw new AiException(sprintf(
                'AI workflow branch runner [%s] must implement %s.',
                $runner,
                BranchRunner::class
            ));
        }

        return $instance;
    }

    /**
     * 并行分支共用同一个运行状态存储，vendor 用共享的控制快照做 CAS 期望值：
     * 只要提交过程会让出协程（任何带 I/O 的后端），后提交的分支就会覆盖先提交的控制记录，
     * 审批与等待中断会被静默丢弃。因此只有提交不让出协程的内存后端才允许并发分支.
     */
    protected function persistenceSupportsConcurrency(PersistenceInterface $persistence): bool
    {
        if ($persistence instanceof ConcurrentPersistenceInterface) {
            return $persistence->supportsConcurrentBranches();
        }

        return $persistence instanceof InMemoryPersistence;
    }

    /**
     * 挂载全局与节点级中间件.
     * @param array<string, mixed> $settings
     * @throws AiException
     */
    protected function applyMiddleware(Workflow $workflow, array $settings): void
    {
        foreach ((array) ($settings['middleware'] ?? []) as $class) {
            $workflow->addGlobalMiddleware($this->middleware($class));
        }

        foreach ((array) ($settings['node_middleware'] ?? []) as $node => $list) {
            $classes = is_array($list) ? $list : [$list];

            foreach ($classes as $class) {
                $workflow->addMiddleware((string) $node, $this->middleware($class));
            }
        }
    }

    /**
     * @throws AiException
     */
    protected function middleware(mixed $class): WorkflowMiddleware
    {
        if (! is_string($class) || $class === '') {
            throw new AiException('AI workflow middleware entries must be non-empty class names.');
        }

        $middleware = $this->container->make($class, [], true);

        if (! $middleware instanceof WorkflowMiddleware) {
            throw new AiException(sprintf(
                'AI workflow middleware [%s] must implement %s.',
                $class,
                WorkflowMiddleware::class
            ));
        }

        return $middleware;
    }
}
