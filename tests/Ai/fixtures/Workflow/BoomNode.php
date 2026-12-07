<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;
use RuntimeException;

class BoomNode extends Node
{
    public static bool $fail = true;

    public function __invoke(MidEvent $event, WorkflowState $state): StopEvent
    {
        if (self::$fail) {
            throw new RuntimeException('boom');
        }

        $state->set('done', $event->count);

        return new StopEvent();
    }
}
