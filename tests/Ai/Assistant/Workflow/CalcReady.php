<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use Larmias\Ai\Workflow\Contracts\WorkflowInput;
use NeuronAI\Workflow\Events\Event;
use NeuronAI\Workflow\WorkflowState;

final class CalcReady implements Event, WorkflowInput
{
    public function __construct(
        public readonly string $time,
        public readonly string $expression,
        public readonly string $result,
    ) {
    }

    public function input(WorkflowState $state): string
    {
        return "当前时间：{$this->time}\n计算式：{$this->expression}\n计算结果：{$this->result}";
    }
}
