<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use LarmiasTest\Ai\Assistant\Tools\ClockTool;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

/**
 * 固定流程的第一步：取时间。纯代码，不消耗模型调用。
 */
final class FetchTimeNode extends Node
{
    public function __invoke(StartEvent $event, WorkflowState $state): TimeReady
    {
        $timezone = (string) $state->get('timezone', 'Asia/Shanghai');
        $time = (new ClockTool())($timezone);

        $state->set('time', $time);

        return new TimeReady($time);
    }
}
