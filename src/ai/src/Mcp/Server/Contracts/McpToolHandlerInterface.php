<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Contracts;

/**
 * MCP Server 端可注册的工具。
 */
interface McpToolHandlerInterface
{
    public function name(): string;

    public function description(): string;

    /**
     * JSON Schema 描述的参数结构。
     *
     * @return array<string, mixed>
     */
    public function schema(): array;

    /**
     * @param array<string, mixed> $arguments
     */
    public function handle(array $arguments): mixed;
}
