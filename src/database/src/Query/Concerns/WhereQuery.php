<?php

declare(strict_types=1);

namespace Larmias\Database\Query\Concerns;

use Closure;
use Larmias\Database\Contracts\ExpressionInterface;
use Larmias\Database\Entity\Expression;
use Larmias\Database\Exceptions\QueryException;
use Larmias\Database\Query\BaseQuery;

use function in_array;
use function is_array;
use function is_numeric;
use function is_string;
use function Larmias\Support\is_empty;
use function min;
use function sprintf;
use function strtoupper;
use function trim;

/**
 * @mixin BaseQuery
 */
trait WhereQuery
{
    /**
     * WHERE查询.
     */
    public function where(mixed $field, mixed $op = null, mixed $value = null, string $logic = 'AND'): static
    {
        return $this->addWhere($field, $op, $value, $logic, min(func_num_args(), 3));
    }

    /**
     * WHERE OR 查询.
     */
    public function orWhere(mixed $field, mixed $op = null, mixed $value = null): static
    {
        return $this->addWhere($field, $op, $value, 'OR', min(func_num_args(), 3));
    }

    /**
     * WHERE 原生条件查询.
     * @param array<mixed> $bindings
     */
    public function whereRaw(string $expression, array $bindings = []): static
    {
        return $this->where(new Expression($expression, $bindings));
    }

    public function whereNull(string $field, string $logic = 'AND'): static
    {
        return $this->where($field, 'NULL', null, $logic);
    }

    public function whereNotNull(string $field, string $logic = 'AND'): static
    {
        return $this->where($field, 'NOT NULL', null, $logic);
    }

    public function whereIn(string $field, mixed $value, string $logic = 'AND'): static
    {
        return $this->where($field, 'IN', $value, $logic);
    }

    public function whereNotIn(string $field, mixed $value, string $logic = 'AND'): static
    {
        return $this->where($field, 'NOT IN', $value, $logic);
    }

    public function whereBetween(string $field, mixed $value, string $logic = 'AND'): static
    {
        return $this->where($field, 'BETWEEN', $value, $logic);
    }

    public function whereNotBetween(string $field, mixed $value, string $logic = 'AND'): static
    {
        return $this->where($field, 'NOT BETWEEN', $value, $logic);
    }

    public function whereLike(string $field, mixed $value, string $logic = 'AND'): static
    {
        return $this->where($field, 'LIKE', $value, $logic);
    }

    public function whereNotLike(string $field, mixed $value, string $logic = 'AND'): static
    {
        return $this->where($field, 'NOT LIKE', $value, $logic);
    }

    public function whereExists(mixed $value, string $logic = 'AND'): static
    {
        return $this->addExists('EXISTS', $value, $logic);
    }

    public function whereNotExists(mixed $value, string $logic = 'AND'): static
    {
        return $this->addExists('NOT EXISTS', $value, $logic);
    }

    public function whereColumn(string $field, int|string $op, ?string $value = null, string $logic = 'AND'): static
    {
        if ($value === null) {
            $value = $op;
            $op = '=';
        }
        return $this->where($field, 'COLUMN', [$op, $value], $logic);
    }

    /**
     * WHERE CLOSURE.
     */
    public function whereClosure(Closure $closure): static
    {
        return $this->where($closure);
    }

    /**
     * 按条件设置查询.
     */
    public function when(mixed $condition, mixed $query, mixed $otherwise = null): static
    {
        if ($condition instanceof Closure) {
            $condition = $condition($this);
        }

        if ($condition) {
            if ($query instanceof Closure) {
                $query($this, $condition);
            } else {
                $this->where($query);
            }
        } elseif ($otherwise) {
            if ($otherwise instanceof Closure) {
                $otherwise($this, $condition);
            } else {
                $this->where($otherwise);
            }
        }

        return $this;
    }

    protected function addWhere(mixed $field, mixed $op, mixed $value, string $logic, int $argumentCount): static
    {
        if (is_empty($field)) {
            return $this;
        }

        if (is_array($field)) {
            $conditions = $this->parseWhereArray($field);
        } elseif ($field instanceof Closure) {
            $conditions = [$this->parseClosure($field)];
        } elseif ($field instanceof ExpressionInterface) {
            $conditions = [$field];
        } elseif ($argumentCount === 1) {
            $conditions = [$this->parseWhereOp((string) $field)];
        } elseif ($argumentCount === 2) {
            $conditions = [$this->parseWhereOp((string) $field, $op)];
        } else {
            $conditions = [$this->parseWhereOp((string) $field, $op, $value)];
        }

        foreach ($conditions as $condition) {
            $this->options['where'][] = ['logic' => strtoupper($logic), 'condition' => $condition];
        }

        return $this;
    }

    protected function addExists(string $op, mixed $value, string $logic): static
    {
        $logic = strtoupper(trim($logic));
        if (! in_array($logic, ['AND', 'OR'], true)) {
            throw new QueryException(sprintf('Unsupported where logic [%s]', $logic));
        }

        if ($value instanceof Closure) {
            $value = $this->parseClosure($value);
        } elseif (is_string($value)) {
            $value = trim($value);
            if ($value === '') {
                throw new QueryException('Exists value must be a non-empty SQL string or query closure');
            }
        } else {
            throw new QueryException('Exists value must be a non-empty SQL string or query closure');
        }

        $this->options['where'][] = ['logic' => $logic, 'condition' => [$op, $value]];

        return $this;
    }

    /**
     * @param array<mixed> $where
     * @return array<mixed>
     */
    protected function parseWhereArray(array $where): array
    {
        $conditions = [];
        foreach ($where as $key => $value) {
            if (is_array($value)) {
                $conditions[] = is_numeric($key)
                    ? $this->parseWhereOp(...$value)
                    : $this->parseWhereOp((string) $key, ...$value);
            } else {
                $conditions[] = $this->parseWhereOp((string) $key, $value);
            }
        }
        return $conditions;
    }

    protected function parseWhereOp(string $field, mixed $op = null, mixed $value = null): mixed
    {
        $argumentCount = func_num_args();
        if ($argumentCount <= 1) {
            return $field;
        }

        if ($argumentCount === 2) {
            $value = $op;
            $op = '=';
        } elseif ($op === null || (is_string($op) && trim($op) === '')) {
            $op = '=';
        }

        if ($value instanceof Closure) {
            $value = $this->parseClosure($value);
        }

        return [$field, $op, $value];
    }
}
