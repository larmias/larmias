<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp\Server\Fixtures;

use Larmias\Ai\Mcp\Server\Contracts\McpToolHandlerInterface;
use RuntimeException;

class FailingTool implements McpToolHandlerInterface
{
    public function name(): string
    {
        return 'fail';
    }

    public function description(): string
    {
        return 'Always fails.';
    }

    public function schema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    public function handle(array $arguments): mixed
    {
        throw new RuntimeException('boom');
    }
}
