<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent;

use Generator;
use Larmias\Ai\Agent\Contracts\AgentInterface;
use Larmias\Ai\Agent\Contracts\AgentManagerInterface;
use Larmias\Ai\Agent\Memory\StoreFactory;
use Larmias\Ai\Agent\Persistence\PersistenceFactory;
use Larmias\Ai\Agent\RAG\Embeddings\EmbeddingsFactory;
use Larmias\Ai\Agent\RAG\RagAgent;
use Larmias\Ai\Agent\RAG\VectorStore\VectorStoreFactory;
use Larmias\Ai\Agent\Skills\SkillManager;
use Larmias\Ai\Agent\Tools\ToolResolver;
use Larmias\Ai\Contracts\AiManagerInterface;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Contracts\McpManagerInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ContextInterface;
use NeuronAI\Agent\Agent as NeuronAgent;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\RAG\RAG as NeuronRag;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use Psr\EventDispatcher\EventDispatcherInterface;

use function array_values;
use function bin2hex;
use function class_exists;
use function is_string;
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
        $settings = (array) $this->config->get('ai.agents.' . $name, []);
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
        $agent->setMessageStore($this->stores->make(isset($settings['memory']) ? (string) $settings['memory'] : null));
        $agent->setThreadId($threadId ?: $this->resolveThreadId($settings));

        if (isset($settings['context_window'])) {
            $agent->setContextWindow((int) $settings['context_window']);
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

        // 技能在 Agent 自身声明的工具之后挂载，指南文本由 neuron 追加到系统提示词
        foreach ($this->skills->resolve($name) as $toolkit) {
            $agent->addTool($toolkit);
        }

        // MCP 工具包与技能同层挂载：会话由 McpManager 按 worker 复用，未配置服务时不会建连
        foreach ($this->mcp->toolkits($name) as $toolkit) {
            $agent->addTool($toolkit);
        }

        // RAG 与 Agent 平行继承 neuron 的基类，检索能力靠向量库与嵌入注入，缺一个都会在执行时抛错
        if ($agent instanceof NeuronRag) {
            $agent->setVectorStore($this->vectorStores->make(isset($settings['store']) ? (string) $settings['store'] : null));
            $agent->setEmbeddingsProvider($this->embeddings->make(isset($settings['embeddings']) ? (string) $settings['embeddings'] : null));
        }

        $this->withEventDispatcher($agent);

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

    public function pending(string $name, string $threadId): array
    {
        $this->assertResumable($name);

        return $this->make($name, $threadId)->pendingApprovals();
    }

    public function decide(string $name, string $threadId, array $decisions): AgentState
    {
        $this->assertResumable($name);

        return $this->make($name, $threadId)->submitApprovalDecisions($decisions)->run();
    }

    public function decideStream(string $name, string $threadId, array $decisions): Generator
    {
        $this->assertResumable($name);

        return yield from $this->make($name, $threadId)->submitApprovalDecisions($decisions)->events();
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
     * 恢复暂停的运行需要会话与运行状态都能跨请求读取，
     * 进程内的会话存储会让恢复后的历史出现消息序列断层。
     */
    protected function assertResumable(string $name): void
    {
        $settings = (array) $this->config->get('ai.agents.' . $name, []);

        if ($this->persistence->make($settings['persistence'] ?? null) instanceof InMemoryPersistence) {
            throw new AiException(sprintf('Agent [%s] needs shared ai.workflow.persistence to resume approvals.', $name));
        }

        $memory = $settings['memory'] ?? $this->config->get('ai.memory.default', 'memory');

        if ($this->stores->make((string) $memory) instanceof InMemoryMessageStore) {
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
        if (! $this->container->has(EventDispatcherInterface::class)) {
            return;
        }

        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = $this->container->get(EventDispatcherInterface::class);

        $agent->setEventDispatcher($dispatcher);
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
        if (! $this->container->has(ContextInterface::class)) {
            return null;
        }

        return $this->container->get(ContextInterface::class);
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
