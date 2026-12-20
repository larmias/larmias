<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

use function implode;
use function trim;

/**
 * 收货确认流程第一步：把示例订单整理成文字收货通知，纯代码，不调用模型。
 */
final class DeliveryNoticeNode extends Node
{
    public function __invoke(StartEvent $event, WorkflowState $state): DeliveryReady
    {
        $orderNo = trim((string) $state->get('order_no', ''));
        $product = (string) $state->get('product', '');
        $spec = (string) $state->get('spec', '');
        $unit = (string) $state->get('unit', '');
        $quantity = (int) $state->get('quantity', 0);
        $status = (string) $state->get('status', '已送达');
        $deliveredAt = (string) $state->get('delivered_at', '');

        $summary = $product . ($spec !== '' ? '（' . $spec . '）' : '') . ' ' . $quantity . ' ' . $unit;

        $text = implode("\n", [
            '【收货确认】' . $orderNo,
            '以下订单已送达，请确认收货情况：',
            '商品：' . $summary,
            '物流状态：' . $status,
            '送达时间：' . $deliveredAt,
            '请点击下方按钮确认收货，或反馈异常。',
        ]);

        $state->set('order_no', $orderNo);
        $state->set('order_summary', $summary);
        $state->set('notice_text', $text);
        $state->set('pending_text', $text);

        return new DeliveryReady($orderNo, $text);
    }
}