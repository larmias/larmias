<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Larmias\Ai\Workflow\Workflow;

final class RetryStreamWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [(new RetryStreamNode())->retry(2, 0)];
    }
}
