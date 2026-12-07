<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

class CountNode extends Node
{
    public static int $runs = 0;

    public function __invoke(StartEvent $event, WorkflowState $state): MidEvent
    {
        ++self::$runs;

        return new MidEvent(self::$runs);
    }
}
