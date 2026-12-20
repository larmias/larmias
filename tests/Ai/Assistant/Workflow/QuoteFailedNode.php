<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

/**
 * 报价无法计算时的收尾：把原因作为最终回复。
 */
final class QuoteFailedNode extends Node
{
    public function __invoke(QuoteFailed $event, WorkflowState $state): StopEvent
    {
        $state->set('last_output', $event->reason);

        return new StopEvent();
    }
}