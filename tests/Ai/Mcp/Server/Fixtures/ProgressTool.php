<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp\Server\Fixtures;

use Larmias\Ai\Mcp\Server\Contracts\ContextualToolHandlerInterface;
use Larmias\Ai\Mcp\Server\Protocol\RequestContext;

class ProgressTool implements ContextualToolHandlerInterface
{
    public function name(): string
    {
        return 'progress';
    }

    public function description(): string
    {
        return 'Reports progress and cancellation.';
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
        $context->report(0.5, 1.0, 'half');

        return $context->isCancelled() ? 'cancelled' : 'done';
    }
}
