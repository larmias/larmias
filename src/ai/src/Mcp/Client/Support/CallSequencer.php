<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Client\Support;

use Closure;
use Larmias\Ai\Exceptions\AiException;
use Larmias\Client\Runtime;
use Larmias\Contracts\Sync\LockerInterface;

use function sprintf;

/**
 * 同一 MCP 会话上的请求串行器。
 *
 * MCP 客户端是严格一问一答的：一个 worker 内多个协程同时调用同一个服务，
 * 请求帧与响应帧会互相交错，把响应错配给别的调用。
 * 这里复用框架的协程锁按服务名互斥；非协程环境（CLI、单测）没有并发，直接放行。
 */
class CallSequencer
{
    /**
     * 键 => 持有锁的协程 id，用于识别同一协程内的重入.
     *
     * @var array<string, int>
     */
    private array $held = [];

    public function __construct(private readonly ?LockerInterface $locker = null)
    {
    }

    /**
     * @template T
     * @param Closure():T $callback
     * @return T
     * @throws AiException
     */
    public function run(string $key, Closure $callback): mixed
    {
        // 通道锁在没有协程的环境里不能阻塞，此时也不存在并发，直接执行
        if (! Runtime::isCo()) {
            return $callback();
        }

        if ($this->locker === null) {
            throw new AiException(sprintf(
                'MCP requests need %s in a coroutine worker. Register the coroutine service provider '
                . 'so concurrent calls on the same session stay serialized.',
                LockerInterface::class
            ));
        }

        $coroutineId = Runtime::getCoroutine()?->id() ?? 0;

        // 服务端反向请求的处理器在持锁期间被调用，它再访问同一服务时不能重复加锁，否则死锁
        if ($coroutineId > 0 && ($this->held[$key] ?? 0) === $coroutineId) {
            return $callback();
        }

        if (! $this->locker->lock($key)) {
            throw new AiException('Unable to acquire the MCP request lock.');
        }

        $this->held[$key] = $coroutineId;

        try {
            return $callback();
        } finally {
            unset($this->held[$key]);
            $this->locker->unlock($key);
        }
    }
}
