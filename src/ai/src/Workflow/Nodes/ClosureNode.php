<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow\Nodes;

use Closure;
use NeuronAI\Workflow\Events\Event;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

/**
 * 用闭包承载纯逻辑的节点：规则判断、分流、格式化。
 *
 * 子类只声明事件类型，例如：
 *
 *   public function __invoke(Researched $event, WorkflowState $state): Approved|Rejected
 *   {
 *       return $this->apply($event, $state);
 *   }
 */
abstract class ClosureNode extends Node
{
    /**
     * @param Closure(Event, WorkflowState): mixed $handler
     */
    public function __construct(protected Closure $handler)
    {
    }

    protected function apply(Event $event, WorkflowState $state): mixed
    {
        return ($this->handler)($event, $state);
    }
}
