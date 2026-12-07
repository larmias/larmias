<?php

declare(strict_types=1);

namespace Larmias\Routing\Exceptions;

class RouteMethodNotAllowedException extends RouteException
{
    public function __construct(string $path = '', string $method = '')
    {
        parent::__construct(sprintf('Route Method Not Allowed %s(%s)', $path, $method), 404);
    }
}