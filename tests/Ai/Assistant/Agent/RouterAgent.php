<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Agent;

use Larmias\Ai\Agent\Agent;

/**
 * 询价分诊助手：只负责判断意图并抽取槽位，不回答用户问题、不带工具。
 */
class RouterAgent extends Agent
{
    protected function instructions(): string
    {
        return <<<'PROMPT'
你是询价分诊助手。

- 只判断用户这句话是不是在询价（问价格、要报价、要报价单），并抽取产品、数量、规格。
- 是询价时 intent 填 quote，否则填 other（聊天、算数、问时间等都算 other）。
- 产品名称用常见叫法（例如 A4 打印纸、硒鼓、瓶装水）；没有提到数量 quantity 填 0；没有提到规格 spec 留空。
- 不要回答用户问题，也不要调用任何工具。
PROMPT;
    }

    protected function tools(): array
    {
        return [];
    }
}