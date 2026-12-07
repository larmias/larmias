<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Larmias\Ai\Agent\Tools\Tool;

class SampleTool extends Tool
{
    protected string $name = 'sample_lookup';

    protected ?string $description = 'Look up a sample value.';

    public function __construct(protected SampleService $service)
    {
    }

    public function __invoke(): string
    {
        return $this->service->value();
    }

    protected function properties(): array
    {
        return [];
    }
}
