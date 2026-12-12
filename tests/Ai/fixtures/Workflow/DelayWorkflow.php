<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Larmias\Ai\Workflow\Nodes\Concerns\Interrupts;
use Larmias\Ai\Workflow\Workflow;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

class DelayNodeFixture extends Node
{
    use Interrupts;

    public function __invoke(StartEvent $event, WorkflowState $state): StopEvent
    {
        $this->delay(0);

        $state->set('woke', true);

        return new StopEvent();
    }
}

final class DelayWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [new DelayNodeFixture()];
    }
}
