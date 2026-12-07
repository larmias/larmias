<?php

declare(strict_types=1);

namespace Larmias\Cache\Driver;

use Larmias\Cache\Contracts\CacheDriverInterface;
use Larmias\Cache\Exception\CacheException;
use Larmias\Cache\Exception\InvalidCacheKeyException;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\PackerInterface;
use DateTimeInterface;
use DateInterval;
use Larmias\Support\Traits\InteractsWithTime;
use function array_merge;
use function Larmias\Collection\data_get;
use function Larmias\Support\value;

abstract class Driver implements CacheDriverInterface
{
    use InteractsWithTime;

    /**
     * @var array
     */
    protected array $config = [
        'prefix' => '',
        'tag_prefix' => 'tag:',
    ];

    /**
     * @var PackerInterface
     */
    protected PackerInterface $packer;

    protected mixed $handler = null;

    /**
     * @param ContainerInterface $container
     * @param array $config
     */
    public function __construct(protected ContainerInterface $container, array $config = [])
    {
        $this->config = array_merge($this->config, $config);
        /** @var PackerInterface $packer */
        $packer = $this->container->make($this->config['packer']);
        $this->packer = $packer;

        if (method_exists($this, 'initialize')) {
            $this->container->invoke([$this, 'initialize']);
        }
    }

    /**
     * @param array $keys
     * @param mixed $default
     * @return iterable
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function getMultiple($keys, $default = null): iterable
    {
        $keys = $this->validateKeys($keys);

        $result = [];
        foreach ($keys as $key) {
            $result[$key] = $this->get($key, $default);
        }
        return $result;
    }

    /**
     * @param array $values
     * @param int|DateTimeInterface|DateInterval $ttl
     * @return bool
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function setMultiple($values, $ttl = null): bool
    {
        $values = $this->validateValues($values);

        foreach ($values as $key => $val) {
            $this->set($key, $val, $ttl);
        }

        return true;
    }

    /**
     * @param array $keys
     * @return bool
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function deleteMultiple($keys): bool
    {
        $keys = $this->validateKeys($keys);

        foreach ($keys as $key) {
            $this->delete($key);
        }

        return true;
    }

    /**
     * 集合添加
     * @param string $key
     * @param mixed $value
     * @return int
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function sAdd(string $key, mixed $value): int
    {
        $key = $this->getTagKey($key);

        $items = $this->get($key, []);

        if (!is_array($items)) {
            throw new CacheException('Only array cache can be pushed.');
        }

        $items[] = $value;

        $items = array_unique($items);

        $this->set($key, $items);

        return count($items);
    }

    /**
     * 删除集合
     * @param string $key
     * @return bool
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function sDel(string $key): bool
    {
        return $this->delete($this->getTagKey($key));
    }

    /**
     * 获取集合成员列表
     * @param string $key
     * @return array
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function sMembers(string $key): array
    {
        return (array)$this->get($this->getTagKey($key), []);
    }

    /**
     * 不存在写缓存
     * @param string $key
     * @param mixed $value
     * @param mixed $ttl
     * @return mixed
     * @throws \Psr\SimpleCache\InvalidArgumentException
     */
    public function remember(string $key, mixed $value, mixed $ttl = null): mixed
    {
        if (($result = $this->get($key)) !== null) {
            return $result;
        }

        $value = value($value);

        $this->set($key, $value, $ttl);

        return $value;
    }

    /**
     * @return mixed
     */
    public function getHandler(): mixed
    {
        return $this->handler;
    }

    /**
     * @param string $key
     * @return string
     */
    public function getCacheKey(string $key): string
    {
        $this->validateKey($key);
        return $this->config['prefix'] . $key;
    }

    /**
     * @param string $key
     * @return string
     */
    public function getTagKey(string $key): string
    {
        $this->validateKey($key);
        return $this->config['tag_prefix'] . $key;
    }

    /**
     * @param string $key
     * @param mixed|null $default
     * @return mixed
     */
    public function getConfig(string $key, mixed $default = null): mixed
    {
        return data_get($this->config, $key, $default);
    }

    /**
     * @throws InvalidCacheKeyException
     */
    protected function validateKey(mixed $key): string
    {
        if (!is_string($key) || $key === '' || preg_match('/[{}()\/\\\\]/', $key)) {
            throw new InvalidCacheKeyException('Cache key must be a non-empty string and must not contain reserved characters: {}()/\\');
        }

        return $key;
    }

    /**
     * @throws InvalidCacheKeyException
     */
    protected function validateKeys(mixed $keys): array
    {
        if (!is_iterable($keys)) {
            throw new InvalidCacheKeyException('Cache keys must be iterable.');
        }

        $validated = [];
        foreach ($keys as $key) {
            $validated[] = $this->validateKey($key);
        }

        return $validated;
    }

    /**
     * @throws InvalidCacheKeyException
     */
    protected function validateValues(mixed $values): array
    {
        if (!is_iterable($values)) {
            throw new InvalidCacheKeyException('Cache values must be iterable.');
        }

        $validated = [];
        foreach ($values as $key => $value) {
            $validated[$this->validateKey($key)] = $value;
        }

        return $validated;
    }

    protected function ttlExpired(int $ttl): bool
    {
        return $ttl < 0;
    }
}
