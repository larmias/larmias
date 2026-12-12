<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Contracts;

use Larmias\Ai\Mcp\Server\Message\ToolDefinition;

/**
 * MCP Server 工具注册表。
 */
interface McpToolRegistryInterface
{
    public function register(ToolDefinition $definition): void;

    /**
     * 注册一个工具类：原生 handler 或 Larmias AI Tool。
     */
    public function registerClass(string $class, ?string $name = null, ?string $description = null): void;

    /**
     * @return array<int, ToolDefinition>
     */
    public function all(): array;

    public function find(string $name): ?ToolDefinition;
}
