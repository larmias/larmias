<?php

declare(strict_types=1);

namespace Larmias\HttpServer\Annotation;

use Attribute;
use Larmias\Contracts\CoreMiddlewareInterface;

#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
class PriorityMiddleware
{
    public function __construct(public mixed $middleware, public int $priority = CoreMiddlewareInterface::DEFAULT_PRIORITY)
    {
    }
}