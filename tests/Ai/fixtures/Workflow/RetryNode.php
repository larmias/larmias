<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Larmias\Ai\Workflow\Nodes\Concerns\RetryableNode;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;
use RuntimeException;

class RetryNode extends Node
{
    use RetryableNode;

    public static int $runs = 0;

    public static int $failures = 0;

    public function __invoke(StartEvent $event, WorkflowState $state): StopEvent
    {
        ++self::$runs;

        if (self::$runs <= self::$failures) {
            throw new RuntimeException('retry-me');
        }

        $state->set('done', self::$runs);

        return new StopEvent();
    }

    public static function reset(): void
    {
        self::$runs = 0;
        self::$failures = 0;
    }
}
