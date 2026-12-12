<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Http\Sse;

use Larmias\Ai\Mcp\Server\Contracts\NotificationSenderInterface;
use Larmias\HttpServer\Contracts\SseHandlerInterface;
use Larmias\HttpServer\Message\ServerSentEvents;

use function json_encode;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;

/**
 * 把 JSON-RPC 通知写成 SSE message 事件。
 */
class SseNotificationSender implements NotificationSenderInterface
{
    public function __construct(protected SseHandlerInterface $handler)
    {
    }

    public function send(array $message): void
    {
        $this->handler->write(ServerSentEvents::make([
            'event' => 'message',
            'data' => json_encode(
                $message,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            ),
        ]));
    }
}
