<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Events;

/**
 * 一次 MCP 工具调用完成。
 */
class McpServerToolEvent
{
    public function __construct(
        public readonly string $tool,
        public readonly float $duration,
        public readonly bool $isError,
    ) {
    }
}
