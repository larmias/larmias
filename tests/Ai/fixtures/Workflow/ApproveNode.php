<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

class ApproveNode extends Node
{
    public function __invoke(Approved $event, WorkflowState $state): StopEvent
    {
        $state->set('decision', 'approved');

        return new StopEvent();
    }
}
