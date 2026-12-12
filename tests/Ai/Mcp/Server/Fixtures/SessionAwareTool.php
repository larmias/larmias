<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp\Server\Fixtures;

use Larmias\Ai\Mcp\Server\Contracts\ContextualToolHandlerInterface;
use Larmias\Ai\Mcp\Server\Protocol\RequestContext;

/**
 * 把会话 id 回显成工具结果，用于验证 RequestContext 携带会话。
 */
class SessionAwareTool implements ContextualToolHandlerInterface
{
    public function name(): string
    {
        return 'whoami';
    }

    public function description(): string
    {
        return 'Echo the current MCP session id.';
    }

    public function schema(): array
    {
        return ['type' => 'object', 'properties' => []];
    }

    public function handle(array $arguments): mixed
    {
        return 'no-context';
    }

    public function handleWithContext(array $arguments, RequestContext $context): mixed
    {
        return (string) ($context->sessionId ?? 'none');
    }
}
