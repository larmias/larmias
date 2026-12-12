<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Message;

/**
 * 工具执行结果，最终会序列化成 MCP 的 tools/call 结果。
 */
class ToolResult
{
    /**
     * @param array<int, array<string, mixed>> $content
     * @param null|array<string, mixed> $structuredContent
     */
    public function __construct(
        public readonly array $content = [],
        public readonly bool $isError = false,
        public readonly ?array $structuredContent = null,
    ) {
    }

    public static function text(string $text): self
    {
        return new self([['type' => 'text', 'text' => $text]]);
    }

    public static function error(string $message): self
    {
        return new self([['type' => 'text', 'text' => $message]], true);
    }
}
