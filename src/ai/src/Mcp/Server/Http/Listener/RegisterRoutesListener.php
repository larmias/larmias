<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Http\Listener;

use Larmias\Ai\Mcp\Server\Http\Controller\McpController;
use Larmias\Ai\Mcp\Server\Http\Middleware\McpAuthMiddleware;
use Larmias\Ai\Mcp\Server\Http\Middleware\McpRateLimitMiddleware;
use Larmias\Contracts\ConfigInterface;
use Larmias\Event\Contracts\ListenerInterface;
use Larmias\Framework\Events\BootApplication;
use Larmias\HttpServer\Routing\Router;

use function array_merge;
use function is_array;

/**
 * 应用启动时把 MCP 端点挂到 HTTP 路由。
 */
class RegisterRoutesListener implements ListenerInterface
{
    public function __construct(protected ConfigInterface $config)
    {
    }

    public function listen(): array
    {
        return [BootApplication::class];
    }

    public function process(object $event): void
    {
        $server = (string) $this->config->get('ai.mcp.server.server', 'http');
        $path = (string) $this->config->get('ai.mcp.server.path', '/mcp');
        $middleware = $this->config->get('ai.mcp.server.middleware', []);
        $middleware = is_array($middleware) ? $middleware : [];

        // 限流先于鉴权，避免无效签名穷举消耗鉴权开销
        if ((bool) $this->config->get('ai.mcp.server.rate_limit.enabled', false)) {
            $middleware = array_merge($middleware, [McpRateLimitMiddleware::class]);
        }

        if ((string) $this->config->get('ai.mcp.server.auth.mode', 'none') !== 'none') {
            $middleware = array_merge($middleware, [McpAuthMiddleware::class]);
        }

        Router::addServer($server, function () use ($path, $middleware) {
            Router::group($path, function () {
                Router::post('/', [McpController::class, 'handle']);
                Router::delete('/', [McpController::class, 'end']);
                Router::get('/', [McpController::class, 'stream']);
            })->middleware($middleware);
        });
    }
}
