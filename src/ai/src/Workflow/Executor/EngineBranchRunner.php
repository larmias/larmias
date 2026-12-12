<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow\Executor;

use Generator;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\ChannelInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use NeuronAI\Exceptions\WorkflowException;
use NeuronAI\Workflow\Events\ParallelEvent;
use NeuronAI\Workflow\Executor\BranchRunner;
use NeuronAI\Workflow\Executor\Segment;
use NeuronAI\Workflow\Executor\SequentialBranchRunner;
use Throwable;

use function array_keys;
use function count;
use function is_array;
use function max;

/**
 * 使用当前引擎协程并发执行并行分支。
 *
 * 没有协程运行时（CLI、单测、engine=none）或没有 Channel 支持时自动回退到顺序执行。
 * 每个分支在独立协程中驱动自己的 Segment::branch()，通过 Channel 把流式事件
 * 回传给主协程；分支完成后写入 done，异常写入 error。
 *
 * 并发限制与 neuron 的 AsyncBranchRunner 一致：两个分支不能共用同一个节点实例。
 * 并行分支共用同一个运行状态存储，vendor 用共享的控制快照做 CAS 期望值，
 * 所以只有提交不会让出协程的持久化（内存）才允许并发，WorkflowManager 负责把关。
 */
class EngineBranchRunner implements BranchRunner
{
    protected SequentialBranchRunner $fallback;

    public function __construct(
        protected ContainerInterface $container,
        protected bool $allowFallback = true,
    ) {
        $this->fallback = new SequentialBranchRunner();
    }

    /**
     * 当前环境是否支持协程并发.
     */
    public function supports(): bool
    {
        if (! $this->available(CoroutineInterface::class)
            || ! $this->available(ChannelFactoryInterface::class)
        ) {
            return false;
        }

        try {
            $coroutine = $this->container->get(CoroutineInterface::class);

            if (! $coroutine instanceof CoroutineInterface || ! $coroutine->isCoroutine()) {
                return false;
            }

            $factory = $this->container->get(ChannelFactoryInterface::class);

            if (! $factory instanceof ChannelFactoryInterface) {
                return false;
            }

            $factory->make(1)->close();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return Generator<int, object|string, mixed, bool> 是否有分支暂停
     * @throws Throwable
     */
    public function run(Segment $segment, ParallelEvent $fork, string $forkStepId): Generator
    {
        if (! $this->supports()) {
            if (! $this->allowFallback) {
                throw new AiException('AI workflow branch_runner [engine] requires a coroutine engine with channel support.');
            }

            return yield from $this->fallback->run($segment, $fork, $forkStepId);
        }

        $pending = [];

        foreach (array_keys($fork->branches) as $branchId) {
            if (! $fork->hasResult($branchId)) {
                $pending[] = $branchId;
            }
        }

        if ($pending === []) {
            return false;
        }

        /** @var CoroutineInterface $coroutine */
        $coroutine = $this->container->get(CoroutineInterface::class);
        /** @var ChannelFactoryInterface $factory */
        $factory = $this->container->get(ChannelFactoryInterface::class);
        $channel = $factory->make(max(1, count($pending)));

        $remaining = count($pending);
        $error = null;

        foreach ($pending as $branchId) {
            try {
                $coroutine->create(function () use ($segment, $fork, $forkStepId, $branchId, $channel): void {
                    $terminal = ['type' => 'done', 'paused' => true];

                    try {
                        $branch = $segment->branch($fork, $branchId, $forkStepId);

                        foreach ($branch as $item) {
                            // 主协程已关闭通道时不再推进分支，避免继续往已结算的运行里写状态
                            if (! $this->push($channel, ['type' => 'item', 'value' => $item])) {
                                return;
                            }
                        }

                        $terminal = ['type' => 'done', 'paused' => ! $branch->getReturn()];
                    } catch (Throwable $e) {
                        $terminal = ['type' => 'error', 'error' => $e];
                    } finally {
                        // 无论发生什么都要给主协程一个结束信号，否则它会一直阻塞在 pop()
                        $this->push($channel, $terminal);
                    }
                });
            } catch (Throwable $e) {
                --$remaining;
                $error ??= $e;
            }
        }

        $paused = false;

        try {
            while ($remaining > 0) {
                $message = $channel->pop();

                if ($message === false) {
                    $error ??= new WorkflowException('The engine branch channel closed before all branches finished.');
                    break;
                }

                if (! is_array($message)) {
                    continue;
                }

                switch ($message['type'] ?? '') {
                    case 'item':
                        yield $message['value'] ?? null;
                        break;
                    case 'done':
                        $paused = $paused || (bool) ($message['paused'] ?? false);
                        --$remaining;
                        break;
                    case 'error':
                        $error ??= $message['error'] ?? null;
                        --$remaining;
                        break;
                }
            }
        } finally {
            $channel->close();
        }

        if ($error instanceof Throwable) {
            throw $error;
        }

        return $paused;
    }

    /**
     * 通道已关闭时静默丢弃，不能让分支协程因为回传失败而中断.
     *
     * @param array<string, mixed> $message
     */
    protected function push(ChannelInterface $channel, array $message): bool
    {
        try {
            return $channel->push($message);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * 绑定或实例任一存在即可用.
     */
    protected function available(string $abstract): bool
    {
        return $this->container->has($abstract) || $this->container->exists($abstract);
    }
}
