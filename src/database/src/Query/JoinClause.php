<?php

declare(strict_types=1);

namespace Larmias\Database\Query;

use Closure;
use Larmias\Database\Query\Contracts\JoinClauseInterface;

class JoinClause extends Query implements JoinClauseInterface
{
    /**
     * JOIN ON.
     */
    public function on(mixed $field, mixed $op = null, mixed $value = null, string $logic = 'AND'): static
    {
        if ($field instanceof Closure) {
            return $this->whereClosure($field);
        }

        return $this->whereColumn($field, $op, $value, $logic);
    }

    /**
     * JOIN OR ON.
     */
    public function orOn(mixed $field, mixed $op = null, mixed $value = null): static
    {
        return $this->on($field, $op, $value, 'OR');
    }
}
