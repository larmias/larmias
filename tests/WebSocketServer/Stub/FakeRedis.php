<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer\Stub;

use Larmias\Contracts\Redis\ConnectionInterface;

use function array_filter;
use function array_keys;
use function array_values;

class FakeRedis implements ConnectionInterface
{
    /** @var array<string, array<string, bool>> */
    public array $sets = [];

    /** @var array<int, array{command: string, args: array}> */
    public array $commands = [];

    /** @var array<int, array{command: string, args: array}> */
    protected array $queue = [];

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

    public function multi(): mixed
    {
        $this->queue = [];
        return $this;
    }

    public function exec(): array
    {
        $results = [];
        foreach ($this->queue as $item) {
            $this->commands[] = $item;
            $results[] = $this->run($item['command'], $item['args']);
        }
        $this->queue = [];
        return $results;
    }

    public function sAdd(string $key, string $member): int
    {
        $this->queue[] = ['command' => 'sAdd', 'args' => [$key, $member]];
        return 1;
    }

    public function sRem(string $key, string $member): int
    {
        $this->queue[] = ['command' => 'sRem', 'args' => [$key, $member]];
        return 1;
    }

    public function sMembers(string $key): array
    {
        $this->commands[] = ['command' => 'sMembers', 'args' => [$key]];
        return array_keys($this->sets[$key] ?? []);
    }

    /**
     * @return array<int, array{command: string, args: array}>
     */
    public function commandsFor(string $command): array
    {
        return array_values(array_filter($this->commands, static fn (array $item): bool => $item['command'] === $command));
    }

    protected function run(string $command, array $args): int
    {
        [$key, $member] = $args;
        if ($command === 'sAdd') {
            $this->sets[$key][$member] = true;
            return 1;
        }
        if ($command === 'sRem') {
            if (isset($this->sets[$key][$member])) {
                unset($this->sets[$key][$member]);
                return 1;
            }
            return 0;
        }
        return 0;
    }
}
