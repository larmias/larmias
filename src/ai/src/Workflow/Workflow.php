<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow;

use Generator;
use Larmias\Ai\Workflow\Contracts\WorkflowAutoResumeInterface;
use Larmias\Ai\Workflow\Streaming\WorkflowSseEncoder;
use NeuronAI\Workflow\Executor\ExecutionRequest;
use NeuronAI\Workflow\Interrupt\InterruptRequest;
use NeuronAI\Workflow\Workflow as NeuronWorkflow;
use NeuronAI\Workflow\WorkflowState;

/**
 * 框架侧工作流基类。
 *
 * 与 Agent 一致：持有一次执行的运行状态，每次使用都由 WorkflowManager 新建。
 */
abstract class Workflow extends NeuronWorkflow
{
    /**
     * 配置里声明的默认运行标签，开始执行时写入运行快照.
     */
    protected ?string $runTag = null;

    /**
     * 工作流定义名，用于自动恢复时重新装配.
     */
    protected ?string $definitionName = null;

    /**
     * 定时暂停的自动恢复策略.
     */
    protected ?WorkflowAutoResumeInterface $autoResume = null;

    /**
     * 运行一次请求，结束后按状态安排或取消自动恢复.
     */
    public function run(?ExecutionRequest $request = null): WorkflowState
    {
        $this->autoResume?->cancel($this);

        $state = parent::run($request);

        $this->scheduleAutoResume($state);

        return $state;
    }

    /**
     * 播种初始状态并启动一次新的运行.
     * @param array<string, mixed> $input
     * @param null|string $tag 本次运行的标签，为空时使用配置的默认标签
     */
    public function start(array $input = [], ?string $tag = null): WorkflowState
    {
        $this->seed($input);

        return $this->run(ExecutionRequest::start(null, null, true, $tag ?? $this->runTag));
    }

    /**
     * 播种初始状态并以事件流方式启动，调用方按需消费原始事件.
     * @param array<string, mixed> $input
     * @return Generator<int, object|string, mixed, WorkflowState>
     */
    public function startStream(array $input = [], ?string $tag = null): Generator
    {
        $this->seed($input);

        return $this->stream(ExecutionRequest::start(null, null, true, $tag ?? $this->runTag));
    }

    /**
     * 播种初始状态并以 SSE 帧方式启动.
     * @param array<string, mixed> $input
     * @return Generator<int, string, mixed, ?WorkflowState>
     */
    public function startStreamSse(array $input = [], ?string $tag = null): Generator
    {
        return WorkflowSseEncoder::encode($this->startStream($input, $tag));
    }

    /**
     * 以事件流运行一次请求，产出节点内流出的原始对象.
     * @return Generator<int, object|string, mixed, WorkflowState>
     */
    public function stream(?ExecutionRequest $request = null): Generator
    {
        $this->autoResume?->cancel($this);
        $state = null;

        try {
            $state = yield from $this->events($request);

            return $state;
        } finally {
            if ($state instanceof WorkflowState) {
                $this->scheduleAutoResume($state);
            }
        }
    }

    /**
     * 以 SSE 帧运行一次请求.
     * @return Generator<int, string, mixed, ?WorkflowState>
     */
    public function streamSse(?ExecutionRequest $request = null): Generator
    {
        return WorkflowSseEncoder::encode($this->stream($request));
    }

    /**
     * 继续暂停中的运行，可携带外部输入.
     * @param null|array<string, mixed> $payload
     */
    public function resume(?array $payload = null): WorkflowState
    {
        return $this->run(ExecutionRequest::resume($payload));
    }

    /**
     * 重试失败的运行，已完成的节点会复用持久化记录而不重跑.
     */
    public function retry(): WorkflowState
    {
        return $this->run();
    }

    /**
     * 当前等待中的中断请求，没有暂停时返回 null.
     */
    public function pending(): ?InterruptRequest
    {
        return $this->inspect()?->interrupt;
    }

    public function isSuspended(): bool
    {
        return $this->pending() !== null;
    }

    /**
     * 设置配置声明的默认运行标签.
     */
    public function setRunTag(?string $tag): static
    {
        $this->runTag = $tag;

        return $this;
    }

    /**
     * 设置工作流定义名.
     */
    public function setDefinitionName(?string $name): static
    {
        $this->definitionName = $name;

        return $this;
    }

    public function getDefinitionName(): ?string
    {
        return $this->definitionName;
    }

    /**
     * 设置定时暂停的自动恢复策略.
     */
    public function setAutoResume(?WorkflowAutoResumeInterface $autoResume): static
    {
        $this->autoResume = $autoResume;

        return $this;
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function seed(array $input): void
    {
        $this->setState(new WorkflowState($input + ['__workflow_id' => $this->getWorkflowId()]));
    }

    protected function scheduleAutoResume(WorkflowState $state): void
    {
        $this->autoResume?->schedule($this, $state);
    }
}
