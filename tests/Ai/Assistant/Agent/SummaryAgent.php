<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Agent;

use Larmias\Ai\Agent\Agent;

/**
 * 工作流汇总节点专用：不带任何工具，只做文本汇总。
 *
 * 与 ChatAgent 分开，是为了让固定流程的模型调用次数可预期——
 * 汇总阶段如果还带着计算/时间工具，模型可能再发起一轮工具调用。
 */
class SummaryAgent extends Agent
{
    protected function instructions(): string
    {
        return <<<'PROMPT'
你是信息汇总助手。

- 只根据用户提供的信息作答，不要调用任何工具，也不要补充外部知识。
- 使用简体中文，控制在两句话以内。
PROMPT;
    }

    protected function tools(): array
    {
        return [];
    }
}
