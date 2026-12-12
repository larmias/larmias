<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Contracts;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Message\ResourceDefinition;
use Larmias\Ai\Mcp\Server\Message\ResourceResult;
use Larmias\Ai\Mcp\Server\Message\ResourceTemplate;

/**
 * MCP 资源处理器。
 */
interface McpResourceHandlerInterface
{
    /**
     * @return array<int, ResourceDefinition>
     */
    public function resources(): array;

    /**
     * @return array<int, ResourceTemplate>
     */
    public function templates(): array;

    /**
     * @throws AiException
     */
    public function read(string $uri): ResourceResult;
}
