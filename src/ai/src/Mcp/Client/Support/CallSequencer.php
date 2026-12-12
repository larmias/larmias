<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Client\Support;

use Closure;
use Larmias\Client\Runtime;
use Larmias\Contracts\Sync\LockerInterface;

/**
 * 同一 MCP 会话上的请求串行器。
 *
 * MCP 客户端是严格一问一答的：一个 worker 内多个协程同时调用同一个服务，
 * 请求帧与响应帧会互相交错，把响应错配给别的调用。
 * 这里复用框架的协程锁按服务名互斥；非协程环境（CLI、单测）没有并发，直接放行。
 */
class CallSequencer
{
    public function __construct(private readonly ?LockerInterface $locker = null)
    {
    }

    /**
     * @template T
     * @param Closure():T $callback
     * @return T
     */
    public function run(string $key, Closure $callback): mixed
    {
        // 通道锁在没有协程的环境里不能阻塞，此时也不存在并发，直接执行
        if ($this->locker === null || ! Runtime::isCo()) {
            return $callback();
        }

        if (! $this->locker->lock($key)) {
            return $callback();
        }

        try {
            return $callback();
        } finally {
            $this->locker->unlock($key);
        }
    }
}
