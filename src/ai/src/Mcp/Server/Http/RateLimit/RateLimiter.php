<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Http\RateLimit;

use Larmias\Cache\Cache;
use Larmias\Contracts\Cache\AtomicStringStoreInterface;
use Larmias\Contracts\CacheInterface;

use function intdiv;
use function max;
use function time;

/**
 * 固定窗口限流；有缓存时跨 worker 共享计数，否则退化为进程内计数。
 */
class RateLimiter
{
    /**
     * @var array<string, array{window: int, count: int}>
     */
    protected array $windows = [];

    public function __construct(
        protected ?CacheInterface $cache = null,
        protected string $prefix = 'mcp:rate:',
    ) {
    }

    public function attempt(string $key, int $max, int $window): bool
    {
        if ($max <= 0) {
            return true;
        }

        $window = max(1, $window);
        $index = intdiv(time(), $window);

        if ($this->cache !== null) {
            $bucket = $this->prefix . $key . ':' . $index;
            $store = $this->cache instanceof Cache ? $this->cache->driver() : $this->cache;
            if ($store instanceof AtomicStringStoreInterface) {
                do {
                    $current = $store->readAtomic($bucket);
                    $count = $current === null ? 1 : (int) $current + 1;
                } while (! $store->compareAndSwap($bucket, $current, (string) $count, $window));

                return $count <= $max;
            }

            // 自定义缓存没有 CAS 时退回进程内计数，避免继续使用不安全的覆盖写入。
        }

        $state = $this->windows[$key] ?? null;

        if ($state === null || $state['window'] !== $index) {
            $this->prune($index);
            $this->windows[$key] = ['window' => $index, 'count' => 1];

            return true;
        }

        ++$state['count'];
        $this->windows[$key] = $state;

        return $state['count'] <= $max;
    }

    /**
     * 进程内计数按客户端地址累积，过期的窗口要清掉，否则常驻进程里会无界增长.
     */
    protected function prune(int $index): void
    {
        foreach ($this->windows as $key => $state) {
            if ($state['window'] !== $index) {
                unset($this->windows[$key]);
            }
        }
    }
}
