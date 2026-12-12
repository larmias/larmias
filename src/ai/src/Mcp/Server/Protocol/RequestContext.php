<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Protocol;

/**
 * 一次 MCP 请求的上下文：进度上报、取消标记与所属会话。
 */
class RequestContext
{
    public function __construct(
        public readonly ?ProgressReporter $progress = null,
        public readonly ?CancellationToken $cancellation = null,
        public readonly ?string $sessionId = null,
    ) {
    }

    public function isCancelled(): bool
    {
        return $this->cancellation?->isCancelled() ?? false;
    }

    public function report(float $progress, ?float $total = null, ?string $message = null): void
    {
        $this->progress?->report($progress, $total, $message);
    }
}
