<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Events;

/**
 * 服务端通知工具列表已变更。
 */
class McpToolsListChangedEvent
{
    public function __construct(
        public readonly string $server,
    ) {
    }
}
