<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

class SampleService
{
    public function __construct(protected string $value = 'from-container')
    {
    }

    public function value(): string
    {
        return $this->value;
    }
}
