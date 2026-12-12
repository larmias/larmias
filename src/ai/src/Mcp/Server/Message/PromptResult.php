<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Message;

/**
 * MCP 提示词结果。
 */
class PromptResult
{
    /**
     * @param array<int, array<string, mixed>> $messages
     */
    public function __construct(
        public readonly array $messages,
        public readonly string $description = '',
    ) {
    }

    public static function user(string $text, string $description = ''): self
    {
        return new self([[
            'role' => 'user',
            'content' => ['type' => 'text', 'text' => $text],
        ]], $description);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $result = [];

        if ($this->description !== '') {
            $result['description'] = $this->description;
        }

        $result['messages'] = $this->messages;

        return $result;
    }
}
