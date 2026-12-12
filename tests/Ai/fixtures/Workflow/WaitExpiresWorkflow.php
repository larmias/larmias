<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use DateTimeImmutable;
use Larmias\Ai\Workflow\Nodes\Concerns\Interrupts;
use Larmias\Ai\Workflow\Workflow;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

class WaitExpiresNodeFixture extends Node
{
    use Interrupts;

    public function __invoke(StartEvent $event, WorkflowState $state): StopEvent
    {
        $payload = $this->waitFor('decision', new DateTimeImmutable('-1 second'));

        $state->set('timed_out', $payload === null);

        return new StopEvent();
    }
}

final class WaitExpiresWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [new WaitExpiresNodeFixture()];
    }
}
