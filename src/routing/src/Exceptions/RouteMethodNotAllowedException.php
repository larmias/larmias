<?php

declare(strict_types=1);

namespace Larmias\Routing\Exceptions;

class RouteMethodNotAllowedException extends RouteException
{
    public function __construct(
        string $path = '',
        string $method = '',
        protected array $allowedMethods = []
    )
    {
        parent::__construct(sprintf('Route Method Not Allowed %s(%s)', $path, $method), 405);
    }

    /**
     * @return string[]
     */
    public function getAllowedMethods(): array
    {
        return $this->allowedMethods;
    }
}
