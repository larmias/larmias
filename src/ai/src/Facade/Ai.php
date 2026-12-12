<?php

declare(strict_types=1);

namespace Larmias\Ai\Facade;

use Generator;
use Larmias\Ai\Agent\Contracts\AgentInterface;
use Larmias\Ai\Agent\Contracts\AgentManagerInterface;
use Larmias\Ai\Contracts\AiManagerInterface;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Workflow\Contracts\WorkflowManagerInterface;
use Larmias\Ai\Workflow\Workflow;
use Larmias\Facade\AbstractFacade;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Providers\AIProviderInterface;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Workflow\WorkflowRunSnapshot;
use NeuronAI\Workflow\WorkflowState;
use Throwable;

/**
 * @method static AIProviderInterface provider(?string $name = null)
 * @method static Message chat(Message|array|string $messages, ?string $name = null)
 * @method static Generator stream(Message|array|string $messages, ?string $name = null)
 * @method static mixed getConfig(?string $key = null, mixed $default = null)
 */
class Ai extends AbstractFacade
{
    public static function getFacadeAccessor(): object|string
    {
        return AiManagerInterface::class;
    }

    /**
     * 装配一个 Agent，$agent 可以是配置别名或 Agent 类名.
     */
    public static function agent(string $agent, ?string $threadId = null): AgentInterface
    {
        return static::agentManager()->make($agent, $threadId);
    }

    /**
     * 装配一个工作流，$workflow 可以是配置别名或工作流类名.
     */
    public static function workflow(string $workflow, ?string $runId = null): Workflow
    {
        return static::workflowManager()->make($workflow, $runId);
    }

    /**
     * 以 SSE 帧流式执行工作流.
     * @param array<string, mixed> $input
     * @return Generator<int, string, mixed, ?WorkflowState>
     */
    public static function workflowStream(string $workflow, array $input = [], ?string $runId = null): Generator
    {
        return static::workflow($workflow, $runId)->startStreamSse($input);
    }

    /**
     * 读取工作流运行快照，没有运行或已释放时返回 null.
     */
    public static function workflowStatus(string $workflow, ?string $runId = null): ?WorkflowRunSnapshot
    {
        return static::workflowManager()->status($workflow, $runId);
    }

    /**
     * 继续暂停中的工作流运行，可携带外部输入.
     * @param null|array<string, mixed> $payload
     */
    public static function resumeWorkflow(string $workflow, ?array $payload = null, ?string $runId = null): WorkflowState
    {
        return static::workflowManager()->resume($workflow, $payload, $runId);
    }

    /**
     * 丢弃工作流运行，没有在途运行时返回 false.
     */
    public static function abandonWorkflow(string $workflow, ?string $runId = null): bool
    {
        return static::workflowManager()->abandon($workflow, $runId);
    }

    /**
     * 确认并释放保留的完成结果.
     */
    public static function acknowledgeWorkflow(string $workflow, ?string $runId = null): void
    {
        static::workflowManager()->acknowledge($workflow, $runId);
    }

    /**
     * 待审批动作.
     * @return array<Action>
     */
    public static function pending(string $agent, string $threadId): array
    {
        return static::agentManager()->pending($agent, $threadId);
    }

    /**
     * 提交审批决定.
     * @param array<string, mixed> $decisions
     */
    public static function decide(string $agent, string $threadId, array $decisions): AgentState
    {
        return static::agentManager()->decide($agent, $threadId, $decisions);
    }

    /**
     * 以流式方式提交审批决定.
     * @param array<string, mixed> $decisions
     */
    public static function decideStream(string $agent, string $threadId, array $decisions): Generator
    {
        return static::agentManager()->decideStream($agent, $threadId, $decisions);
    }

    /**
     * 通过全部待审动作.
     */
    public static function approve(string $agent, string $threadId): AgentState
    {
        return static::agentManager()->approve($agent, $threadId);
    }

    /**
     * 驳回全部待审动作.
     */
    public static function reject(string $agent, string $threadId, ?string $reason = null): AgentState
    {
        return static::agentManager()->reject($agent, $threadId, $reason);
    }

    /**
     * 等待外部结果的工具调用.
     * @return array<ToolCall>
     */
    public static function pendingToolResults(string $agent, string $threadId): array
    {
        return static::agentManager()->pendingToolResults($agent, $threadId);
    }

    /**
     * 回填外部工具结果：调用 ID => ['result' => 结果] 或 ['error' => '说明'].
     * @param array<string, array{result?: mixed, error?: string}> $results
     */
    public static function submitToolResults(string $agent, string $threadId, array $results): AgentState
    {
        return static::agentManager()->submitToolResults($agent, $threadId, $results);
    }

    /**
     * 回填外部工具结果并以流式方式继续执行.
     * @param array<string, array{result?: mixed, error?: string}> $results
     */
    public static function submitToolResultsStream(string $agent, string $threadId, array $results): Generator
    {
        return static::agentManager()->submitToolResultsStream($agent, $threadId, $results);
    }

    /**
     * 读取线程历史，$before 为消息 ID.
     * @return array<Message>
     */
    public static function history(string $agent, string $threadId, ?int $limit = null, ?string $before = null): array
    {
        return static::agentManager()->history($agent, $threadId, $limit, $before);
    }

    /**
     * 清空会话，同时放弃挂起中的运行.
     */
    public static function clear(string $agent, string $threadId): void
    {
        static::agentManager()->clear($agent, $threadId);
    }

    /**
     * 会话列表，按最近活跃时间倒序.
     * @return array<int, array{id: string, title: string, updated_at: int}>
     */
    public static function threads(string $agent, ?int $limit = null): array
    {
        return static::agentManager()->threads($agent, $limit);
    }

    /**
     * 删除会话及其索引.
     */
    public static function forgetThread(string $agent, string $threadId): void
    {
        static::agentManager()->forgetThread($agent, $threadId);
    }

    /**
     * 线程累计用量.
     * @return array{input: int, output: int, cached: int, reasoning: int, total: int, messages: int}
     */
    public static function usage(string $agent, string $threadId): array
    {
        return static::agentManager()->usage($agent, $threadId);
    }

    /**
     * 结构化输出，$class 为空时取 agents.{别名}.output_class.
     * @param array<Message>|Message|string $messages
     */
    public static function structured(
        string $agent,
        array|Message|string $messages,
        ?string $class = null,
        int $maxRetries = 1,
        ?string $threadId = null,
    ): mixed {
        return static::agentManager()->structured($agent, $messages, $class, $maxRetries, $threadId);
    }

    /**
     * 当前运行快照，没有运行或已完成释放时返回 null.
     */
    public static function status(string $agent, string $threadId): ?WorkflowRunSnapshot
    {
        return static::agentManager()->status($agent, $threadId);
    }

    /**
     * 丢弃当前运行，等待审批或工具结果的运行需先提交输入.
     */
    public static function abandon(string $agent, string $threadId): bool
    {
        return static::agentManager()->abandon($agent, $threadId);
    }

    protected static function agentManager(): AgentManagerInterface
    {
        $container = static::getContainer();

        if ($container === null) {
            throw new AiException('The container is not available, start the application first.');
        }

        /** @var AgentManagerInterface $manager */
        $manager = $container->get(AgentManagerInterface::class);

        return $manager;
    }

    /**
     * @throws Throwable
     */
    protected static function workflowManager(): WorkflowManagerInterface
    {
        $container = static::getContainer();

        if ($container === null) {
            throw new AiException('The container is not available, start the application first.');
        }

        /** @var WorkflowManagerInterface $manager */
        $manager = $container->get(WorkflowManagerInterface::class);

        return $manager;
    }
}
