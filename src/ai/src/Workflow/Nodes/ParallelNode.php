<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow\Nodes;

use Closure;
use NeuronAI\Exceptions\WorkflowException;
use NeuronAI\Workflow\Events\Event;
use NeuronAI\Workflow\Events\ParallelEvent;
use NeuronAI\Workflow\Node;

use function is_a;
use function sprintf;

/**
 * 并行分支的起点节点基类。
 *
 * 子类在 __invoke 中声明自己处理的事件，并返回一个 ParallelEvent 子类：
 *
 *   public function __invoke(StartEvent $event, WorkflowState $state): ParallelFork
 *   {
 *       return $this->fork(ParallelFork::class, [
 *           'a' => new FetchedA($state->get('topic')),
 *           'b' => new FetchedB($state->get('topic')),
 *       ]);
 *   }
 *
 * 每个分支必须有独立的事件与节点；分支结束后由 ParallelFork 路由到 JoinNode。
 */
abstract class ParallelNode extends Node
{
    /**
     * 构造并行分支事件.
     * @template T of ParallelEvent
     * @param class-string<T> $eventClass
     * @param array<string, Event> $branches 分支名 => 分支起始事件
     * @return T
     * @throws WorkflowException
     */
    protected function fork(string $eventClass, array $branches): ParallelEvent
    {
        if ($branches === []) {
            throw new WorkflowException('A parallel fork needs at least one branch.');
        }

        if (! is_a($eventClass, ParallelEvent::class, true)) {
            throw new WorkflowException(sprintf('[%s] must extend %s.', $eventClass, ParallelEvent::class));
        }

        return new $eventClass($branches);
    }

    /**
     * 按列表生成分支，回调返回 [分支名, 分支起始事件].
     * @template T of ParallelEvent
     * @param class-string<T> $eventClass
     * @param iterable<mixed> $items
     * @param Closure(mixed): array{0: string, 1: Event} $factory
     * @return T
     * @throws WorkflowException
     */
    protected function forkEach(string $eventClass, iterable $items, Closure $factory): ParallelEvent
    {
        $branches = [];

        foreach ($items as $item) {
            [$name, $event] = $factory($item);

            if (isset($branches[$name])) {
                throw new WorkflowException(sprintf("Duplicate parallel branch name '%s'.", $name));
            }

            $branches[$name] = $event;
        }

        return $this->fork($eventClass, $branches);
    }
}
