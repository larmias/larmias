<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Larmias\Ai\Agent\Agent;

class ApprovalAgent extends Agent
{
    protected function instructions(): string
    {
        return 'You are an agent allowed to run sensitive tools.';
    }

    protected function tools(): array
    {
        return [ApprovalTool::class];
    }
}
