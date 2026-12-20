<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use LarmiasTest\Ai\Assistant\Support\PriceList;
use LarmiasTest\Ai\Assistant\Support\QuoteFormatter;
use NeuronAI\Workflow\Events\StartEvent;
use NeuronAI\Workflow\Node;
use NeuronAI\Workflow\WorkflowState;

use function bin2hex;
use function date;
use function random_bytes;
use function strtoupper;
use function substr;
use function time;
use function trim;

/**
 * 报价流程第一步：查示例价目表算出文字版报价，全程纯代码，不调用模型。
 */
final class QuotePricingNode extends Node
{
    public function __invoke(StartEvent $event, WorkflowState $state): QuoteReady|QuoteFailed
    {
        $product = trim((string) $state->get('product', ''));
        $spec = trim((string) $state->get('spec', ''));
        $quantity = (int) $state->get('quantity', 0);

        $result = PriceList::quote($product, $quantity);

        if (($result['ok'] ?? false) !== true) {
            $reason = (string) ($result['message'] ?? '暂时无法报价。');
            $state->set('failed_reason', $reason);
            $state->set('last_output', $reason);

            return new QuoteFailed($reason);
        }

        $now = time();
        $quoteNo = 'BJ-' . date('Ymd', $now) . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $expiresAt = $now + (int) $state->get('valid_seconds', 7200);

        $quote = [
            'product' => (string) $result['product'],
            'spec' => (string) $result['spec'],
            'unit' => (string) $result['unit'],
            'quantity' => (int) $result['quantity'],
            'unit_price' => (float) $result['unit_price'],
            'total' => (float) $result['total'],
        ];

        $text = QuoteFormatter::quote($quote, $quoteNo, $now, $expiresAt, $spec);

        $state->set('quote_no', $quoteNo);
        $state->set('quote', $quote);
        $state->set('quote_text', $text);
        $state->set('pending_text', $text);
        $state->set('quote_expires_at', $expiresAt);

        return new QuoteReady($quoteNo, $text);
    }
}