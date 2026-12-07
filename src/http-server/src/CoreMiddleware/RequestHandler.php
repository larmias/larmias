<?php

declare(strict_types=1);

namespace Larmias\HttpServer\CoreMiddleware;

use Larmias\Contracts\ContextInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Closure;
use function call_user_func;

class RequestHandler implements RequestHandlerInterface
{
    /**
     * @param ContextInterface $context
     * @param Closure $handler
     */
    public function __construct(protected ContextInterface $context, protected Closure $handler)
    {
    }

    /**
     * @param ServerRequestInterface $request
     * @return ResponseInterface
     */
    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return call_user_func($this->handler, $this->context->set(ServerRequestInterface::class, $request));
    }
}