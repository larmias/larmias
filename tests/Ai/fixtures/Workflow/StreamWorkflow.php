<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Generator;
use Larmias\Ai\Workflow\Workflow;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

class StreamNode extends Node
{
    public function __invoke(StartEvent $event, WorkflowState $state): Generator
    {
        yield new TextChunk('message-1', 'hello ');
        yield new TextChunk('message-1', 'world');

        $state->set('last_output', 'hello world');

        return new StopEvent();
    }
}

final class StreamWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [new StreamNode()];
    }
}
