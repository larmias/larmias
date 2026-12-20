<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use DateTimeImmutable;
use Larmias\Ai\Workflow\Nodes\Concerns\Interrupts;
use LarmiasTest\Ai\Assistant\Support\QuoteFormatter;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Workflow\Events\StopEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

use function is_array;
use function time;

/**
 * 报价流程第二步：人工卡点，等发起人本人确认或取消。
 */
final class QuoteConfirmNode extends Node
{
    use Interrupts;

    public const ACTION_CONFIRM = 'quote_confirm';

    public const ACTION_CANCEL = 'quote_cancel';

    public function __invoke(QuoteReady $event, WorkflowState $state): StopEvent
    {
        $quoteNo = (string) $state->get('quote_no', $event->quoteNo);
        $expiresAt = (int) $state->get('quote_expires_at', time());

        $payload = $this->approve('请确认报价', [
            new Action(self::ACTION_CONFIRM, '确认报价', '确认后将生成正式报价单'),
            new Action(self::ACTION_CANCEL, '取消报价', '取消本次报价，不生成报价单'),
        ], new DateTimeImmutable('@' . $expiresAt));

        $action = is_array($payload) ? (string) ($payload['action'] ?? '') : '';

        if ($action === self::ACTION_CONFIRM) {
            $quote = (array) $state->get('quote', []);
            $quote['quote_no'] = $quoteNo;

            $state->set('decision', 'confirmed');
            $state->set('quotation_no', $quoteNo);
            $state->set('last_output', QuoteFormatter::quotation($quote, time()));

            return new StopEvent();
        }

        if ($action === self::ACTION_CANCEL) {
            $state->set('decision', 'cancelled');
            $state->set('last_output', '已取消报价 ' . $quoteNo . '，未生成报价单。');

            return new StopEvent();
        }

        $state->set('decision', 'expired');
        $state->set('last_output', '报价 ' . $quoteNo . ' 已超时失效，未生成报价单。需要的话可以重新询价。');

        return new StopEvent();
    }
}