<?php

declare(strict_types=1);

namespace LarmiasTest\HttpServer\Stub;

use Closure;
use Larmias\Contracts\ContextInterface;

/**
 * 单元测试用的内存上下文实现，避免依赖协程运行时。
 */
class MemoryContext implements ContextInterface
{
    /** @var array<string, mixed> */
    protected static array $data = [];

    public function get(string $id, mixed $default = null, ?int $cid = null): mixed
    {
        return static::$data[$id] ?? $default;
    }

    public function set(string $id, mixed $value, ?int $cid = null): mixed
    {
        static::$data[$id] = $value;
        return $value;
    }

    public function remember(string $id, Closure $closure, ?int $cid = null): mixed
    {
        if (!array_key_exists($id, static::$data)) {
            static::$data[$id] = $closure();
        }
        return static::$data[$id];
    }

    public function has(string $id, ?int $cid = null): bool
    {
        return array_key_exists($id, static::$data);
    }

    public function destroy(string $id, ?int $cid = null): void
    {
        unset(static::$data[$id]);
    }

    public function inCoroutine(): bool
    {
        return false;
    }

    public function inFiber(): bool
    {
        return false;
    }

    public static function reset(): void
    {
        static::$data = [];
    }
}
