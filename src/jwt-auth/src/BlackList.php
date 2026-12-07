<?php

declare(strict_types=1);

namespace Larmias\JWTAuth;

use DateInterval;
use DateTimeImmutable;
use Larmias\JWTAuth\Contracts\BlacklistInterface;
use Lcobucci\JWT\UnencryptedToken;
use Psr\SimpleCache\CacheInterface;
use Psr\SimpleCache\InvalidArgumentException;

class BlackList implements BlacklistInterface
{
    /**
     * @param CacheInterface $cache
     * @return void
     */
    public function __construct(protected CacheInterface $cache)
    {
    }

    /**
     * 添加token到黑名单
     * @param UnencryptedToken $token
     * @param array $config
     * @return bool
     * @throws InvalidArgumentException
     */
    public function add(UnencryptedToken $token, array $config = []): bool
    {
        $cacheKey = $this->getCacheKey($token, $config);
        return $this->cache->set($cacheKey, 1, $this->getTtl($token, $config));
    }

    /**
     * 判断token是否在黑名单中
     * @param UnencryptedToken $token
     * @param array $config
     * @return bool
     * @throws InvalidArgumentException
     */
    public function has(UnencryptedToken $token, array $config = []): bool
    {
        $cacheKey = $this->getCacheKey($token, $config);
        return $this->cache->has($cacheKey);
    }

    /**
     * 将token移出黑名单
     * @param UnencryptedToken $token
     * @param array $config
     * @return bool
     * @throws InvalidArgumentException
     */
    public function remove(UnencryptedToken $token, array $config = []): bool
    {
        $cacheKey = $this->getCacheKey($token, $config);
        return $this->cache->delete($cacheKey);
    }

    /**
     * 获取缓存key
     * @param UnencryptedToken $token
     * @param array $config
     * @return string
     */
    protected function getCacheKey(UnencryptedToken $token, array $config = []): string
    {
        $prefix = $config['blacklist_prefix'] ?? 'larmias_jwt';
        return $prefix . '_' . hash('sha256', $token->toString());
    }

    protected function getTtl(UnencryptedToken $token, array $config = []): int|DateInterval|null
    {
        $ttl = max(0, (int)($config['blacklist_ttl'] ?? 0));
        if (!$token->claims()->has('exp')) {
            return $ttl > 0 ? $ttl : null;
        }

        /** @var DateTimeImmutable $expiresAt */
        $expiresAt = $token->claims()->get('exp');
        $remaining = $expiresAt->getTimestamp() - time();
        if ($remaining <= 0) {
            return 1;
        }

        return max($ttl, $remaining);
    }
}
