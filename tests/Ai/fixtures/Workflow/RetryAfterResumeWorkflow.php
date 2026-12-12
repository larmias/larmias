<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Larmias\Ai\Workflow\Nodes\Concerns\Interrupts;
use Larmias\Ai\Workflow\Nodes\Concerns\RetryableNode;
use Larmias\Ai\Workflow\Workflow;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;
use RuntimeException;

/**
 * 恢复后第一次尝试失败：重试必须还能拿到已经送达的等待答案，而不是重新抛中断.
 */
class RetryAfterResumeNode extends Node
{
    use Interrupts;
    use RetryableNode;

    public static int $runs = 0;

    public static int $failures = 0;

    public function __construct()
    {
        $this->retry(2);
    }

    public function __invoke(StartEvent $event, WorkflowState $state): StopEvent
    {
        ++self::$runs;

        $payload = $this->waitFor('decision');

        if (self::$runs <= self::$failures) {
            throw new RuntimeException('retry-after-resume');
        }

        $state->set('answer', $payload['answer'] ?? null);

        return new StopEvent();
    }

    public static function reset(): void
    {
        self::$runs = 0;
        self::$failures = 0;
    }
}

final class RetryAfterResumeWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [new RetryAfterResumeNode()];
    }
}
