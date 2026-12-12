<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Events;

/**
 * MCP 会话创建或关闭。
 */
class McpSessionEvent
{
    public function __construct(
        public readonly string $sessionId,
        public readonly string $action,
    ) {
    }
}
