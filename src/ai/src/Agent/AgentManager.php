<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent;

use Generator;
use Larmias\Ai\Agent\Contracts\AgentInterface;
use Larmias\Ai\Agent\Contracts\AgentManagerInterface;
use Larmias\Ai\Agent\Events\AgentRunFinished;
use Larmias\Ai\Agent\Memory\MessageUsageStoreInterface;
use Larmias\Ai\Agent\Memory\StoreFactory;
use Larmias\Ai\Agent\Memory\ThreadIndexInterface;
use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Ai\Agent\RAG\Embeddings\EmbeddingsFactory;
use Larmias\Ai\Agent\RAG\RagAgent;
use Larmias\Ai\Agent\RAG\VectorStore\VectorStoreFactory;
use Larmias\Ai\Agent\Skills\SkillManager;
use Larmias\Ai\Agent\Tools\ToolResolver;
use Larmias\Ai\Agent\Tools\TruncatingTool;
use Larmias\Ai\Contracts\AiManagerInterface;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Contracts\McpManagerInterface;
use Larmias\Ai\Support\AgentAlias;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use NeuronAI\Agent\Agent as NeuronAgent;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Agent\Interrupt\ToolResultsRequest;
use NeuronAI\Agent\Middleware\Summarization;
use NeuronAI\Agent\Middleware\ToolSearchMiddleware;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Observability\LogListener;
use NeuronAI\Observability\ObservabilityEvent;
use NeuronAI\RAG\RAG as NeuronRag;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Tools\ToolInterface;
use NeuronAI\Tools\Toolkits\ToolkitInterface;
use NeuronAI\Workflow\Middleware\WorkflowMiddleware;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use NeuronAI\Workflow\WorkflowRunSnapshot;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Throwable;

use function array_key_exists;
use function array_merge;
use function array_values;
use function bin2hex;
use function class_exists;
use function get_debug_type;
use function in_array;
use function is_string;
use function microtime;
use function random_bytes;
use function sprintf;

/**
 * Agent 装配器：负责提供者、工具、会话存储、线程与事件的注入。
 *
 * Agent 持有一次执行的状态，因此每次调用都返回新实例，不能跨请求复用。
 */
class AgentManager implements AgentManagerInterface
{
    public function __construct(
        protected ContainerInterface $container,
        protected ConfigInterface $config,
        protected AiManagerInterface $ai,
        protected ToolResolver $tools,
        protected StoreFactory $stores,
        protected PersistenceFactory $persistence,
        protected SkillManager $skills,
        protected EmbeddingsFactory $embeddings,
        protected VectorStoreFactory $vectorStores,
        protected McpManagerInterface $mcp,
    ) {
    }

