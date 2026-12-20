<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use NeuronAI\Workflow\Events\Event;

/**
 * 报价无法计算（未知产品、数量不合法等），直接结束流程。
 */
final class QuoteFailed implements Event
{
    public function __construct(public readonly string $reason)
    {
    }
}