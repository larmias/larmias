<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer\Stub;

use Larmias\Contracts\ConfigInterface;

use function array_merge;
use function is_array;

class FakeConfig implements ConfigInterface
{
    public function __construct(protected array $config = [])
    {
    }

    public function load(string $file, ?string $key = null): array
    {
        return [];
    }

    public function has(string $key): bool
    {
        return $this->get($key) !== null;
    }

    public function set(array|string $key, mixed $value = null): array
    {
        if (is_array($key)) {
            $this->config = array_merge($this->config, $key);
        } else {
            $this->config[$key] = $value;
        }
        return $this->config;
    }

    public function get(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->config;
        }
        return $this->config[$key] ?? $default;
    }

    public function push(string $key, mixed $value): array
    {
        $this->config[$key][] = $value;
        return $this->config;
    }

    public function all(): array
    {
        return $this->config;
    }
}
