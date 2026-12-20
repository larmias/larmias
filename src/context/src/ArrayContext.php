<?php

declare(strict_types=1);

namespace Larmias\Context;

use Closure;
use Larmias\Contracts\ContextInterface;

use function array_key_exists;

/**
 * 轻量的进程内上下文实现，用于非协程/非引擎环境兜底。
 */
class ArrayContext implements ContextInterface
{
    /**
     * @var array<string, mixed>
     */
    protected array $data = [];

    public function get(string $id, mixed $default = null, ?int $cid = null): mixed
    {
        return array_key_exists($id, $this->data) ? $this->data[$id] : $default;
    }

    public function set(string $id, mixed $value, ?int $cid = null): mixed
    {
        return $this->data[$id] = $value;
    }

    public function remember(string $id, Closure $closure, ?int $cid = null): mixed
    {
        if (! array_key_exists($id, $this->data)) {
            $this->data[$id] = $closure();
        }

        return $this->data[$id];
    }

    public function has(string $id, ?int $cid = null): bool
    {
        return array_key_exists($id, $this->data);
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
