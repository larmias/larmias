<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use Larmias\Ai\Workflow\Workflow;

/**
 * 固定收货确认流程：整理收货通知（纯代码） → 等用户确认收货/反馈异常。
 */
final class DeliveryWorkflow extends Workflow
{
    protected function nodes(): array
    {
        return [
            new DeliveryNoticeNode(),
            new DeliveryConfirmNode(),
        ];
    }
}