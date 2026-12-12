<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp\Server\Fixtures;

use Larmias\Ai\Mcp\Server\Contracts\McpToolHandlerInterface;
use Larmias\Ai\Mcp\Server\Contracts\OutputSchemaAwareInterface;

class OutputSchemaTool implements McpToolHandlerInterface, OutputSchemaAwareInterface
{
    public function name(): string
    {
        return 'structured';
    }

    public function description(): string
    {
        return 'Returns structured data.';
    }

    public function schema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    public function outputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => ['ok' => ['type' => 'boolean']],
        ];
    }

    public function handle(array $arguments): mixed
    {
        return ['ok' => true];
    }
}
