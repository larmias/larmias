<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Stub;

use Larmias\Contracts\Redis\ConnectionInterface;

/**
 * 可编排返回值的 Redis Stream 假连接，用于断言驱动调用的命令与参数。
 */
class FakeStreamRedis implements ConnectionInterface
{
    /**
     * @var array<int, array{method: string, args: array}>
     */
    public array $calls = [];

    /**
     * @var array<string, array<int, mixed>>
     */
    public array $responses = [];

    public ?string $lastError = null;

    public function connect(): bool
    {
        return true;
    }

    public function reconnect(): bool
    {
        return true;
    }

    public function close(): bool
    {
        return true;
    }

    public function getRaw(): mixed
    {
        return $this;
    }

    public function getDatabase(): int
    {
        return 0;
    }

    public function setDatabase(int $db): void
    {
    }

    /**
     * 为某个命令预设返回值（按调用顺序消费）。
     *
     * @param string $method
     * @param mixed ...$responses
     * @return static
     */
    public function willReturn(string $method, mixed ...$responses): static
    {
        $this->responses[$method] = array_merge($this->responses[$method] ?? [], $responses);
        return $this;
    }

    public function calls(string $method): array
    {
        return array_values(array_filter($this->calls, static fn (array $call): bool => $call['method'] === $method));
    }

    public function __call(string $name, array $arguments): mixed
    {
        $this->calls[] = ['method' => $name, 'args' => $arguments];

        if (!empty($this->responses[$name])) {
            $response = array_shift($this->responses[$name]);
            return is_callable($response) ? $response(...$arguments) : $response;
        }

        return match ($name) {
            'xGroup' => true,
            'eval' => $arguments[2] === 2 ? ['idle'] : '1-0',
            'xAdd' => '1-0',
            'xAck', 'xDel', 'del' => 1,
            'getLastError' => null,
            default => null,
        };
    }
}
