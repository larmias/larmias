<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow\Contracts;

use NeuronAI\Workflow\WorkflowState;

/**
 * 由事件自己决定给下游节点传递什么文本。
 *
 * 未实现该接口时，AgentNode 会把事件的公开属性序列化成 JSON 作为输入。
 */
interface WorkflowInput
{
    public function input(WorkflowState $state): string;
}
