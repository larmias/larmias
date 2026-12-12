<?php

declare(strict_types=1);

namespace Larmias\Ai\Mcp\Server\Http\RateLimit;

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
            $count = $this->cache->increment($bucket);

            if ($count === null || $count === 1) {
                $this->cache->set($bucket, $count ?? 1, $window);
            }

            return ($count ?? 1) <= $max;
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
