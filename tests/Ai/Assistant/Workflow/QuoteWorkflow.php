<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use Larmias\Ai\Workflow\Workflow;

/**
 * 固定报价流程：算价（纯代码） → 等确认（人工卡点） → 生成正式报价单或取消/过期。
 *
 * 全程不调用模型，金额由本地示例价目表计算。
 */
final class QuoteWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [
            new QuotePricingNode(),
            new QuoteConfirmNode(),
            new QuoteFailedNode(),
        ];
    }
}