<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Larmias\Ai\Agent\Agent;

class SampleAgent extends Agent
{
    protected function instructions(): string
    {
        return 'You are a sample agent.';
    }

    protected function tools(): array
    {
        return [SampleTool::class];
    }
}
