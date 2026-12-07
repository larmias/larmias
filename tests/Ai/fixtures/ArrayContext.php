<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Closure;
use Larmias\Contracts\ContextInterface;

/**
 * 简单的数组上下文，用于在没有引擎的环境里构造数据库连接池。
 */
class ArrayContext implements ContextInterface
{
    /**
     * @var array<string, mixed>
     */
    protected array $data = [];

    public function get(string $id, mixed $default = null, ?int $cid = null): mixed
    {
        return $this->data[$id] ?? $default;
    }

    public function set(string $id, mixed $value, ?int $cid = null): mixed
    {
        $this->data[$id] = $value;

        return $value;
    }

    public function remember(string $id, Closure $closure, ?int $cid = null): mixed
    {
        if (! isset($this->data[$id])) {
            $this->data[$id] = $closure();
        }

        return $this->data[$id];
    }

    public function has(string $id, ?int $cid = null): bool
    {
        return isset($this->data[$id]);
    }

    public function destroy(string $id, ?int $cid = null): void
    {
        unset($this->data[$id]);
    }

    public function inCoroutine(): bool
    {
        return false;
    }

    public function inFiber(): bool
    {
        return false;
    }
}
