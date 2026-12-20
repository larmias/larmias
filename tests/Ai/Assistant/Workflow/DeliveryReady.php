<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Workflow;

use NeuronAI\Workflow\Events\Event;

/**
 * 收货通知已整理完成，等待用户确认收货情况。
 */
final class DeliveryReady implements Event
{
    public function __construct(public readonly string $orderNo, public readonly string $noticeText)
    {
    }
}