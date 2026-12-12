<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow\Nodes;

use NeuronAI\Workflow\Events\ParallelEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

/**
 * 并行分支的汇合节点基类。
 *
 * 子类的 __invoke 参数是 ParallelNode 返回的 ParallelEvent 子类：
 *
 *   public function __invoke(ParallelFork $event, WorkflowState $state): StopEvent
 *   {
 *       $results = $this->join($event, $state);
 *
 *       return new StopEvent($results);
 *   }
 */
abstract class JoinNode extends Node
{
    /**
     * 读取某个分支的结果，分支不存在时抛错.
     */
    protected function branchResult(ParallelEvent $event, string $branch): mixed
    {
        return $event->getResult($branch);
    }

    /**
     * 读取全部分支结果.
     * @return array<string, mixed>
     */
    protected function branchResults(ParallelEvent $event): array
    {
        return $event->getAllResults();
    }

    /**
     * 把全部分支结果写入状态，便于后续节点与调用方读取.
     * @return array<string, mixed>
     */
    protected function join(ParallelEvent $event, WorkflowState $state, string $key = 'branches'): array
    {
        $results = $this->branchResults($event);

        $state->set($key, $results);

        return $results;
    }
}
