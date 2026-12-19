<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Http\Sse;

use Larmias\HttpServer\Contracts\SseHandlerInterface;
use Larmias\HttpServer\Message\ServerSentEvents;
use Stringable;

use function array_keys;
use function count;
use function json_encode;
use function spl_object_id;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 单 worker 内的 SSE 订阅表。
 *
 * 跨 worker 推送需要额外的 pub/sub，D2 暂不处理。
 */
class SseHub
{
    /**
     * @var array<string, array<int, SseHandlerInterface>>
     */
    protected array $streams = [];

    public function attach(string $sessionId, SseHandlerInterface $handler): void
    {
        $this->streams[$sessionId][spl_object_id($handler)] = $handler;
    }

    public function detach(string $sessionId, SseHandlerInterface $handler): void
    {
        unset($this->streams[$sessionId][spl_object_id($handler)]);

        if (($this->streams[$sessionId] ?? []) === []) {
            unset($this->streams[$sessionId]);
        }
    }

    /**
     * @param array<string, mixed> $message
     */
    public function publish(string $sessionId, array $message): void
    {
        if (! isset($this->streams[$sessionId])) {
            return;
        }

        $frame = (string) ServerSentEvents::make([
            'event' => 'message',
            'data' => json_encode(
                $message,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
        ]);

        foreach ($this->streams[$sessionId] as $handler) {
            if (! $handler->write($frame)) {
                $this->detach($sessionId, $handler);
            }
        }
    }

    /**
     * @param array<string, mixed> $message
     */
    public function publishAll(array $message): void
    {
        foreach (array_keys($this->streams) as $sessionId) {
            $this->publish((string) $sessionId, $message);
        }
    }

    public function count(?string $sessionId = null): int
    {
        if ($sessionId !== null) {
            return count($this->streams[$sessionId] ?? []);
        }

        $total = 0;

        foreach ($this->streams as $handlers) {
            $total += count($handlers);
        }

        return $total;
    }

    /**
     * 结束指定会话的全部 SSE 流.
     *
     * @return int 关闭的流数量
     */
    public function closeSession(string $sessionId, string|Stringable $data = ''): int
    {
        $handlers = $this->streams[$sessionId] ?? [];

        if ($handlers === []) {
            return 0;
        }

        unset($this->streams[$sessionId]);

        foreach ($handlers as $handler) {
            $handler->end($data);
        }

        return count($handlers);
    }

    /**
     * 主动结束所有 SSE 流，用于进程退出前的优雅收尾。
     *
     * @return int 关闭的流数量
     */
    public function closeAll(string|Stringable $data = ''): int
    {
        $closed = 0;

        foreach ($this->streams as $handlers) {
            foreach ($handlers as $handler) {
                $handler->end($data);
                ++$closed;
            }
        }

        $this->streams = [];

        return $closed;
    }
}
