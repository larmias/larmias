<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Larmias\Ai\Workflow\Nodes\ClosureNode;
use NeuronAI\Workflow\WorkflowState;

class GuardNode extends ClosureNode
{
    public function __invoke(Reviewed $event, WorkflowState $state): Approved|Rejected
    {
        /** @var Approved|Rejected $result */
        return $this->apply($event, $state);
    }
}
