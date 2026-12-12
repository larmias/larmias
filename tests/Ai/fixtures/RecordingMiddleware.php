<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use NeuronAI\Workflow\Events\Event;
use NeuronAI\Workflow\Middleware\WorkflowMiddleware;
use NeuronAI\Workflow\NodeInterface;
use NeuronAI\Workflow\WorkflowResources;
use NeuronAI\Workflow\WorkflowState;

/**
 * 记录中间件是否被调用的测试替身.
 */
final class RecordingMiddleware implements WorkflowMiddleware
{
    public static int $before = 0;

    public static int $after = 0;

    public static function reset(): void
    {
        self::$before = 0;
        self::$after = 0;
    }

    public function before(NodeInterface $node, Event $event, WorkflowState $state, WorkflowResources $resources): void
    {
        ++self::$before;
    }

    public function after(NodeInterface $node, Event $result, WorkflowState $state, WorkflowResources $resources): void
    {
        ++self::$after;
    }
}
