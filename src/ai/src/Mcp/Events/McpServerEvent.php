<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Events;

use Throwable;

/**
 * MCP 会话建立、断开或出错。
 */
class McpServerEvent
{
    public function __construct(
        public readonly string $server,
        public readonly bool $connected,
        public readonly ?Throwable $error = null,
    ) {
    }
}
