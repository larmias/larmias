<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Larmias\Ai\Workflow\Workflow;

final class GuardWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [
            new SeedNode(),
            new GuardNode(static fn (Reviewed $event): Approved|Rejected => $event->amount < 1000
                ? new Approved($event->amount)
                : new Rejected($event->amount)),
            new ApproveNode(),
            new RejectNode(),
        ];
    }
}
