<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Concerns;

use Generator;
use Larmias\Ai\Agent\Events\AgentRunFinished;
use NeuronAI\Agent\AgentState;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\UserMessage;
use NeuronAI\Workflow\Executor\ExecutionRequest;
use Throwable;

use function count;
use function is_array;
use function microtime;

/**
 * 框架侧 Agent 的运行收尾：对话、流式与结构化输出结束后统一派发用量事件。
 *
 * 事件走 Agent 自身的 PSR 分发器，只有设置了外部分发器（AgentManager 装配时）才会进入框架事件系统。
 */
trait AgentLifecycle
{
    public function chat(array|Message $messages = [], bool $stream = false): AgentState
    {
        $startedAt = microtime(true);
        $title = $this->titleOf($messages);

        try {
            $state = parent::chat($messages, $stream);
        } catch (Throwable $e) {
            // 失败的会话也要出现在线程列表里
            $this->safeTouchThread($title);

            throw $e;
        }

        $this->finishRun($state, $startedAt, $title);

        return $state;
    }

    public function stream(array|Message $messages = []): Generator
    {
        $startedAt = microtime(true);
        $title = $this->titleOf($messages);
        $state = null;
        $thrown = null;

        try {
            $state = yield from parent::stream($messages);

            return $state;
        } catch (Throwable $e) {
            $thrown = $e;
            $this->safeTouchThread($title);

            throw $e;
        } finally {
            if ($state instanceof AgentState) {
                $this->finishRun($state, $startedAt, $title);
            } elseif ($thrown === null) {
                // 消费方提前停止迭代（例如 SSE 客户端断开）时生成器被销毁，拿不到最终状态；
                // 至少要记下线程活跃时间，否则这条会话不会出现在会话列表里。
                // 收尾失败不能从生成器销毁点冒泡，否则会打断调用方的清理流程
                $this->safeTouchThread($title);
            }
        }
    }

    /**
     * 与 neuron 的实现一致，区别是拿到最终状态后派发用量事件.
     */
    public function structured(array|Message $messages = [], ?string $class = null, int $maxRetries = 1): mixed
    {
        $startedAt = microtime(true);
        $title = $this->titleOf($messages);

        $event = $this->startEvent();
        $event->options->outputClass = $class ?? $this->getOutputClass();
        $event->options->maxRetries = $maxRetries;
        $event->messages = is_array($messages) ? $messages : [$messages];

        try {
            $state = $this->run(ExecutionRequest::start($event));
        } catch (Throwable $e) {
            $this->safeTouchThread($title);

            throw $e;
        }

        $this->finishRun($state, $startedAt, $title);

        return $state->get('structured_output');
    }

    /**
     * 一次运行结束的统一出口，审批恢复由 AgentManager 调用.
     */
    public function finishRun(AgentState $state, float $startedAt, ?string $title = null): void
    {
        $this->touchThread($title);

        $this->getEventDispatcher()->dispatch(new AgentRunFinished(
            static::class,
            $this->getThreadId(),
            $state->getMessage(),
            $this->usageOf($state),
            microtime(true) - $startedAt,
            $state->isInterrupted(),
            count($state->getSteps()),
        ));
    }

    /**
     * 记录线程活跃时间，运行失败时也要记录.
     */
    public function touchThread(?string $title = null): void
    {
        $threadId = $this->getThreadId();

        if ($threadId !== null) {
            $this->threadIndex?->touch($threadId, $title ?? '');
        }
    }

    /**
     * 忽略线程活跃记录失败，避免收尾异常覆盖原异常或打断生成器销毁流程.
     */
    protected function safeTouchThread(?string $title = null): void
    {
        try {
            $this->touchThread($title);
        } catch (Throwable) {
            // 索引属于观测数据，写入失败不能影响主流程
        }
    }

    /**
     * 用本轮第一条用户消息作为会话标题.
     * @param array<Message>|Message $messages
     */
    protected function titleOf(array|Message $messages): string
    {
        foreach (is_array($messages) ? $messages : [$messages] as $message) {
            if ($message instanceof UserMessage) {
                return (string) $message->getContent();
            }
        }

        return '';
    }

    /**
     * 汇总本轮每个消息的用量，工具调用轮次的消耗不会被漏计.
     * @return array{input: int, output: int, cached: int, reasoning: int, total: int, messages: int}
     */
    protected function usageOf(AgentState $state): array
    {
        $usage = ['input' => 0, 'output' => 0, 'cached' => 0, 'reasoning' => 0, 'total' => 0, 'messages' => 0];
        $seen = [];

        foreach ([...$state->getSteps(), $state->getMessage()] as $message) {
            if (! $message instanceof Message) {
                continue;
            }

            $id = $message->getId();

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            ++$usage['messages'];

            $item = $message->getUsage();

            if ($item === null) {
                continue;
            }

            $usage['input'] += $item->inputTokens;
            $usage['output'] += $item->outputTokens;
            $usage['cached'] += $item->cachedInputTokens;
            $usage['reasoning'] += $item->reasoningTokens;
        }

        $usage['total'] = $usage['input'] + $usage['output'];

        return $usage;
    }
}
