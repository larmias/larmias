<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Protocol;

/**
 * 协作式取消标记：工具 handler 主动检查。
 */
class CancellationToken
{
    protected bool $cancelled = false;

    public function cancel(): void
    {
        $this->cancelled = true;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled;
    }
}
