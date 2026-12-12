<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Events;

/**
 * 远端工具上报的一次进度。
 */
class McpToolProgressEvent
{
    public function __construct(
        public readonly string $server,
        public readonly string $tool,
        public readonly mixed $progress = null,
        public readonly mixed $total = null,
        public readonly ?string $message = null,
    ) {
    }
}
