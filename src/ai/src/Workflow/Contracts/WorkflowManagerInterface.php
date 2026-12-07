<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow\Contracts;

use Larmias\Ai\Workflow\Workflow;

interface WorkflowManagerInterface
{
    /**
     * 装配一个工作流实例，同一 runId 视为同一次运行.
     * @param string $name 配置别名或工作流类名
     * @param null|string $runId 运行标识，为空时自动生成
     */
    public function make(string $name, ?string $runId = null): Workflow;
}