    /**
     * @throws AiException
     */
    public function make(string $name, ?string $threadId = null): AgentInterface
    {
        // 允许直接用类名装配，仍按配置里的别名命中 mcp / skills / provider 等设置
        $key = AgentAlias::resolve($this->config, $name);
        $settings = (array) $this->config->get('ai.agents.' . $key, []);
        $class = (string) ($settings['class'] ?? $name);

        if (! class_exists($class)) {
            throw new AiException(sprintf('AI agent [%s] is not configured: class [%s] does not exist.', $name, $class));
        }

        // Agent 持有一次执行的状态，必须每次新建，不能由容器复用
        $agent = $this->container->make($class, [], true);

        if (! $agent instanceof NeuronAgent || ! $agent instanceof AgentInterface) {
            throw new AiException(sprintf(
                'AI agent [%s] must extend %s or %s.',
                $class,
                Agent::class,
                RagAgent::class
            ));
        }

        /* @var NeuronAgent&AgentInterface $agent */

        // 容器会为构造函数的 WorkflowState 参数自动注入通用状态，这里纠正为 Agent 状态
        $agent->setState(new AgentState());
        // 跨请求恢复暂停中的运行，必须使用共享的持久化
        $agent->setPersistence($this->persistence->make(isset($settings['persistence']) ? (string) $settings['persistence'] : null));

        $provider = isset($settings['provider']) ? (string) $settings['provider'] : null;

        $agent->setProviderName($provider);
        $agent->setAiProvider($this->ai->provider($provider));
        $agent->setToolResolver($this->tools);
        $agent->setMessageStore($this->stores->make(isset($settings['memory']) ? (string) $settings['memory'] : null, $key));
        $agent->setThreadIndex($this->index($key));
        // 线程标识 "0" 是合法值，不能按空值处理
        $agent->setThreadId($threadId === null || $threadId === '' ? $this->resolveThreadId($settings) : $threadId);

        if (isset($settings['context_window'])) {
            $agent->setContextWindow((int) $settings['context_window']);
        }

        if (! empty($settings['max_steps'])) {
            $agent->setMaxSteps((int) $settings['max_steps']);
        }

        // null 表示关闭租约，0 才是非法值；isset() 会把这两种都跳过
        if (array_key_exists('lease_timeout', $settings)) {
            $agent->setLeaseTimeout($settings['lease_timeout'] === null ? null : (int) $settings['lease_timeout']);
        }

        if (isset($settings['history_trim_ratio'])) {
            $agent->setHistoryTrimRatio((float) $settings['history_trim_ratio']);
        }

        if (! empty($settings['tool_max_runs'])) {
            $agent->toolMaxRuns((int) $settings['tool_max_runs']);
        }

        if (! empty($settings['instructions'])) {
            $agent->setInstructions((string) $settings['instructions']);
        }

        if (! empty($settings['instructions_cache'])) {
            // 先固化提示词再标记缓存：子类 instructions() 每次返回新实例，直接标记会丢失
            $agent->setInstructions($agent->getInstructions()->cache());
        }

        // 技能在 Agent 自身声明的工具之后挂载，指南文本由 neuron 追加到系统提示词
        foreach ($this->skills->resolve($key) as $toolkit) {
            $agent->addTool($this->tools->wrapToolkit($toolkit));
        }

        // MCP 工具包与技能同层挂载：会话由 McpManager 按 worker 复用，未配置服务时不会建连
        foreach ($this->mcp->toolkits($key) as $toolkit) {
            $agent->addTool($this->tools->wrapToolkit($toolkit));
        }

        // RAG 与 Agent 平行继承 neuron 的基类，检索能力靠向量库与嵌入注入，缺一个都会在执行时抛错
        if ($agent instanceof NeuronRag) {
            $agent->setVectorStore($this->vectorStores->make(isset($settings['store']) ? (string) $settings['store'] : null));
            $agent->setEmbeddingsProvider($this->embeddings->make(isset($settings['embeddings']) ? (string) $settings['embeddings'] : null));
        }

        // 中间件最后挂载：tool_search 需要看到已注册的工具集合
        $this->applyMiddleware($agent, $settings);

        $this->withEventDispatcher($agent);
        $this->withLogging($agent);

        return $agent;
    }

    /**
     * @param array<Message>|Message|string $messages
     */
    public function chat(string $name, array|Message|string $messages, ?string $threadId = null): ?Message
    {
        return $this->make($name, $threadId)->chat($this->normalize($messages))->getMessage();
    }

    /**
     * @param array<Message>|Message|string $messages
     */
    public function stream(string $name, array|Message|string $messages, ?string $threadId = null): Generator
    {
        return yield from $this->make($name, $threadId)->stream($this->normalize($messages));
    }

    /**
     * 读取线程历史，$before 为消息 ID，返回该消息之前的最近 $limit 条.
     * @return array<Message>
     */
    public function history(string $name, string $threadId, ?int $limit = null, ?string $before = null): array
    {
        return $this->store($name)->loadAll($threadId, $limit, $before);
    }

    public function clear(string $name, string $threadId): void
    {
        // 走 Agent 对象：清空消息的同时必须放弃持久化里的暂停运行
        $this->make($name, $threadId)->resetConversation();
    }

    /**
     * 会话列表，按最近活跃时间倒序.
     * @return array<int, array{id: string, title: string, updated_at: int}>
     */
    public function threads(string $name, ?int $limit = null): array
    {
        return $this->index($name)->all($limit);
    }

    /**
     * 删除会话及其索引.
     */
    public function forgetThread(string $name, string $threadId): void
    {
        $this->clear($name, $threadId);
        $this->index($name)->forget($threadId);
    }

    /**
     * 线程累计用量，已归档消息也计入.
     * @return array{input: int, output: int, cached: int, reasoning: int, total: int, messages: int}
     */
    public function usage(string $name, string $threadId): array
    {
        $store = $this->store($name);

        if ($store instanceof MessageUsageStoreInterface) {
            return $store->usage($threadId);
        }

        $usage = ['input' => 0, 'output' => 0, 'cached' => 0, 'reasoning' => 0, 'total' => 0, 'messages' => 0];

        foreach ($store->loadAll($threadId) as $message) {
            ++$usage['messages'];

            $item = $message->getUsage();

            if ($item === null) {
                continue;
            }

            $usage['input'] += $item->inputTokens;
            $usage['output'] += $item->outputTokens;
            $usage['cached'] += $item->cachedInputTokens;
            $usage['reasoning'] += $item->reasoningTokens;
        }

        $usage['total'] = $usage['input'] + $usage['output'];

        return $usage;
    }

