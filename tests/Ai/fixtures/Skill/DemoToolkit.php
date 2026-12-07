<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Skill;

use NeuronAI\Tools\Toolkits\AbstractToolkit;

class DemoToolkit extends AbstractToolkit
{
    public function guidelines(): ?string
    {
        return '盖章前先确认单据编号，不要在空白单据上盖章。';
    }

    public function provide(): array
    {
        return [new StampTool()];
    }
}
