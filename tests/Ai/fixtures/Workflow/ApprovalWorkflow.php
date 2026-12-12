<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use DateTimeImmutable;
use Larmias\Ai\Workflow\Nodes\Concerns\Interrupts;
use Larmias\Ai\Workflow\Workflow;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

class ApprovalNodeFixture extends Node
{
    use Interrupts;

    public function __invoke(StartEvent $event, WorkflowState $state): StopEvent
    {
        $payload = $this->approve('确认继续？', [new Action('review', '审核')]);

        if ($payload === null) {
            $state->set('decision', 'timeout');

            return new StopEvent();
        }

        $state->set('decision', $payload['review'] ?? null);

        return new StopEvent();
    }
}

class ApprovalExpiresNodeFixture extends Node
{
    use Interrupts;

    public static ?string $decision = null;

    public function __invoke(StartEvent $event, WorkflowState $state): StopEvent
    {
        $payload = $this->approve('确认继续？', [new Action('review', '审核')], new DateTimeImmutable('-1 second'));

        self::$decision = $payload === null ? 'timeout' : ($payload['review'] ?? null);
        $state->set('decision', self::$decision);

        return new StopEvent();
    }
}

final class ApprovalWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [new ApprovalNodeFixture()];
    }
}

final class ApprovalExpiresWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [new ApprovalExpiresNodeFixture()];
    }
}
