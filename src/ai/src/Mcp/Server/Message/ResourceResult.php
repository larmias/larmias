<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Message;

/**
 * MCP 资源读取结果。
 */
class ResourceResult
{
    /**
     * @param array<int, array<string, mixed>> $contents
     */
    public function __construct(public readonly array $contents)
    {
    }

    public static function text(string $uri, string $text, ?string $mimeType = null): self
    {
        $content = ['uri' => $uri, 'text' => $text];

        if ($mimeType !== null) {
            $content['mimeType'] = $mimeType;
        }

        return new self([$content]);
    }

    public static function blob(string $uri, string $blob, ?string $mimeType = null): self
    {
        $content = ['uri' => $uri, 'blob' => $blob];

        if ($mimeType !== null) {
            $content['mimeType'] = $mimeType;
        }

        return new self([$content]);
    }

    /**
     * @param array<int, array<string, mixed>> $contents
     */
    public static function contents(array $contents): self
    {
        return new self($contents);
    }
}
