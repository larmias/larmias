<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Contracts;

use Larmias\Ai\Mcp\Server\Protocol\RequestContext;

/**
 * 需要进度或取消能力的工具 handler。
 */
interface ContextualToolHandlerInterface extends McpToolHandlerInterface
{
    /**
     * @param array<string, mixed> $arguments
     */
    public function handleWithContext(array $arguments, RequestContext $context): mixed;
}
