<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Generator;
use Larmias\Ai\Workflow\Nodes\AgentNode;
use Larmias\Ai\Workflow\Workflow;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\WorkflowState;

final class StreamAgentNode extends AgentNode
{
    protected ?string $outputKey = 'researcher';

    public function __invoke(StartEvent $event, WorkflowState $state): Generator
    {
        yield from $this->streamAgent($event, $state);

        return new StopEvent();
    }
}

final class AgentStreamWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [new StreamAgentNode('researcher')];
    }
}
