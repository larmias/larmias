<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Http\Middleware;

use Larmias\Ai\Mcp\Server\Http\Auth\SignatureVerifier;
use Larmias\Contracts\ConfigInterface;
use Larmias\HttpServer\Contracts\ResponseInterface;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

use function hash_equals;
use function str_starts_with;
use function strtolower;
use function substr;
use function trim;

/**
 * MCP 端点鉴权：none / token / signature。
 */
class McpAuthMiddleware implements MiddlewareInterface
{
    public function __construct(
        protected ConfigInterface $config,
        protected ResponseInterface $response,
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): PsrResponseInterface
    {
        $mode = (string) $this->config->get('ai.mcp.server.auth.mode', 'none');

        if ($mode === '' || $mode === 'none') {
            return $handler->handle($request);
        }

        if ($mode === 'signature') {
            $secret = (string) $this->config->get('ai.mcp.server.auth.signature_secret', '');

            if ($secret === '') {
                return $this->unauthorized('MCP signature secret is not configured.', 500);
            }

            return $this->verifySignature($request, $secret)
                ? $handler->handle($request)
                : $this->unauthorized('Unauthorized.');
        }

        $token = (string) $this->config->get('ai.mcp.server.auth.token', '');

        if ($token === '') {
            return $this->unauthorized('MCP auth token is not configured.', 500);
        }

        return $this->verifyToken($request, $token)
            ? $handler->handle($request)
            : $this->unauthorized('Unauthorized.');
    }

    protected function verifyToken(ServerRequestInterface $request, string $token): bool
    {
        $header = (string) $this->config->get('ai.mcp.server.auth.header', 'Authorization');
        $provided = trim($request->getHeaderLine($header));

        if (str_starts_with(strtolower($provided), 'bearer ')) {
            $provided = trim(substr($provided, 7));
        }

        return hash_equals($token, $provided);
    }

    protected function verifySignature(ServerRequestInterface $request, string $secret): bool
    {
        $signatureHeader = (string) $this->config->get('ai.mcp.server.auth.signature_header', 'X-MCP-Signature');
        $timestampHeader = (string) $this->config->get('ai.mcp.server.auth.timestamp_header', 'X-MCP-Timestamp');
        $signature = trim($request->getHeaderLine($signatureHeader));
        $timestamp = trim($request->getHeaderLine($timestampHeader));

        if ($signature === '' || $timestamp === '') {
            return false;
        }

        $verifier = new SignatureVerifier(
            $secret,
            (int) $this->config->get('ai.mcp.server.auth.signature_window', 300)
        );

        return $verifier->verify((string) $request->getBody(), $timestamp, $signature);
    }

    protected function unauthorized(string $message, int $status = 401): PsrResponseInterface
    {
        return $this->response->json([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => ['code' => -32000, 'message' => $message],
        ])->withStatus($status)->withHeader('WWW-Authenticate', 'Bearer');
    }
}
