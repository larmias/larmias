<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow\Contracts;

use Larmias\Ai\Workflow\Workflow;
use NeuronAI\Workflow\WorkflowState;

/**
 * 定时暂停的自动恢复策略。
 */
interface WorkflowAutoResumeInterface
{
    /**
     * 根据运行结束后的状态安排下一次恢复；没有定时暂停时会取消旧计划.
     */
    public function schedule(Workflow $workflow, WorkflowState $state): void;

    /**
     * 取消某个运行的自动恢复计划.
     */
    public function cancel(Workflow $workflow): void;
}
