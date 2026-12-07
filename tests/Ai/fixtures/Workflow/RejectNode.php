<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

class RejectNode extends Node
{
    public function __invoke(Rejected $event, WorkflowState $state): StopEvent
    {
        $state->set('decision', 'rejected');

        return new StopEvent();
    }
}
