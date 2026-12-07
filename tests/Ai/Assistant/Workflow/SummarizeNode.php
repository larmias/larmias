<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use Larmias\Ai\Workflow\Nodes\AgentNode;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\WorkflowState;

/**
 * 第三步：只有一个节点会调模型，把前两步的确定性结果汇总成人话。
 */
final class SummarizeNode extends AgentNode
{
    public function __invoke(CalcReady $event, WorkflowState $state): StopEvent
    {
        $this->runAgent($event, $state);

        return new StopEvent();
    }
}
