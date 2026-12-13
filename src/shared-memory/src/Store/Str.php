<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Store;

use Larmias\SharedMemory\Contracts\StrInterface;
use Larmias\SharedMemory\Exceptions\ServerException;
use function array_key_exists;
use function count;
use function max;
use function sprintf;
use function time;

class Str implements StrInterface
{
    /**
     * 最大键数量，避免客户端随意写入导致内存无限增长
     * @var int
     */
    public const MAX_KEYS = 100000;

    /**
     * @var array
     */
    protected array $data = [];

    /**
     * 绝对过期时间（秒级时间戳）
     * @var array<string, int>
     */
    protected array $expire = [];

    /**
     * @param string $key
     * @return mixed
     */
    public function get(string $key): mixed
    {
        if (!$this->exists($key)) {
            return null;
        }

        return $this->data[$key];
    }

    /**
     * @param string $key
     * @param string $value
     * @return bool
     */
    public function set(string $key, string $value): bool
    {
        $this->prepareWrite($key);
        $this->data[$key] = $value;
        unset($this->expire[$key]);
        return true;
    }

    /**
     * @param string $key
     * @param string $value
     * @param int $ttl
     * @return bool
     */
    public function setex(string $key, string $value, int $ttl): bool
    {
        if ($ttl <= 0) {
            $this->del($key);
            return true;
        }

        $this->prepareWrite($key);
        $this->data[$key] = $value;
        $this->expire[$key] = time() + $ttl;
        return true;
    }

    /**
     * @param string $key
     * @param int $ttl
     * @return bool
     */
    public function expire(string $key, int $ttl): bool
    {
        if (!$this->exists($key)) {
            return false;
        }

        if ($ttl <= 0) {
            $this->del($key);
            return true;
        }

        $this->expire[$key] = time() + $ttl;
        return true;
    }

    /**
     * @param string $key
     * @return bool
     */
    public function del(string $key): bool
    {
        unset($this->data[$key], $this->expire[$key]);
        return true;
    }

    /**
     * @param string $key
     * @return bool
     */
    public function exists(string $key): bool
    {
        $this->checkExpired($key);

        return array_key_exists($key, $this->data);
    }

    /**
     * @param string $key
     * @param int $step
     * @return string
     */
    public function incr(string $key, int $step): string
    {
        $this->prepareWrite($key);
        $value = (int)($this->data[$key] ?? 0) + $step;
        $this->data[$key] = (string)$value;
        return (string)$value;
    }

    /**
     * @param string $key
     * @param int $step
     * @return string
     */
    public function decr(string $key, int $step): string
    {
        return $this->incr($key, -$step);
    }

    /**
     * 返回剩余生存时间：-2 键不存在，-1 未设置过期时间，其余为剩余秒数
     * @param string $key
     * @return int
     */
    public function ttl(string $key): int
    {
        if (!$this->exists($key)) {
            return -2;
        }

        if (!isset($this->expire[$key])) {
            return -1;
        }

        return max(0, $this->expire[$key] - time());
    }

    /**
     * @return bool
     */
    public function clear(): bool
    {
        $this->data = [];
        $this->expire = [];
        return true;
    }

    /**
     * @return int
     */
    public function count(): int
    {
        $this->purgeExpired();

        return count($this->data);
    }

    /**
     * @param string $key
     * @return void
     */
    private function checkExpired(string $key): void
    {
        if (isset($this->expire[$key]) && $this->expire[$key] <= time()) {
            unset($this->data[$key], $this->expire[$key]);
        }
    }

    /**
     * @param string $key
     * @return void
     */
    private function prepareWrite(string $key): void
    {
        $this->exists($key);
        if (!array_key_exists($key, $this->data) && count($this->data) >= self::MAX_KEYS) {
            $this->purgeExpired();
            if (count($this->data) >= self::MAX_KEYS) {
                throw new ServerException(sprintf('Str store is full, max keys: %d', self::MAX_KEYS));
            }
        }
    }

    /**
     * @return void
     */
    public function purgeExpired(): void
    {
        $now = time();
        foreach ($this->expire as $key => $expireAt) {
            if ($expireAt <= $now) {
                unset($this->data[$key], $this->expire[$key]);
            }
        }
    }
}
