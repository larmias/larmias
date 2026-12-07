<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Larmias\Ai\Workflow\Workflow;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

use function strtoupper;

class UpperNode extends Node
{
    public function __invoke(StartEvent $event, WorkflowState $state): StopEvent
    {
        $state->set('result', strtoupper((string) $state->get('input', '')));

        return new StopEvent();
    }
}

final class TextWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [new UpperNode()];
    }
}
