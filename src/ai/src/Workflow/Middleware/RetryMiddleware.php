<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow\Middleware;

use Larmias\Contracts\ConfigInterface;
use NeuronAI\Workflow\Events\Event;
use NeuronAI\Workflow\Middleware\WorkflowMiddleware;
use NeuronAI\Workflow\NodeInterface;
use NeuronAI\Workflow\WorkflowResources;
use NeuronAI\Workflow\WorkflowState;

use function array_replace;

/**
 * 把节点重试策略注入当前执行片段。
 *
 * neuron 的中间件只有 before/after，无法包裹节点执行，因此真正的重试由
 * 使用 RetryableNode 的节点完成；本中间件只负责把配置策略放入资源。
 */
class RetryMiddleware implements WorkflowMiddleware
{
    public const RESOURCE_KEY = '__workflow_retry';

    public function __construct(protected ConfigInterface $config)
    {
    }

    public function before(NodeInterface $node, Event $event, WorkflowState $state, WorkflowResources $resources): void
    {
        $resources->set(self::RESOURCE_KEY, array_replace(
            ['attempts' => 3, 'delay' => 200],
            (array) $this->config->get('ai.workflow.retry', []),
            (array) $this->config->get('ai.workflow.node_retry.' . $node::class, [])
        ));
    }

    public function after(NodeInterface $node, Event $result, WorkflowState $state, WorkflowResources $resources): void
    {
    }
}
