<?php

declare(strict_types=1);

namespace Larmias\Database\Exceptions;

use Throwable;

class PDOException extends DBException
{
    /**
     * @var array<mixed>
     */
    protected array $error;

    /**
     * @param array<mixed> $config
     */
    public function __construct(
        \PDOException $PDOException,
        protected array $config = [],
        protected string $sql = '',
        int $code = 10500,
        ?Throwable $previous = null
    ) {
        parent::__construct($PDOException->getMessage(), $config, $sql, $code, $previous);
        $this->error = (array) $PDOException->errorInfo;
    }

    /**
     * @return array<mixed>
     */
    public function getError(): array
    {
        return $this->error;
    }
}
