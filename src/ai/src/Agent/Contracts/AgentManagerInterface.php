<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Contracts;

use Generator;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Chat\Messages\Message;

interface AgentManagerInterface
{
    /**
     * 装配一个 Agent 实例，线程未指定时自动解析.
     * @param string $name 配置别名或 Agent 类名
     */
    public function make(string $name, ?string $threadId = null): LarmiasAgentInterface;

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
}
