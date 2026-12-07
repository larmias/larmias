<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Larmias\Ai\Workflow\Nodes\AgentNode;
use Larmias\Ai\Workflow\Workflow;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\WorkflowState;

final class ResearcherNode extends AgentNode
{
    public function __invoke(StartEvent $event, WorkflowState $state): WroteEvent
    {
        return new WroteEvent($this->runAgent($event, $state));
    }
}

final class WriterNode extends AgentNode
{
    public function __invoke(WroteEvent $event, WorkflowState $state): StopEvent
    {
        $this->runAgent($event, $state);

        return new StopEvent();
    }
}

final class AgentWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [
            new ResearcherNode('researcher'),
            new WriterNode('writer'),
        ];
    }
}
