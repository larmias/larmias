<?php

declare(strict_types=1);

namespace Larmias\Middleware;

use Larmias\Contracts\CoreMiddlewareInterface;

class PriorityMiddleware
{
    public function __construct(public mixed $middleware, public int $priority = CoreMiddlewareInterface::DEFAULT_PRIORITY)
    {
    }
}