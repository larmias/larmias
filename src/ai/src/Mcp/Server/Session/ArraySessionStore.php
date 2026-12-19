<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Session;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Ai\Mcp\Server\Contracts\McpSessionStoreInterface;
use Larmias\Ai\Mcp\Server\Protocol\ErrorCode;

use function count;
use function time;

/**
 * 进程内会话存储，适合单 worker 或开发环境。
 */
class ArraySessionStore implements McpSessionStoreInterface
{
    /**
     * @var array<string, McpSession>
     */
    protected array $sessions = [];

    protected int $lastSweep = 0;

    public function __construct(protected int $ttl = 1800, protected int $max = 10000)
    {
    }

    public function get(string $id): ?McpSession
    {
        $session = $this->sessions[$id] ?? null;

        if ($session === null) {
            return null;
        }

        if ($session->isExpired($this->ttl)) {
            unset($this->sessions[$id]);

            return null;
        }

        return $session;
    }

    public function put(McpSession $session): void
    {
        $this->sweep();

        if (! isset($this->sessions[$session->id]) && count($this->sessions) >= $this->max) {
            throw new AiException('Too many MCP sessions.', ErrorCode::SESSION_LIMIT);
        }

        $this->sessions[$session->id] = $session;
    }

    public function delete(string $id): void
    {
        unset($this->sessions[$id]);
    }

    /**
     * 常驻内存下 initialize 会不断新建会话，过期会话只在读取时淘汰会让数组无界增长.
     */
    protected function sweep(): void
    {
        $now = time();

        if ($now === $this->lastSweep || count($this->sessions) === 0) {
            return;
        }

        $this->lastSweep = $now;

        foreach ($this->sessions as $id => $session) {
            if ($session->isExpired($this->ttl)) {
                unset($this->sessions[$id]);
            }
        }
    }
}
