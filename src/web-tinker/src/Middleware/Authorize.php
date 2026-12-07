<?php

declare(strict_types=1);

namespace Larmias\WebTinker\Middleware;

use Larmias\Contracts\ConfigInterface;
use Larmias\HttpServer\Contracts\ResponseInterface;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

class Authorize implements MiddlewareInterface
{
    public function __construct(
        protected ConfigInterface   $config,
        protected ResponseInterface $response
    )
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): PsrResponseInterface
    {
        return $this->allowedToUseTinker()
            ? $handler->handle($request)
            : $this->response->html('')->withStatus(403);
    }

    protected function allowedToUseTinker(): bool
    {
        return (bool)$this->config->get('web-tinker.enabled', false);
    }
}
