<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use NeuronAI\Workflow\Events\Event;

final class Approved implements Event
{
    public function __construct(public readonly int $amount)
    {
    }
}