    /**
     * @param array<Message>|Message|string $messages
     */
    public function structured(
        string $name,
        array|Message|string $messages,
        ?string $class = null,
        int $maxRetries = 1,
        ?string $threadId = null,
    ): mixed {
        $class ??= $this->outputClass($name);

        if (! class_exists($class)) {
            throw new AiException(sprintf('AI structured output class [%s] does not exist.', $class));
        }

        return $this->make($name, $threadId)->structured($this->normalize($messages), $class, $maxRetries);
    }

    /**
     * 当前运行快照，没有运行过或已完成并释放时返回 null.
     */
    public function status(string $name, string $threadId): ?WorkflowRunSnapshot
    {
        return $this->make($name, $threadId)->inspect();
    }

    /**
     * 丢弃当前运行，已完成的运行需先 acknowledge；等待审批或工具结果的运行需先提交输入.
     */
    public function abandon(string $name, string $threadId): bool
    {
        return $this->make($name, $threadId)->abandon();
    }

    public function pending(string $name, string $threadId): array
    {
        $this->assertResumable($name);

        return $this->make($name, $threadId)->pendingApprovals();
    }

    public function decide(string $name, string $threadId, array $decisions): AgentState
    {
        $this->assertResumable($name);

        $agent = $this->make($name, $threadId);
        $startedAt = microtime(true);

        try {
            /** @var AgentState $state */
            $state = $agent->submitApprovalDecisions($decisions)->run();
        } catch (Throwable $e) {
            $agent->touchThread();

            throw $e;
        }

        $agent->finishRun($state, $startedAt);

        return $state;
    }

    public function decideStream(string $name, string $threadId, array $decisions): Generator
    {
        $this->assertResumable($name);

        $agent = $this->make($name, $threadId);
        $startedAt = microtime(true);

        try {
            /** @var AgentState $state */
            $state = yield from $agent->submitApprovalDecisions($decisions)->events();
        } catch (Throwable $e) {
            $agent->touchThread();

            throw $e;
        }

        $agent->finishRun($state, $startedAt);

        return $state;
    }

    public function approve(string $name, string $threadId): AgentState
    {
        return $this->decide($name, $threadId, $this->decisions($name, $threadId, 'approve'));
    }

    public function reject(string $name, string $threadId, ?string $reason = null): AgentState
    {
        $decision = $reason === null ? 'reject' : ['reject', $reason];

        return $this->decide($name, $threadId, $this->decisions($name, $threadId, $decision));
    }

    /**
     * 等待外部结果的工具调用，空数组表示没有暂停中的运行.
     * @return array<ToolCall>
     */
    public function pendingToolResults(string $name, string $threadId): array
    {
        $this->assertResumable($name);

        $run = $this->make($name, $threadId)->inspect();

        if ($run?->interrupt instanceof ToolResultsRequest) {
            return $run->interrupt->getToolCalls();
        }

        return [];
    }

    /**
     * 回填外部工具结果：调用 ID => ['result' => 结果] 或 ['error' => '说明'].
     * @param array<string, array{result?: mixed, error?: string}> $results
     */
    public function submitToolResults(string $name, string $threadId, array $results): AgentState
    {
        $this->assertResumable($name);

        $agent = $this->make($name, $threadId);
        $startedAt = microtime(true);

        try {
            /** @var AgentState $state */
            $state = $agent->submitToolResults($results)->run();
        } catch (Throwable $e) {
            $agent->touchThread();

            throw $e;
        }

        $agent->finishRun($state, $startedAt);

        return $state;
    }

    /**
     * 回填外部工具结果并以流式方式继续执行.
     * @param array<string, array{result?: mixed, error?: string}> $results
     */
    public function submitToolResultsStream(string $name, string $threadId, array $results): Generator
    {
        $this->assertResumable($name);

        $agent = $this->make($name, $threadId);
        $startedAt = microtime(true);

        try {
            /** @var AgentState $state */
            $state = yield from $agent->submitToolResults($results)->events();
        } catch (Throwable $e) {
            $agent->touchThread();

            throw $e;
        }

        $agent->finishRun($state, $startedAt);

        return $state;
    }

