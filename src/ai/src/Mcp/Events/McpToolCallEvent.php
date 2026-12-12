<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Events;

use NeuronAI\Tools\ToolOutput;
use Throwable;

/**
 * 一次 MCP 工具调用的结果。
 */
class McpToolCallEvent
{
    /**
     * @param array<string, mixed> $arguments
     */
    public function __construct(
        public readonly string $server,
        public readonly string $tool,
        public readonly array $arguments,
        public readonly float $duration,
        public readonly bool $success,
        public readonly ?ToolOutput $output = null,
        public readonly ?Throwable $error = null,
    ) {
    }
}
