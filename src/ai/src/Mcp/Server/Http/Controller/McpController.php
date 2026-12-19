<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Http\Controller;

use JsonException;
use Larmias\Ai\Mcp\Server\Http\Sse\SseHub;
use Larmias\Ai\Mcp\Server\Http\Sse\SseNotificationSender;
use Larmias\Ai\Mcp\Server\Protocol\ErrorCode;
use Larmias\Ai\Mcp\Server\Protocol\McpProtocol;
use Larmias\Client\Runtime;
use Larmias\Contracts\ConfigInterface;
use Larmias\HttpServer\Contracts\RequestInterface;
use Larmias\HttpServer\Contracts\ResponseInterface;
use Larmias\HttpServer\Contracts\SseHandlerInterface;
use Larmias\HttpServer\Message\ServerSentEvents;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;

use function array_is_list;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function str_contains;
use function strlen;
use function strtolower;
use function time;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * MCP Streamable HTTP 端点：POST 处理 JSON-RPC，GET 建立 SSE 通知流，DELETE 结束会话。
 */
class McpController
{
    public function __construct(
        protected RequestInterface $request,
        protected ResponseInterface $response,
        protected McpProtocol $protocol,
        protected ConfigInterface $config,
        protected SseHub $hub,
    ) {
    }

    public function handle(): PsrResponseInterface
    {
        $origin = $this->request->header('Origin');

        if (! $this->originAllowed(is_string($origin) ? $origin : null)) {
            return $this->jsonError(null, ErrorCode::INVALID_REQUEST, 'Origin is not allowed.', 403);
        }

        if (! $this->protocolVersionAllowed()) {
            return $this->jsonError(
                null,
                ErrorCode::INVALID_REQUEST,
                'Unsupported MCP-Protocol-Version.',
                400
            );
        }

        $body = (string) $this->request->getBody();
        $limit = (int) $this->config->get('ai.mcp.server.max_body_size', 1048576);

        if ($limit > 0 && strlen($body) > $limit) {
            return $this->jsonError(null, ErrorCode::INVALID_REQUEST, 'Payload too large.', 413);
        }

        $contentType = strtolower((string) $this->request->header('Content-Type', ''));

        if ($contentType !== '' && ! str_contains($contentType, 'application/json')) {
            return $this->jsonError(
                null,
                ErrorCode::INVALID_REQUEST,
                'Content-Type must be application/json.',
                415
            );
        }

        try {
            $message = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->jsonError(null, ErrorCode::PARSE_ERROR, 'Invalid JSON payload.', 400);
        }

        if (! is_array($message)) {
            return $this->jsonError(null, ErrorCode::INVALID_REQUEST, 'Request body must be a JSON object.', 400);
        }

        $sessionHeader = $this->request->header('Mcp-Session-Id');
        $sessionId = is_string($sessionHeader) && $sessionHeader !== '' ? $sessionHeader : null;

        if ($this->shouldStream($message)) {
            return $this->streamRequest($message, $sessionId);
        }

        $result = $this->protocol->handle($message, $sessionId);
        $payload = $result['payload'];

        if ($payload === null) {
            return $this->response->raw('')->withStatus(202);
        }

        $status = ($payload['error']['code'] ?? null) === ErrorCode::SESSION_NOT_FOUND ? 404 : 200;
        $response = $this->response->json($payload)->withStatus($status);

        if ($result['session'] !== null) {
            $response = $response
                ->withHeader('Mcp-Session-Id', $result['session']->id)
                ->withHeader('MCP-Protocol-Version', $result['session']->protocolVersion);
        }

        return $response;
    }

    public function end(): PsrResponseInterface
    {
        $origin = $this->request->header('Origin');

        if (! $this->originAllowed(is_string($origin) ? $origin : null)) {
            return $this->jsonError(null, ErrorCode::INVALID_REQUEST, 'Origin is not allowed.', 403);
        }

        if (! $this->protocolVersionAllowed()) {
            return $this->jsonError(null, ErrorCode::INVALID_REQUEST, 'Unsupported MCP-Protocol-Version.', 400);
        }

        $sessionId = $this->request->header('Mcp-Session-Id');
        $sessionId = is_string($sessionId) && $sessionId !== '' ? $sessionId : null;
        $existed = $sessionId !== null && $this->protocol->hasSession($sessionId);
        $this->protocol->endSession($sessionId);

        if ($existed) {
            $this->hub->closeSession($sessionId);
        }

        return $this->response->raw('')->withStatus(204);
    }

