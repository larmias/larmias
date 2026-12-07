<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use LarmiasTest\Ai\Assistant\Tools\CalcTool;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

/**
 * 第二步：计算表达式。同样是纯代码。
 */
final class EvaluateNode extends Node
{
    public function __invoke(TimeReady $event, WorkflowState $state): CalcReady
    {
        $expression = (string) $state->get('expression', '(128 + 72) * 3');
        $result = (new CalcTool())($expression);

        $state->set('expression', $expression);
        $state->set('calculation', $result);

        return new CalcReady($event->time, $expression, $result);
    }
}
