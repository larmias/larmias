<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp\Server\Fixtures;

use Larmias\Ai\Mcp\Server\Contracts\McpToolHandlerInterface;

class EchoTool implements McpToolHandlerInterface
{
    public function name(): string
    {
        return 'echo';
    }

    public function description(): string
    {
        return 'Echo the provided text.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'text' => ['type' => 'string', 'description' => 'Text to echo'],
            ],
            'required' => ['text'],
        ];
    }

    public function handle(array $arguments): mixed
    {
        return (string) ($arguments['text'] ?? '');
    }
}
