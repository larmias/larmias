<?php

declare(strict_types=1);

namespace Larmias\Cache;

use Larmias\Cache\Contracts\CacheSetInterface;
use Larmias\Contracts\CacheInterface;
use Larmias\Contracts\Cache\CacheTagHandlerInterface;
use Psr\SimpleCache\InvalidArgumentException;

class CacheTagHandler implements CacheTagHandlerInterface
{
    public function __construct(
        protected array             $tags,
        protected CacheInterface    $cache,
        protected CacheSetInterface $cacheSet,
    )
    {
    }

    /**
     * @throws InvalidArgumentException
     */
    public function set(string $key, mixed $value, mixed $ttl = null): bool
    {
        $result = $this->cache->set($key, $value, $ttl);
        if ($result) {
            $this->append($key);
        }
        return $result;
    }

    public function remember(string $key, mixed $value, mixed $ttl = null): mixed
    {
        $result = $this->cache->remember($key, $value, $ttl);

        $this->append($key);

        return $result;
    }

    public function items(array|string $tag): array
    {
        $result = [];
        $tags = (array)$tag;
        foreach ($tags as $tag) {
            $result[$tag] = $this->cacheSet->sMembers($tag);
        }

        if (count($result) == 1) {
            $result = $result[reset($tags)];
        }

        return $result;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function clear(): bool
    {
        foreach ($this->tags as $tag) {
            $keys = $this->cacheSet->sMembers($tag);
            $this->cache->deleteMultiple($keys);
            $this->cacheSet->sDel($tag);
        }

        return true;
    }

    protected function append(string $key): void
    {
        foreach ($this->tags as $tag) {
            $this->cacheSet->sAdd($tag, $key);
        }
    }
}