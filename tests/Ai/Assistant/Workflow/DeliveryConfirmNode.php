<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use DateTimeImmutable;
use Larmias\Ai\Workflow\Nodes\Concerns\Interrupts;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

use function is_array;
use function time;

/**
 * 收货确认流程第二步：人工卡点，等用户确认已收货或反馈异常。
 */
final class DeliveryConfirmNode extends Node
{
    use Interrupts;

    public const ACTION_RECEIVE = 'delivery_receive';

    public const ACTION_PROBLEM = 'delivery_problem';

    public function __invoke(DeliveryReady $event, WorkflowState $state): StopEvent
    {
        $orderNo = (string) $state->get('order_no', $event->orderNo);
        $summary = (string) $state->get('order_summary', '');

        $payload = $this->approve('请确认收货情况', [
            new Action(self::ACTION_RECEIVE, '已收货', '确认已收到该订单'),
            new Action(self::ACTION_PROBLEM, '有异常', '反馈收货异常并转人工处理'),
        ], new DateTimeImmutable('@' . (time() + 86400)));

        $action = is_array($payload) ? (string) ($payload['action'] ?? '') : '';

        if ($action === self::ACTION_RECEIVE) {
            $state->set('delivery_decision', 'receive');
            $state->set('last_output', '已确认收货：订单 ' . $orderNo . '（' . $summary . '）。感谢确认！');

            return new StopEvent();
        }

        if ($action === self::ACTION_PROBLEM) {
            $state->set('delivery_decision', 'problem');
            $state->set('last_output', '已登记收货异常：订单 ' . $orderNo . '（' . $summary . '）。已转人工跟进处理。');

            return new StopEvent();
        }

        $state->set('delivery_decision', 'expired');
        $state->set('last_output', '订单 ' . $orderNo . ' 超过 24 小时未确认收货，已标记为待跟进。');

        return new StopEvent();
    }
}