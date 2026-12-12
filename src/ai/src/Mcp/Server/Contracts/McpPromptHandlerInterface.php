<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Contracts;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Message\PromptDefinition;
use Larmias\Ai\Mcp\Server\Message\PromptResult;

/**
 * MCP 提示词处理器。
 */
interface McpPromptHandlerInterface
{
    /**
     * @return array<int, PromptDefinition>
     */
    public function prompts(): array;

    /**
     * @param array<string, mixed> $arguments
     * @throws AiException
     */
    public function get(string $name, array $arguments): PromptResult;
}
