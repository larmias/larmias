<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Larmias\Ai\Workflow\Workflow;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Interrupt\WaitForEventRequest;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

class AskNode extends Node
{
    public function __invoke(StartEvent $event, WorkflowState $state): StopEvent
    {
        $answer = $this->interrupt(new WaitForEventRequest('decision'));

        $state->set('answer', $answer['answer'] ?? null);

        return new StopEvent();
    }
}

final class InterruptWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [new AskNode()];
    }
}
