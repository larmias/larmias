<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow;

use NeuronAI\Workflow\Executor\ExecutionRequest;
use NeuronAI\Workflow\Interrupt\InterruptRequest;
use NeuronAI\Workflow\Workflow as NeuronWorkflow;
use NeuronAI\Workflow\WorkflowState;

/**
 * 框架侧工作流基类。
 *
 * 与 Agent 一致：持有一次执行的运行状态，每次使用都由 WorkflowManager 新建。
 */
abstract class Workflow extends NeuronWorkflow
{
    /**
     * 播种初始状态并启动一次新的运行.
     * @param array<string, mixed> $input
     */
    public function start(array $input = []): WorkflowState
    {
        $this->setState(new WorkflowState($input + ['__workflow_id' => $this->getWorkflowId()]));

        return $this->run();
    }

    /**
     * 继续暂停中的运行，可携带外部输入.
     * @param null|array<string, mixed> $payload
     */
    public function resume(?array $payload = null): WorkflowState
    {
        return $this->run(ExecutionRequest::resume($payload));
    }

    /**
     * 重试失败的运行，已完成的节点会复用持久化记录而不重跑.
     */
    public function retry(): WorkflowState
    {
        return $this->run();
    }

    /**
     * 当前等待中的中断请求，没有暂停时返回 null.
     */
    public function pending(): ?InterruptRequest
    {
        return $this->inspect()?->interrupt;
    }

    public function isSuspended(): bool
    {
        return $this->pending() !== null;
    }
}
