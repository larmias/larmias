<?php

declare(strict_types=1);

namespace Larmias\Database\Entity;

use Larmias\Database\Contracts\ExpressionInterface;

class Expression implements ExpressionInterface
{
    /**
     * @param array<mixed> $bindings
     */
    public function __construct(protected string $value, protected array $bindings = [])
    {
    }

    public function getValue(): string
    {
        return $this->value;
    }

    public function setValue(string $value): ExpressionInterface
    {
        $this->value = $value;
        return $this;
    }

    /**
     * @return array<mixed>
     */
    public function getBindings(): array
    {
        return $this->bindings;
    }

    /**
     * @param array<mixed> $bindings
     */
    public function setBindings(array $bindings): ExpressionInterface
    {
        $this->bindings = $bindings;
        return $this;
    }
}
