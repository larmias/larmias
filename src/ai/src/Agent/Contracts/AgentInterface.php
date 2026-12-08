<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Contracts;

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
}
