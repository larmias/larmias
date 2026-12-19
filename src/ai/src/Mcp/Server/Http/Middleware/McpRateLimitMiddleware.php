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

use function array_reverse;
use function count;
use function ctype_digit;
use function explode;
use function filter_var;
use function inet_pton;
use function intdiv;
use function is_array;
use function is_string;
use function ord;
use function str_contains;
use function strlen;
use function substr;
use function trim;

use const FILTER_VALIDATE_IP;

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
        $remote = $server['remote_addr'] ?? $server['REMOTE_ADDR'] ?? '';
        $remote = is_string($remote) && $remote !== '' ? $remote : '';

        if ($remote === '' || ! $this->isTrustedProxy($remote)) {
            return $remote !== '' ? $remote : 'unknown';
        }

        $headerName = (string) $this->config->get('ai.mcp.server.rate_limit.client_ip_header', 'X-Forwarded-For');
        $header = $headerName !== '' ? trim($request->getHeaderLine($headerName)) : '';

        if ($header === '') {
            return $remote;
        }

        // 从右向左跳过可信代理，取第一个非可信的合法 IP；整条链都不可信时退回直连地址
        $candidates = [...explode(',', $header), $remote];

        foreach (array_reverse($candidates) as $candidate) {
            $ip = trim($candidate);

            if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
                continue;
            }

            if (! $this->isTrustedProxy($ip)) {
                return $ip;
            }
        }

        return $remote;
    }

    protected function isTrustedProxy(string $ip): bool
    {
        $trusted = $this->config->get('ai.mcp.server.rate_limit.trusted_proxies', []);

        if (! is_array($trusted)) {
            return false;
        }

        foreach ($trusted as $entry) {
            if (! is_string($entry) || $entry === '') {
                continue;
            }

            $entry = trim($entry);

            if (str_contains($entry, '/')) {
                if ($this->inCidr($ip, $entry)) {
                    return true;
                }

                continue;
            }

            if ($ip === $entry) {
                return true;
            }
        }

        return false;
    }

    protected function inCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);

        if (count($parts) !== 2 || ! ctype_digit($parts[1])) {
            return false;
        }

        $bits = (int) $parts[1];
        $subnet = trim($parts[0]);

        if (filter_var($ip, FILTER_VALIDATE_IP) === false || filter_var($subnet, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $ipBin = inet_pton($ip);
        $subnetBin = inet_pton($subnet);

        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;

        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }

        if ($remainder === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainder)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
    }
}
