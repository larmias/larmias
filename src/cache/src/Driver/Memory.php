<?php

declare(strict_types=1);

namespace Larmias\Cache\Driver;

use Larmias\Codec\Packer\PhpSerializerPacker;
use Larmias\Support\MemoryCollector;

class Memory extends Driver implements \Larmias\Contracts\Cache\AtomicStringStoreInterface
{
    /**
     * @var array
     */
    protected array $config = [
        'prefix' => '',
        'tag_prefix' => 'tag:',
        'packer' => PhpSerializerPacker::class,
        'expire' => 0,
        'size' => 0,
    ];

    public function get($key, $default = null): mixed
    {
        $key = $this->validateKey($key);
        $key = $this->getCacheKey($key);
        $value = $this->getCollector()->get($key);
        if (is_null($value)) {
            return $default;
        }
        return is_int($value) ? $value : $this->packer->unpack($value);
    }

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
        if (!is_int($value) || $this->packer::class !== PhpSerializerPacker::class) {
            $value = $this->packer->pack($value);
        }
        return $this->getCollector()->set($key, $value, $expire > 0 ? $expire + time() : null);
    }

    public function delete($key): bool
    {
        $key = $this->validateKey($key);
        return $this->getCollector()->delete($this->getCacheKey($key));
    }

    public function clear(): bool
    {
        return $this->getCollector()->clear();
    }

    public function increment(string $key, int $step = 1): ?int
    {
        $key = $this->validateKey($key);
        return $this->getCollector()->increment($this->getCacheKey($key), $step);
    }

    public function decrement(string $key, int $step = 1): ?int
    {
        return $this->getCollector()->decrement($this->getCacheKey($key), $step);
    }

    public function has($key): bool
    {
        $key = $this->validateKey($key);
        return $this->getCollector()->has($this->getCacheKey($key));
    }

    protected function getCollector(): MemoryCollector
    {
        return MemoryCollector::instance();
    }

    public function readAtomic(string $key): ?string
    {
        return $this->get($key);
    }

    public function compareAndSwap(string $key, ?string $expected, ?string $replacement, int $ttl): bool
    {
        if ($this->readAtomic($key) !== $expected) {
            return false;
        }
        if ($replacement === null) {
            $this->delete($key);
        } elseif (!$this->set($key, $replacement, $ttl)) {
            throw new \RuntimeException('Memory cache write failed.');
        }
        return true;
    }
}
