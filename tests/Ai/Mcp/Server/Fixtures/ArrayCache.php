<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Mcp\Server\Fixtures;

use DateInterval;
use Larmias\Contracts\CacheInterface;

use function is_int;
use function time;

class ArrayCache implements CacheInterface
{
    /**
     * @var array<string, array{value: mixed, expires: null|int}>
     */
    protected array $items = [];

    /**
     * @param string $key
     * @param mixed $default
     */
    public function get($key, $default = null): mixed
    {
        $item = $this->items[$key] ?? null;

        if ($item === null) {
            return $default;
        }

        if ($item['expires'] !== null && $item['expires'] < time()) {
            unset($this->items[$key]);

            return $default;
        }

        return $item['value'];
    }

    /**
     * @param string $key
     * @param mixed $value
     * @param null|DateInterval|int $ttl
     */
    public function set($key, $value, $ttl = null): bool
    {
        $this->items[$key] = [
            'value' => $value,
            'expires' => $ttl === null ? null : time() + (is_int($ttl) ? $ttl : (int) $ttl->format('%s')),
        ];

        return true;
    }

    /**
     * @param string $key
     */
    public function delete($key): bool
    {
        unset($this->items[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->items = [];

        return true;
    }

    /**
     * @param iterable<int|string> $keys
     * @param mixed $default
     * @return array<int|string, mixed>
     */
    public function getMultiple($keys, $default = null): iterable
    {
        $values = [];

        foreach ($keys as $key) {
            $values[$key] = $this->get((string) $key, $default);
        }

        return $values;
    }

    /**
     * @param iterable<int|string, mixed> $values
     * @param null|DateInterval|int $ttl
     */
    public function setMultiple($values, $ttl = null): bool
    {
        foreach ($values as $key => $value) {
            $this->set((string) $key, $value, $ttl);
        }

        return true;
    }

    /**
     * @param iterable<int|string> $keys
     */
    public function deleteMultiple($keys): bool
    {
        foreach ($keys as $key) {
            $this->delete((string) $key);
        }

        return true;
    }

    /**
     * @param string $key
     */
    public function has($key): bool
    {
        return $this->get($key) !== null;
    }

    public function increment(string $key, int $step = 1): ?int
    {
        $value = (int) $this->get($key, 0) + $step;
        $this->set($key, $value);

        return $value;
    }

    public function decrement(string $key, int $step = 1): ?int
    {
        return $this->increment($key, -$step);
    }

    public function remember(string $key, mixed $value, mixed $ttl = null): mixed
    {
        $current = $this->get($key);

        if ($current !== null) {
            return $current;
        }

        $this->set($key, $value, $ttl instanceof DateInterval || is_int($ttl) || $ttl === null ? $ttl : null);

        return $value;
    }
}
