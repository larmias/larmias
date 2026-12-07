<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Skill;

use Larmias\Ai\Agent\Tools\Tool;

class StampTool extends Tool
{
    protected string $name = 'stamp';

    protected ?string $description = 'Stamp a document with the current operator.';

    public function __invoke(): string
    {
        return 'stamped';
    }

    protected function properties(): array
    {
        return [];
    }
}
