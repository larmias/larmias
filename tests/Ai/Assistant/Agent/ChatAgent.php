<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Agent;

use Larmias\Ai\Agent\Agent;
use LarmiasTest\Ai\Assistant\Tools\CalcTool;
use LarmiasTest\Ai\Assistant\Tools\ClockTool;

/**
 * 案例里的通用聊天助手：只声明提示词与工具，提供者与会话由 AgentManager 装配。
 */
class ChatAgent extends Agent
{
    protected function instructions(): string
    {
        return <<<'PROMPT'
你是 Larmias 框架示例项目里的通用聊天助手。

- 使用简体中文回答，先给结论，再补充必要说明，整体保持简短。
- 涉及当前时间或算术时，调用工具获取结果，不要凭记忆编造。
- 需要贴代码时使用 ``` 代码块并标注语言。
- 不确定的内容直接说明，不要编造事实。
PROMPT;
    }

    protected function tools(): array
    {
        return [
            ClockTool::class,
            CalcTool::class,
        ];
    }
}
