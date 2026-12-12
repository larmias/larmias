<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp\Server\Fixtures;

use Larmias\Ai\Mcp\Server\Contracts\McpNotificationBroadcasterInterface;

/**
 * 记录服务端主动推送的通知。
 */
class RecordingBroadcaster implements McpNotificationBroadcasterInterface
{
    /**
     * @var array<int, array{session: null|string, message: array<string, mixed>}>
     */
    public array $messages = [];

    /**
     * @param array<string, mixed> $message
     */
    public function broadcast(?string $sessionId, array $message): void
    {
        $this->messages[] = ['session' => $sessionId, 'message' => $message];
    }
}
