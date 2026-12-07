<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use Larmias\Ai\Workflow\Workflow;
use LarmiasTest\Ai\Assistant\Support\DemoConfig;

/**
 * 对照演示用的固定工作流：取时间 → 计算 → 汇总。
 *
 * 与 /ai/chat 的区别在于路径由代码决定，前两步不消耗模型调用。
 */
final class PlanWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [
            new FetchTimeNode(),
            new EvaluateNode(),
            new SummarizeNode(
                DemoConfig::SUMMARY_AGENT,
                '用两句话汇总下面的信息：第一句报当前时间，第二句报计算结果。不要重复算式，不要寒暄。',
                'plan-summary'
            ),
        ];
    }
}
