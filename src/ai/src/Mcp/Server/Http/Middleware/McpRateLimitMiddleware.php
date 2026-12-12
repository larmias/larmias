<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Http\Middleware;

use Larmias\Ai\Mcp\Server\Http\RateLimit\RateLimiter;
use Larmias\Ai\Mcp\Server\Protocol\ErrorCode;
use Larmias\Contracts\ConfigInterface;
use Larmias\HttpServer\Contracts\ResponseInterface;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function is_string;

/**
 * MCP 端点限流，按客户端地址固定窗口计数。
 */
class McpRateLimitMiddleware implements MiddlewareInterface
{
    public function __construct(
        protected ConfigInterface $config,
        protected ResponseInterface $response,
        protected RateLimiter $limiter,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): PsrResponseInterface
    {
        if (! (bool) $this->config->get('ai.mcp.server.rate_limit.enabled', false)) {
            return $handler->handle($request);
        }

        $max = (int) $this->config->get('ai.mcp.server.rate_limit.max', 120);
        $window = (int) $this->config->get('ai.mcp.server.rate_limit.window', 60);

        if ($this->limiter->attempt($this->key($request), $max, $window)) {
            return $handler->handle($request);
        }

        return $this->response->json([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => ['code' => ErrorCode::RATE_LIMITED, 'message' => 'Too many requests.'],
        ])->withStatus(429)->withHeader('Retry-After', (string) $window);
    }

    protected function key(ServerRequestInterface $request): string
    {
        $server = $request->getServerParams();
        $ip = $server['remote_addr'] ?? $server['REMOTE_ADDR'] ?? '';

        return is_string($ip) && $ip !== '' ? $ip : 'unknown';
    }
}
