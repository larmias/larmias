<?php

declare(strict_types=1);

namespace Larmias\Database\Contracts;

interface ExpressionInterface
{
    public function getValue(): string;

    public function setValue(string $value): ExpressionInterface;

    /**
     * @return array<mixed>
     */
    public function getBindings(): array;

    /**
     * @param array<mixed> $bindings
     */
    public function setBindings(array $bindings): ExpressionInterface;
}
