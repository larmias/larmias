<?php

declare(strict_types=1);

namespace Larmias\JWTAuth\Parser;

use Larmias\Contracts\ContextInterface;
use Larmias\JWTAuth\Contracts\ParserInterface;
use Psr\Http\Message\ServerRequestInterface;

class RequestParser implements ParserInterface
{
    /**
     * @param ContextInterface $context
     */
    public function __construct(protected ContextInterface $context)
    {
    }

    /**
     * @return string
     */
    public function parse(): string
    {
        /** @var ServerRequestInterface $request */
        $request = $this->context->get(ServerRequestInterface::class);
        $header = $request->getHeaderLine('Authorization');
        if ($header && preg_match('/^\s*Bearer\s+(\S+)\s*$/i', $header, $matches)) {
            return $matches[1];
        }

        if ($request->hasHeader('token')) {
            return $request->getHeaderLine('token');
        }

        if (isset($request->getQueryParams()['token']) && ($request->getAttribute('jwt_allow_query_token') ?? false)) {
            return $request->getQueryParams()['token'];
        }
        return '';
    }
}