    /**
     * 恢复暂停的运行需要会话与运行状态都能跨请求读取，
     * 进程内的会话存储会让恢复后的历史出现消息序列断层。
     */
    protected function assertResumable(string $name): void
    {
        $key = AgentAlias::resolve($this->config, $name);
        $settings = (array) $this->config->get('ai.agents.' . $key, []);

        if ($this->persistence->make($settings['persistence'] ?? null) instanceof InMemoryPersistence) {
            throw new AiException(sprintf('Agent [%s] needs shared ai.workflow.persistence to resume approvals.', $name));
        }

        $memory = $settings['memory'] ?? $this->config->get('ai.memory.default', 'memory');

        if ($this->stores->make((string) $memory, $key) instanceof InMemoryMessageStore) {
            throw new AiException(sprintf(
                'Agent [%s] uses the in-memory conversation store, so a suspended run cannot be resumed. '
                . 'Configure a shared store (for example "cache") in ai.memory.',
                $name
            ));
        }
    }

    /**
     * 为当前所有待审动作生成同一决定.
     * @param array<int, string>|string $decision
     * @return array<string, mixed>
     */
    protected function decisions(string $name, string $threadId, array|string $decision): array
    {
        $decisions = [];

        /** @var Action $action */
        foreach ($this->pending($name, $threadId) as $action) {
            $decisions[$action->id] = $decision;
        }

        return $decisions;
    }

    /**
     * 把工具调用与推理事件转发到框架事件系统
     */
    protected function withEventDispatcher(NeuronAgent $agent): void
    {
        // 容器可能以实例形式绑定分发器，只有 has() 会漏掉这种绑定
        if (! $this->container->has(EventDispatcherInterface::class)
            && ! $this->container->exists(EventDispatcherInterface::class)) {
            return;
        }

        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = $this->container->get(EventDispatcherInterface::class);

        $agent->setEventDispatcher($dispatcher);
    }

    /**
     * 容器存在日志组件时，把 neuron 的可观测事件与运行结束事件写入日志.
     */
    protected function withLogging(NeuronAgent $agent): void
    {
        $settings = (array) $this->config->get('ai.logging', []);

        if (! ($settings['enabled'] ?? true)) {
            return;
        }

        if (! $this->container->has(LoggerInterface::class) && ! $this->container->exists(LoggerInterface::class)) {
            return;
        }

        $logger = $this->container->get(LoggerInterface::class);

        if (! $logger instanceof LoggerInterface) {
            return;
        }

        $level = (string) ($settings['level'] ?? LogLevel::DEBUG);

        $agent->subscribe(ObservabilityEvent::class, new LogListener($logger, $level));
        $agent->subscribe(AgentRunFinished::class, static function (AgentRunFinished $event) use ($logger, $level): void {
            $logger->log($level, 'agent.run.finished', [
                'agent' => $event->agent,
                'thread' => $event->threadId,
                'duration' => $event->duration,
                'usage' => $event->usage,
                'interrupted' => $event->interrupted,
                'steps' => $event->steps,
            ]);
        });
    }

    /**
     * 线程优先级：显式指定 > 配置的上下文字段 > Context 中的 ai.thread_id > 随机生成.
     * @param array<string, mixed> $settings
     */
    protected function resolveThreadId(array $settings): string
    {
        $context = $this->context();
        $key = isset($settings['thread']) ? (string) $settings['thread'] : '';

        if ($key !== '' && $context !== null) {
            $value = $context->get($key);

            if ($value !== null && $value !== '') {
                return (string) $value;
            }
        }

        if ($context !== null) {
            $value = $context->get('ai.thread_id');

            if ($value !== null && $value !== '') {
                return (string) $value;
            }
        }

        return 'agent-' . bin2hex(random_bytes(8));
    }

    protected function context(): ?ContextInterface
    {
        if (! $this->container->has(ContextInterface::class) && ! $this->container->exists(ContextInterface::class)) {
            return null;
        }

        return $this->container->get(ContextInterface::class);
    }

    /**
     * 会话存储按 Agent 配置里的 memory 解析，读历史与用量不需要装配 Agent.
     */
    protected function store(string $name): MessageStoreInterface
    {
        $key = AgentAlias::resolve($this->config, $name);
        $settings = (array) $this->config->get('ai.agents.' . $key, []);

        return $this->stores->make(isset($settings['memory']) ? (string) $settings['memory'] : null, $key);
    }

