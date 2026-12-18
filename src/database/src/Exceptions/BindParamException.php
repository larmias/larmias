<?php

declare(strict_types=1);

namespace Larmias\Database\Exceptions;

use Throwable;

class BindParamException extends DBException
{
    /**
     * @param array<mixed> $config
     * @param array<mixed> $bindings
     */
    public function __construct(
        string $message = 'An exception occurred in the database.',
        array $config = [],
        string $sql = '',
        protected array $bindings = [],
        int $code = 10502,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $config, $sql, $code, $previous);
    }

    /**
     * @return array<mixed>
     */
    public function getBindings(): array
    {
        return $this->bindings;
    }
}
