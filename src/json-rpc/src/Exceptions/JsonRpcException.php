<?php

declare(strict_types=1);

namespace Larmias\JsonRpc\Exceptions;

use RuntimeException;
use Throwable;

class JsonRpcException extends RuntimeException
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public int|string|null $requestId = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