    /**
     * 结构化输出的默认 DTO 类名.
     */
    protected function outputClass(string $name): string
    {
        $key = AgentAlias::resolve($this->config, $name);
        $class = (string) $this->config->get('ai.agents.' . $key . '.output_class', '');

        if ($class === '') {
            throw new AiException(sprintf(
                'AI agent [%s] has no output_class configured for structured output.',
                $name
            ));
        }

        return $class;
    }

    /**
     * 线程索引按 Agent 配置里的 memory 解析.
     */
    protected function index(string $name): ThreadIndexInterface
    {
        $key = AgentAlias::resolve($this->config, $name);
        $settings = (array) $this->config->get('ai.agents.' . $key, []);

        return $this->stores->index(isset($settings['memory']) ? (string) $settings['memory'] : null, $key);
    }

    /**
     * 挂载 Agent 运行期中间件：显式声明的类、长会话压缩与工具按需加载.
     * @param array<string, mixed> $settings
     */
    protected function applyMiddleware(NeuronAgent $agent, array $settings): void
    {
        foreach ((array) ($settings['middleware'] ?? []) as $class) {
            if (! is_string($class) || $class === '') {
                throw new AiException('AI agent middleware entries must be non-empty class names.');
            }

            // 中间件持有单次装配的状态，每次新建
            $middleware = $this->container->make($class, [], true);

            if (! $middleware instanceof WorkflowMiddleware) {
                throw new AiException(sprintf(
                    'AI agent middleware [%s] must implement %s.',
                    $class,
                    WorkflowMiddleware::class
                ));
            }

            $agent->addGlobalMiddleware($middleware);
        }

        if (! empty($settings['summarize'])) {
            $summarize = (array) $settings['summarize'];

            // provider 传 null：摘要复用 Agent 自身的提供者
            $agent->addGlobalMiddleware(new Summarization(
                null,
                (int) ($summarize['max_tokens'] ?? 50000),
                (int) ($summarize['messages_to_keep'] ?? 5),
                isset($summarize['prompt']) ? (string) $summarize['prompt'] : null,
            ));
        }

        if (! empty($settings['tool_search'])) {
            $agent->addGlobalMiddleware($this->toolSearch($agent, (array) $settings['tool_search']));
        }
    }

    /**
     * 把 pool 里的工具交给 tool_search 按需暴露，工具本身不再全量注册.
     * @param array<string, mixed> $settings
     */
    protected function toolSearch(NeuronAgent $agent, array $settings): ToolSearchMiddleware
    {
        $pool = [];

        foreach ((array) ($settings['pool'] ?? []) as $tool) {
            foreach ($this->tools->resolve([$tool]) as $resolved) {
                if ($resolved instanceof ToolkitInterface) {
                    $pool = array_merge($pool, $resolved->tools());
                    continue;
                }

                if (! $resolved instanceof ToolInterface) {
                    throw new AiException(sprintf(
                        'AI tool_search pool entry [%s] must be an executable tool.',
                        get_debug_type($resolved)
                    ));
                }

                $pool[] = $resolved;
            }
        }

        if ($pool === []) {
            throw new AiException('AI tool_search requires a non-empty pool.');
        }

        // pool 与 tools() 同时声明会让工具重新全量注册，失去按需加载的意义
        // 截断开启后注册的是 TruncatingTool，比较前要还原成真实工具
        $poolClasses = [];

        foreach ($pool as $entry) {
            $inner = $entry instanceof TruncatingTool ? $entry->inner() : $entry;

            if ($inner instanceof ToolInterface) {
                $poolClasses[] = $inner::class;
            }
        }

        foreach ($agent->getTools() as $registered) {
            $inner = $registered instanceof TruncatingTool ? $registered->inner() : $registered;

            if ($inner instanceof ToolInterface && in_array($inner::class, $poolClasses, true)) {
                throw new AiException(sprintf(
                    'AI tool [%s] is declared in both tools() and tool_search.pool; keep it in the pool only.',
                    $inner::class
                ));
            }
        }

        return new ToolSearchMiddleware($pool, (int) ($settings['top_n'] ?? 5));
    }

    /**
     * @param array<Message>|Message|string $messages
     * @return array<Message>
     */
    protected function normalize(array|Message|string $messages): array
    {
        if (is_string($messages)) {
            return [new UserMessage($messages)];
        }

        if ($messages instanceof Message) {
            return [$messages];
        }

        return array_values($messages);
    }
}
