<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow\Contracts;

use Larmias\Ai\Workflow\Workflow;
use NeuronAI\Workflow\WorkflowRunSnapshot;
use NeuronAI\Workflow\WorkflowState;

interface WorkflowManagerInterface
{
    /**
     * 装配一个工作流实例，同一 runId 视为同一次运行.
     * @param string $name 配置别名或工作流类名
     * @param null|string $runId 运行标识，为空时按上下文解析或自动生成
     * @param bool $requireRunId 解析不到运行标识时抛异常，避免只读与恢复类调用落到随机标识上
     * @param bool $withRunSettings 是否应用运行期设置（分支执行器、中间件）；只读调用不需要
     */
    public function make(string $name, ?string $runId = null, bool $requireRunId = false, bool $withRunSettings = true): Workflow;

    /**
     * 读取运行快照，没有运行或已释放时返回 null.
     */
    public function status(string $name, ?string $runId = null): ?WorkflowRunSnapshot;

    /**
     * 继续暂停中的运行，可携带外部输入.
     * @param null|array<string, mixed> $payload
     */
    public function resume(string $name, ?array $payload = null, ?string $runId = null): WorkflowState;

    /**
     * 丢弃运行，没有在途运行时返回 false.
     */
    public function abandon(string $name, ?string $runId = null): bool;

    /**
     * 确认并释放保留的完成结果，没有运行或已释放时不做处理.
     */
    public function acknowledge(string $name, ?string $runId = null): void;
}
