<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Builder;

use Larmias\Database\Query\Builder\Builder;

class TestBuilder extends Builder
{
    public function escapeField(string $field): string
    {
        return $field;
    }
}