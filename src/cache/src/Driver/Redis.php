<?php

declare(strict_types=1);

namespace Larmias\Cache\Driver;

use Larmias\Codec\Packer\PhpSerializerPacker;
use Larmias\Contracts\Redis\ConnectionInterface;
use Larmias\Contracts\Redis\RedisFactoryInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use function is_callable;
use function is_null;

/**
 * @property ConnectionInterface $handler
 */
class Redis extends Driver implements \Larmias\Contracts\Cache\AtomicStringStoreInterface
{
    /**
     * @var array
     */
    protected array $config = [
        'prefix' => '',
        'tag_prefix' => 'tag:',
        'packer' => PhpSerializerPacker::class,
        'expire' => 0,
        'handler' => null,
        'redisName' => null,
    ];

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function initialize(): void
    {
        if (is_callable($this->config['handler'])) {
            $this->handler = $this->container->invoke($this->config['handler']);
        } else {
            /** @var RedisFactoryInterface $factory */
            $factory = $this->container->get(RedisFactoryInterface::class);
            $this->handler = $factory->get($this->config['redisName'] ?? null);
        }
    }

    /**
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public function get($key, $default = null): mixed
    {
        $key = $this->validateKey($key);
        $value = $this->handler->get($this->getCacheKey($key));
        if ($value === false) {
            return $default;
        }
        return $this->packer->unpack($value);
    }

    /**
     * @param string $key
     * @param mixed $value
     * @param int|\DateTimeInterface|\DateInterval $ttl
     * @return bool
     */
    public function set($key, $value, $ttl = null): bool
    {
        $key = $this->validateKey($key);
        if (is_null($ttl)) {
            $ttl = $this->config['expire'];
        }
        $expire = $this->secondsUntil($ttl);
        if ($this->ttlExpired($expire)) {
            return $this->delete($key);
        }
        $key = $this->getCacheKey($key);
        // Redis INCRBY and DECRBY operate on decimal bytes.
        $value = is_int($value) && $this->packer::class === PhpSerializerPacker::class
            ? (string)$value
            : $this->packer->pack($value);

        if ($expire) {
            $result = $this->handler->setex($key, $expire, $value);
        } else {
            $result = $this->handler->set($key, $value);
        }

        return $result;
    }

    /**
     * @param string $key
     * @return bool
     */
    public function delete($key): bool
    {
        $key = $this->validateKey($key);
        return $this->handler->del($this->getCacheKey($key)) > 0;
    }

    /**
     * @return bool
     */
    public function clear(): bool
    {
        return $this->handler->flushDB();
    }

    /**
     * @param string $key
     * @return bool
     */
    public function has($key): bool
    {
        $key = $this->validateKey($key);
        return (bool)$this->handler->exists($this->getCacheKey($key));
    }

    /**
     * @param string $key
     * @param int $step
     * @return int|null
     */
    public function increment(string $key, int $step = 1): ?int
    {
        $key = $this->validateKey($key);
        return $this->handler->incrBy($this->getCacheKey($key), $step);
    }

    /**
     * @param string $key
     * @param int $step
     * @return int|null
     */
    public function decrement(string $key, int $step = 1): ?int
    {
        return $this->handler->decrBy($this->getCacheKey($key), $step);
    }

    /**
     * 集合添加
     * @param string $key
     * @param mixed $value
     * @return int
     */
    public function sAdd(string $key, mixed $value): int
    {
        $key = $this->validateKey($key);
        return $this->handler->sAdd($this->getCacheKey($this->getTagKey($key)), $value);
    }

    /**
     * 获取集合成员列表
     * @param string $key
     * @return array
     */
    public function sMembers(string $key): array
    {
        $key = $this->validateKey($key);
        return $this->handler->sMembers($this->getCacheKey($this->getTagKey($key)));
    }

    public function readAtomic(string $key): ?string
    {
        return $this->get($key);
    }

    public function compareAndSwap(string $key, ?string $expected, ?string $replacement, int $ttl): bool
    {
        $script = <<<'LUA'
local current = redis.call('GET', KEYS[1])
if (ARGV[1] == 'absent' and current) or (ARGV[1] == 'present' and current ~= ARGV[2]) then
    return 0
end
if ARGV[3] == 'delete' then
    redis.call('DEL', KEYS[1])
elseif tonumber(ARGV[5]) > 0 then
    redis.call('SET', KEYS[1], ARGV[4], 'EX', ARGV[5])
else
    redis.call('SET', KEYS[1], ARGV[4])
end
return 1
LUA;
        $result = $this->handler->eval($script, [
            $this->getCacheKey($this->validateKey($key)),
            $expected === null ? 'absent' : 'present',
            $expected === null ? '' : $this->packer->pack($expected),
            $replacement === null ? 'delete' : 'set',
            $replacement === null ? '' : $this->packer->pack($replacement),
            $ttl,
        ], 1);
        if ($result !== 0 && $result !== 1) {
            throw new \RuntimeException('Redis cache compare-and-swap failed.');
        }
        return $result === 1;
    }
}
