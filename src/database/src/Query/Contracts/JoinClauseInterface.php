<?php

declare(strict_types=1);

namespace Larmias\Database\Query\Contracts;

interface JoinClauseInterface
{
    /**
     * JOIN ON.
     */
    public function on(mixed $field, mixed $op = null, mixed $value = null, string $logic = 'AND'): static;

    /**
     * JOIN OR ON.
     */
    public function orOn(mixed $field, mixed $op = null, mixed $value = null): static;
}
