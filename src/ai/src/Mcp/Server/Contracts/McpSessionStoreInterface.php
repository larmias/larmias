<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Contracts;

use Larmias\Ai\Mcp\Server\Session\McpSession;

/**
 * MCP 会话存储。
 */
interface McpSessionStoreInterface
{
    public function get(string $id): ?McpSession;

    public function put(McpSession $session): void;

    public function delete(string $id): void;
}
