<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Generator;
use Larmias\Ai\Workflow\Nodes\JoinNode;
use Larmias\Ai\Workflow\Nodes\ParallelNode;
use Larmias\Ai\Workflow\Workflow;
use NeuronAI\Chat\Messages\Stream\Chunks\TextChunk;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;
use RuntimeException;

final class ParallelStartNode extends ParallelNode
{
    public function __invoke(StartEvent $event, WorkflowState $state): ParallelFork
    {
        $value = (string) $state->get('input', '');

        return $this->fork(ParallelFork::class, [
            'a' => new BranchA($value),
            'b' => new BranchB($value),
        ]);
    }
}

final class BranchANode extends Node
{
    public static bool $fail = false;

    public function __invoke(BranchA $event, WorkflowState $state): Generator
    {
        yield new TextChunk('branch-a', 'A:' . $event->value);

        if (self::$fail) {
            throw new RuntimeException('branch-a failed');
        }

        return new StopEvent('A:' . $event->value);
    }
}

final class BranchBNode extends Node
{
    public function __invoke(BranchB $event, WorkflowState $state): Generator
    {
        yield new TextChunk('branch-b', 'B:' . $event->value);

        return new StopEvent('B:' . $event->value);
    }
}

final class ParallelJoinNode extends JoinNode
{
    public function __invoke(ParallelFork $event, WorkflowState $state): StopEvent
    {
        return new StopEvent($this->join($event, $state));
    }
}

final class ParallelWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [
            new ParallelStartNode(),
            new BranchANode(),
            new BranchBNode(),
            new ParallelJoinNode(),
        ];
    }
}
