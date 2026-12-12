<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp\Server\Fixtures;

use Larmias\Ai\Mcp\Server\Annotation\McpTool;
use Larmias\Ai\Mcp\Server\Contracts\McpToolHandlerInterface;

#[McpTool(name: 'annotated', description: 'Annotated test tool.')]
class AnnotatedTool implements McpToolHandlerInterface
{
    public function name(): string
    {
        return 'annotated_internal';
    }

    public function description(): string
    {
        return 'Internal name should be overridden by the annotation.';
    }

    public function schema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    public function handle(array $arguments): mixed
    {
        return 'annotated';
    }
}
