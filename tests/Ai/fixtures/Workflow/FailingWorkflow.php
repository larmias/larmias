<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Larmias\Ai\Workflow\Workflow;

final class FailingWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [new CountNode(), new BoomNode()];
    }
}
