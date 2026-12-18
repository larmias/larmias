<?php

declare(strict_types=1);

namespace Larmias\Database\Contracts;

interface SqlPrepareInterface
{
    public function getSql(): string;

    public function setSql(string $sql): SqlPrepareInterface;

    /**
     * @return array<mixed>
     */
    public function getBindings(): array;

    /**
     * @param array<mixed> $bindings
     */
    public function setBindings(array $bindings): SqlPrepareInterface;
}
