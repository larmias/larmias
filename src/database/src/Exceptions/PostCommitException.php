<?php

declare(strict_types=1);

namespace Larmias\Database\Exceptions;

use Throwable;

class PostCommitException extends DBException
{
    public function __construct(Throwable $previous)
    {
        parent::__construct(
            'Transaction committed, but post-commit processing failed: ' . $previous->getMessage(),
            [],
            '',
            10500,
            $previous
        );
    }
}
