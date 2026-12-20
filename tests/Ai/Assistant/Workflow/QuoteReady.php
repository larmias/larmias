<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use NeuronAI\Workflow\Events\Event;

/**
 * 报价已计算完成，等待确认。
 */
final class QuoteReady implements Event
{
    public function __construct(public readonly string $quoteNo, public readonly string $quoteText)
    {
    }
}