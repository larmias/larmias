<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Protocol;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Contracts\McpClientRequesterInterface;
use Larmias\Ai\Mcp\Server\Contracts\McpNotificationBroadcasterInterface;
use Larmias\Client\Runtime;
use stdClass;
use Throwable;

use function is_array;
use function microtime;
use function sprintf;

/**
 * 通过广播通道向客户端发起反向请求，并轮询等待回包。
 *
 * 等待期间必须让出当前协程，因此只在协程 worker + SSE 长连接下可用；
 * 客户端回包要落在同一个 worker，跨 worker 需要额外的 pub/sub。
 */
class ClientRequester implements McpClientRequesterInterface
{
    /**
     * 轮询间隔，秒。
     */
    protected const POLL_INTERVAL = 0.01;

    public function __construct(
        protected ServerRequestRegistry $registry,
        protected ?McpNotificationBroadcasterInterface $broadcaster = null,
        protected float $timeout = 30.0,
    ) {
    }

    public function roots(?string $sessionId = null): array
    {
        return $this->request($sessionId, 'roots/list');
    }

    public function sample(?string $sessionId, array $params): array
    {
        return $this->request($sessionId, 'sampling/createMessage', $params);
    }

    public function elicit(?string $sessionId, array $params): array
    {
        return $this->request($sessionId, 'elicitation/create', $params);
    }

    public function send(?string $sessionId, string $method, array $params = []): int
    {
        if ($sessionId === null || $sessionId === '') {
            // 无会话时无法定位客户端，广播会打到所有连接
            throw new AiException(sprintf(
                'MCP client request [%s] needs a session id.',
                $method
            ));
        }

        if ($this->broadcaster === null) {
            throw new AiException(sprintf(
                'MCP client request [%s] needs a notification broadcaster (SSE transport).',
                $method
            ));
        }

        $id = $this->registry->nextId();
        $this->registry->register($id, $sessionId, $this->timeout);

        try {
            $this->broadcaster->broadcast($sessionId, [
                'jsonrpc' => '2.0',
                'id' => $id,
                'method' => $method,
                'params' => $params === [] ? new stdClass() : $params,
            ]);
        } catch (Throwable $e) {
            $this->registry->forget($id);

            throw new AiException(
                sprintf('Unable to send MCP client request [%s]: %s', $method, $e->getMessage()),
                0,
                $e
            );
        }

        return $id;
    }

    public function await(int $id): array
    {
        $deadline = microtime(true) + $this->timeout;

        while (microtime(true) < $deadline) {
            $response = $this->registry->take($id);

            if ($response !== null) {
                return $this->result($response);
            }

            // 非协程环境无法在等待时让出执行权，继续轮询只会卡死 worker
            if (! Runtime::isCo()) {
                break;
            }

            Runtime::sleep(self::POLL_INTERVAL);
        }

        $this->registry->forget($id);

        throw new AiException(sprintf('MCP client did not respond to request [%d] in time.', $id));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    protected function request(?string $sessionId, string $method, array $params = []): array
    {
        return $this->await($this->send($sessionId, $method, $params));
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    protected function result(array $response): array
    {
        if (isset($response['error'])) {
            $error = is_array($response['error']) ? $response['error'] : [];

            throw new AiException(
                (string) ($error['message'] ?? 'The MCP client refused the request.'),
                (int) ($error['code'] ?? 0)
            );
        }

        $result = $response['result'] ?? null;

        return is_array($result) ? $result : [];
    }
}
