<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Contracts;

use Generator;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Tools\ToolCall;
use NeuronAI\Workflow\WorkflowRunSnapshot;

interface AgentManagerInterface
{
    /**
     * 装配一个 Agent 实例，线程未指定时自动解析.
     * @param string $name 配置别名或 Agent 类名
     */
    public function make(string $name, ?string $threadId = null): AgentInterface;

    /**
     * 执行一次对话并返回助手消息.
     * @param array<Message>|Message|string $messages
     */
    public function chat(string $name, array|Message|string $messages, ?string $threadId = null): ?Message;

    /**
     * 以流式方式执行对话.
     * @param array<Message>|Message|string $messages
     */
    public function stream(string $name, array|Message|string $messages, ?string $threadId = null): Generator;

    /**
     * 读取线程历史，$before 为消息 ID，返回该消息之前的最近 $limit 条.
     * @return array<Message>
     */
    public function history(string $name, string $threadId, ?int $limit = null, ?string $before = null): array;

    /**
     * 清空会话：删除全部消息并放弃挂起中的运行.
     */
    public function clear(string $name, string $threadId): void;

    /**
     * 会话列表，按最近活跃时间倒序.
     * @return array<int, array{id: string, title: string, updated_at: int}>
     */
    public function threads(string $name, ?int $limit = null): array;

    /**
     * 删除会话及其索引.
     */
    public function forgetThread(string $name, string $threadId): void;

    /**
     * 线程累计用量，已归档消息也计入.
     * @return array{input: int, output: int, cached: int, reasoning: int, total: int, messages: int}
     */
    public function usage(string $name, string $threadId): array;

    /**
     * 结构化输出，$class 为空时取 agents.{别名}.output_class.
     * @param array<Message>|Message|string $messages
     */
    public function structured(
        string $name,
        array|Message|string $messages,
        ?string $class = null,
        int $maxRetries = 1,
        ?string $threadId = null,
    ): mixed;

    /**
     * 当前运行快照，没有运行过或已完成并释放时返回 null.
     */
    public function status(string $name, string $threadId): ?WorkflowRunSnapshot;

    /**
     * 丢弃当前运行，等待审批或工具结果的运行需先提交输入.
     */
    public function abandon(string $name, string $threadId): bool;

    /**
     * 待人工审批的动作，空数组表示没有暂停中的运行.
     * @return array<Action>
     */
    public function pending(string $name, string $threadId): array;

    /**
     * 提交审批决定并继续执行.
     * @param array<string, mixed> $decisions 动作 id => approve | reject | ['reject', 原因]
     */
    public function decide(string $name, string $threadId, array $decisions): AgentState;

    /**
     * 提交审批决定并以流式方式继续执行.
     * @param array<string, mixed> $decisions
     */
    public function decideStream(string $name, string $threadId, array $decisions): Generator;

    /**
     * 通过全部待审动作.
     */
    public function approve(string $name, string $threadId): AgentState;

    /**
     * 驳回全部待审动作.
     */
    public function reject(string $name, string $threadId, ?string $reason = null): AgentState;

    /**
     * 等待外部结果的工具调用，空数组表示没有暂停中的运行.
     * @return array<ToolCall>
     */
    public function pendingToolResults(string $name, string $threadId): array;

    /**
     * 回填外部工具结果：调用 ID => ['result' => 结果] 或 ['error' => '说明'].
     * @param array<string, array{result?: mixed, error?: string}> $results
     */
    public function submitToolResults(string $name, string $threadId, array $results): AgentState;

    /**
     * 回填外部工具结果并以流式方式继续执行.
     * @param array<string, array{result?: mixed, error?: string}> $results
     */
    public function submitToolResultsStream(string $name, string $threadId, array $results): Generator;
}
