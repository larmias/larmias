<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Http\Sse;

use Larmias\Ai\Mcp\Server\Contracts\McpNotificationBroadcasterInterface;

/**
 * 基于 SSE 订阅表推送服务端通知。
 */
class SseNotificationBroadcaster implements McpNotificationBroadcasterInterface
{
    public function __construct(protected SseHub $hub)
    {
    }

    public function broadcast(?string $sessionId, array $message): void
    {
        if ($sessionId === null) {
            $this->hub->publishAll($message);

            return;
        }

        $this->hub->publish($sessionId, $message);
    }
}
