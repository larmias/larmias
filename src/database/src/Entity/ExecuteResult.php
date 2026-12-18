<?php

declare(strict_types=1);

namespace Larmias\Database\Entity;

use Larmias\Database\Contracts\ExecuteResultInterface;

class ExecuteResult implements ExecuteResultInterface
{
    /**
     * @param array<mixed> $executeBindings
     * @param array<mixed> $resultSet
     */
    public function __construct(
        protected string $executeSql = '',
        protected array $executeBindings = [],
        protected float $executeTime = 0.0,
        protected int $rowCount = 0,
        protected array $resultSet = [],
        protected ?string $insertId = null,
    ) {
    }

    public function getExecuteSql(): string
    {
        return $this->executeSql;
    }

    /**
     * @return array<mixed>
     */
    public function getExecuteBindings(): array
    {
        return $this->executeBindings;
    }

    public function getExecuteTime(): float
    {
        return $this->executeTime;
    }

    public function getRowCount(): int
    {
        return $this->rowCount;
    }

    /**
     * @return array<mixed>
     */
    public function getResultSet(): array
    {
        return $this->resultSet;
    }

    public function getInsertId(): ?string
    {
        return $this->insertId;
    }
}
