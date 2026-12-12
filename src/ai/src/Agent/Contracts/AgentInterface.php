<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Contracts;

use Larmias\Ai\Agent\Memory\ThreadIndexInterface;
use Larmias\Ai\Agent\Tools\ToolResolver;
use NeuronAI\Agent\AgentInterface as NeuronAgentInterface;
use NeuronAI\Agent\AgentState;
use NeuronAI\Workflow\PendingExecution;

/**
 * 框架装配后的 Agent 契约。
 *
 * neuron 的 Agent 与 RAG 是平行继承关系，本接口由两者共同实现，
 * 让装配器与门面能统一返回类型。
 */
interface AgentInterface extends NeuronAgentInterface
{
    public function setProviderName(?string $name): static;

    public function setToolResolver(ToolResolver $resolver): static;

    public function setThreadIndex(ThreadIndexInterface $index): static;

    /**
     * 当前暂停中、等待人工确认的工具调用.
     * @return array<int, mixed>
     */
    public function pendingApprovals(): array;

    /**
     * @param array<string, mixed> $decisions
     * @return PendingExecution<AgentState>
     */
    public function submitApprovalDecisions(array $decisions): PendingExecution;

    /**
     * 回填外部工具结果并继续执行.
     * @param array<string, array{result?: mixed, error?: string}> $results
     * @return PendingExecution<AgentState>
     */
    public function submitToolResults(array $results): PendingExecution;

    /**
     * 一次运行结束的统一收尾，审批恢复路径由 AgentManager 调用.
     */
    public function finishRun(AgentState $state, float $startedAt, ?string $title = null): void;

    /**
     * 记录线程活跃时间，运行失败时也要记录.
     */
    public function touchThread(?string $title = null): void;
}
