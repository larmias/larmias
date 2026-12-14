<?php

declare(strict_types=1);

namespace Larmias\Contracts\Concurrent;

use RuntimeException;
use Throwable;

class ParallelExecutionException extends RuntimeException
{
    /**
     * @var array<int|string, mixed>
     */
    protected array $results = [];

    /**
     * @var array<int|string, Throwable>
     */
    protected array $throwable = [];

    /**
     * @return array<int|string, mixed>
     */
    public function getResults(): array
    {
        return $this->results;
    }

    /**
     * @param array<int|string, mixed> $results
     */
    public function setResults(array $results): void
    {
        $this->results = $results;
    }

    /**
     * @return array<int|string, Throwable>
     */
    public function getThrowable(): array
    {
        return $this->throwable;
    }

    /**
     * @param array<int|string, Throwable> $throwable
     */
    public function setThrowables(array $throwable): void
    {
        $this->throwable = $throwable;
    }
}
