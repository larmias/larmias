<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Contracts;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Message\PromptDefinition;
use Larmias\Ai\Mcp\Server\Message\PromptResult;

/**
 * MCP 提示词注册表。
 */
interface McpPromptRegistryInterface
{
    public function register(PromptDefinition $definition): void;

    /**
     * 注册一个实现 McpPromptHandlerInterface 的类。
     */
    public function registerClass(string $class): void;

    /**
     * @return array<int, PromptDefinition>
     */
    public function all(): array;

    public function find(string $name): ?PromptDefinition;

    /**
     * @param array<string, mixed> $arguments
     * @throws AiException
     */
    public function get(string $name, array $arguments): PromptResult;
}
