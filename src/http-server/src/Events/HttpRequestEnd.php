<?php

declare(strict_types=1);

namespace Larmias\HttpServer\Events;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

class HttpRequestEnd
{
    public function __construct(public ServerRequestInterface $request, public ResponseInterface $response, public ?Throwable $throwable = null)
    {
    }
}