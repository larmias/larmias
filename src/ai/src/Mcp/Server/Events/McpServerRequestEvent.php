<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Events;

/**
 * 一次 MCP 请求完成。
 */
class McpServerRequestEvent
{
    public function __construct(
        public readonly string $method,
        public readonly mixed $id,
        public readonly ?string $sessionId,
        public readonly float $duration,
        public readonly bool $success,
    ) {
    }
}