    public function stream(): PsrResponseInterface
    {
        $origin = $this->request->header('Origin');

        if (! $this->originAllowed(is_string($origin) ? $origin : null)) {
            return $this->jsonError(null, ErrorCode::INVALID_REQUEST, 'Origin is not allowed.', 403);
        }

        if (! $this->protocolVersionAllowed()) {
            return $this->jsonError(null, ErrorCode::INVALID_REQUEST, 'Unsupported MCP-Protocol-Version.', 400);
        }

        if (! (bool) $this->config->get('ai.mcp.server.sse.enabled', false)) {
            return $this->jsonError(
                null,
                ErrorCode::INVALID_REQUEST,
                'SSE is not enabled.',
                405
            )->withHeader('Allow', 'POST, DELETE');
        }

        $sessionHeader = $this->request->header('Mcp-Session-Id');
        $sessionId = is_string($sessionHeader) && $sessionHeader !== '' ? $sessionHeader : null;

        if (! $this->protocol->hasSession($sessionId)) {
            return $this->jsonError(
                null,
                ErrorCode::SESSION_NOT_FOUND,
                'MCP session not found or expired.',
                404
            );
        }

        $key = $sessionId ?? 'anonymous';
        $perSession = max(1, (int) $this->config->get('ai.mcp.server.sse.max_streams_per_session', 4));
        $total = max(1, (int) $this->config->get('ai.mcp.server.sse.max_streams', 1000));

        if ($this->hub->count($key) >= $perSession || $this->hub->count() >= $total) {
            return $this->jsonError(null, ErrorCode::RATE_LIMITED, 'Too many SSE streams.', 429);
        }

        return $this->response->sse(function (SseHandlerInterface $handler) use ($key): void {
            $this->hub->attach($key, $handler);

            $interval = max(1, (int) $this->config->get('ai.mcp.server.sse.keep_alive', 15));
            $maxSeconds = (int) $this->config->get('ai.mcp.server.sse.max_stream_seconds', 300);
            $deadline = $maxSeconds > 0 ? time() + $maxSeconds : 0;

            try {
                while (! $handler->isEnd()) {
                    if ($deadline > 0 && time() >= $deadline) {
                        break;
                    }

                    // 没有事件循环时无法长连接，发一次心跳后结束
                    if (Runtime::getTimer() === null) {
                        break;
                    }

                    Runtime::sleep((float) $interval);

                    // 写失败说明客户端已断开，继续心跳只会占着协程直到超时
                    if (! $handler->write(ServerSentEvents::make(['comment' => 'keep-alive']))) {
                        break;
                    }
                }
            } finally {
                $this->hub->detach($key, $handler);
            }

            $handler->end();
        });
    }

    /**
     * @param array<string, mixed> $message
     */
    protected function shouldStream(array $message): bool
    {
        if (! (bool) $this->config->get('ai.mcp.server.sse.enabled', false)) {
            return false;
        }

        // initialize 必须走 JSON：流式响应无法写回新签发的 Mcp-Session-Id
        if (($message['method'] ?? null) === 'initialize') {
            return false;
        }

        $accept = strtolower((string) $this->request->header('Accept', ''));

        return str_contains($accept, 'text/event-stream');
    }

    /**
     * @param array<string, mixed> $message
     */
    protected function streamRequest(array $message, ?string $sessionId): PsrResponseInterface
    {
        return $this->response->sse(function (SseHandlerInterface $handler) use ($message, $sessionId): void {
            $result = $this->protocol->handle($message, $sessionId, new SseNotificationSender($handler));

            if ($result['payload'] !== null) {
                // 批量请求的响应是数组：每条响应单独发一个事件，客户端才能按「一事件一消息」解析
                $payloads = array_is_list($result['payload']) ? $result['payload'] : [$result['payload']];

                foreach ($payloads as $payload) {
                    $payload = is_array($payload) ? $payload : [];

                    try {
                        // 编码失败时不能发出空 data 帧，客户端既拿不到结果也拿不到错误
                        $data = json_encode(
                            $payload,
                            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                        );
                    } catch (JsonException) {
                        $data = (string) json_encode([
                            'jsonrpc' => '2.0',
                            'id' => $payload['id'] ?? null,
                            'error' => ['code' => ErrorCode::INTERNAL_ERROR, 'message' => 'Response could not be encoded.'],
                        ]);
                    }

                    $handler->write(ServerSentEvents::make([
                        'event' => 'message',
                        'data' => $data,
                    ]));
                }
            }

            $handler->end();
        });
    }

    protected function originAllowed(?string $origin): bool
    {
        // 非浏览器客户端不带 Origin，直接放行；带 Origin 的请求必须命中白名单，空名单即拒绝所有浏览器来源
        if ($origin === null) {
            return true;
        }

        $allow = $this->config->get('ai.mcp.server.origin.allow', []);

        return is_array($allow) && in_array($origin, $allow, true);
    }

    /**
     * 客户端在后续请求里带的 MCP-Protocol-Version 必须是协商过的版本；缺省时放行。
     */
    protected function protocolVersionAllowed(): bool
    {
        $version = $this->request->header('MCP-Protocol-Version');

        if (! is_string($version) || $version === '') {
            return true;
        }

        $versions = $this->config->get('ai.mcp.server.protocol.versions', ['2025-06-18']);

        return is_array($versions) && in_array($version, $versions, true);
    }

    protected function jsonError(mixed $id, int $code, string $message, int $status): PsrResponseInterface
    {
        return $this->response->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ])->withStatus($status);
    }
}
