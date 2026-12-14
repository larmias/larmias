<?php

declare(strict_types=1);

namespace Larmias\Task\Exceptions;

use RuntimeException;
use Throwable;

class TaskException extends RuntimeException
{
    public function __construct(string $message = '', int $code = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
