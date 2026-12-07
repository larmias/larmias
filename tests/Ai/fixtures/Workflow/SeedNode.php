<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

class SeedNode extends Node
{
    public function __invoke(StartEvent $event, WorkflowState $state): Reviewed
    {
        return new Reviewed((int) $state->get('amount', 0));
    }
}
