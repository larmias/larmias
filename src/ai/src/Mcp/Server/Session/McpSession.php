<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Session;

use function bin2hex;
use function random_bytes;
use function time;

/**
 * 一次 MCP 会话。
 */
class McpSession
{
    public function __construct(
        public readonly string $id,
        public string $protocolVersion,
        public bool $initialized = false,
        public readonly int $createdAt = 0,
    ) {
    }

    public static function create(string $protocolVersion): self
    {
        return new self(bin2hex(random_bytes(16)), $protocolVersion, false, time());
    }

    public function isExpired(int $ttl): bool
    {
        return $ttl > 0 && time() - $this->createdAt > $ttl;
    }
}
