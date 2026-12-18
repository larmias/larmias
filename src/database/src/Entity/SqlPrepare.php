<?php

declare(strict_types=1);

namespace Larmias\Database\Entity;

use Larmias\Database\Contracts\SqlPrepareInterface;

class SqlPrepare implements SqlPrepareInterface
{
    /**
     * @param array<mixed> $bindings
     */
    public function __construct(protected string $sql = '', protected array $bindings = [])
    {
    }

    public function getSql(): string
    {
        return $this->sql;
    }

    public function setSql(string $sql): SqlPrepare
    {
        $this->sql = $sql;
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
    public function setBindings(array $bindings): SqlPrepare
    {
        $this->bindings = $bindings;
        return $this;
    }
}
