<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow\Nodes\Concerns;

use Closure;
use Generator;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Workflow\Middleware\RetryMiddleware;
use Larmias\Client\Runtime;
use NeuronAI\Exceptions\WorkflowException;
use NeuronAI\Workflow\Events\Event;
use NeuronAI\Workflow\WorkflowResources;
use NeuronAI\Workflow\WorkflowState;
use Throwable;

use function is_array;
use function Larmias\Support\msleep;
use function max;
use function sprintf;

/**
 * 为节点提供自动重试能力。
 *
 * 用法：
 *
 *   final class ResearchNode extends AgentNode
 *   {
 *       use RetryableNode;
 *
 *       public function __construct(...)
 *       {
 *           parent::__construct(...);
 *           $this->retry(3, 200);
 *       }
 *   }
 *
 * 重试策略优先取 RetryMiddleware 注入的配置，其次使用节点自身的 retry() 设置。
 * 工作流控制流异常与框架配置异常不会重试。
 */
trait RetryableNode
{
    /**
     * 默认尝试次数，1 表示不重试.
     */
    protected int $retryAttempts = 1;

    /**
     * 两次尝试之间的等待毫秒数.
     */
    protected int $retryDelay = 0;

    /**
     * @var null|Closure(Throwable, int): bool
     */
    protected ?Closure $retryFilter = null;

    /**
     * 设置本节点的重试次数与等待时间.
     */
    public function retry(int $attempts, int $delay = 0): static
    {
        $this->retryAttempts = max(1, $attempts);
        $this->retryDelay = max(0, $delay);

        return $this;
    }

    /**
     * 只重试符合条件的异常，参数为异常与当前尝试次数.
     * @param Closure(Throwable, int): bool $filter
     */
    public function retryWhen(Closure $filter): static
    {
        $this->retryFilter = $filter;

        return $this;
    }

    /**
     * @return Generator<int, mixed, mixed, Event>
     */
    public function run(Event $event, WorkflowState $state, WorkflowResources $resources): Event|Generator
    {
        [$attempts, $delay] = $this->retryPolicy($resources);

        return yield from $this->runWithRetry($event, $state, $resources, $attempts, $delay);
    }

    /**
     * @return Generator<int, mixed, mixed, Event>
     */
    protected function runWithRetry(
        Event $event,
        WorkflowState $state,
        WorkflowResources $resources,
        int $attempts,
        int $delay,
    ): Generator {
        $context = $this->captureContext();

        for ($attempt = 1;; ++$attempt) {
            // 失败尝试的分片不能流出去：重试会从头再来，消费者会把两段拼成一条消息
            $buffer = [];

            try {
                $result = parent::run($event, $state, $resources);

                if ($result instanceof Generator) {
                    foreach ($result as $item) {
                        $buffer[] = $item;
                    }

                    $result = $result->getReturn();
                }

                if (! $result instanceof Event) {
                    throw new WorkflowException(sprintf('Node [%s] must return an event.', static::class));
                }

                yield from $buffer;

                return $result;
            } catch (Throwable $e) {
                if ($attempt >= $attempts || ! $this->shouldRetry($e, $attempt)) {
                    // 最后一次尝试（含中断）的输出是有效的，照常放行
                    yield from $buffer;

                    throw $e;
                }

                // 重试必须回到本次步骤开始时的节点上下文，否则已消费的答案与 wait 序号会让第二次尝试重新抛中断
                $this->restoreContext($context);

                if ($delay > 0) {
                    $this->pause($delay);
                }
            }
        }
    }

    /**
     * 本次步骤开始时的节点上下文，重试前用于还原.
     *
     * @return array<string, mixed>
     */
    protected function captureContext(): array
    {
        return [
            'payload' => $this->payload,
            'timedOut' => $this->timedOut,
            'resuming' => $this->resuming,
            'answerExpired' => $this->answerExpired,
            'answeredWait' => $this->answeredWait,
            'waitScope' => $this->waitScope,
            'waitsInScope' => $this->waitsInScope,
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function restoreContext(array $context): void
    {
        $this->payload = $context['payload'];
        $this->timedOut = $context['timedOut'];
        $this->resuming = $context['resuming'];
        $this->answerExpired = $context['answerExpired'];
        $this->answeredWait = $context['answeredWait'];
        $this->waitScope = $context['waitScope'];
        $this->waitsInScope = $context['waitsInScope'];
    }

    /**
     * 事件循环内让出协程等待，没有定时器时退化为进程内等待.
     */
    protected function pause(int $milliseconds): void
    {
        if (Runtime::getTimer() !== null) {
            Runtime::sleep($milliseconds / 1000);

            return;
        }

        msleep($milliseconds);
    }

    /**
     * 工作流控制流与永久性错误不重试.
     */
    protected function shouldRetry(Throwable $e, int $attempt): bool
    {
        if ($e instanceof WorkflowException || $e instanceof AiException) {
            return false;
        }

        return $this->retryFilter === null || ($this->retryFilter)($e, $attempt);
    }

    /**
     * @return array{0: int, 1: int}
     */
    protected function retryPolicy(WorkflowResources $resources): array
    {
        $policy = $resources->get(RetryMiddleware::RESOURCE_KEY, []);

        if (! is_array($policy)) {
            $policy = [];
        }

        $attempts = isset($policy['attempts']) ? (int) $policy['attempts'] : $this->retryAttempts;
        $delay = isset($policy['delay']) ? (int) $policy['delay'] : $this->retryDelay;

        return [max(1, $attempts), max(0, $delay)];
    }
}
