<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer\Stub;

use Larmias\Contracts\TimerInterface;

use function array_keys;
use function count;

class FakeTimer implements TimerInterface
{
    /** @var array<int, int> */
    public array $deleted = [];

    /** @var array<int, array{duration: int, callback: callable, interval: bool}> */
    protected array $timers = [];

    protected int $nextId = 1;

    public function tick(int $duration, callable $func, array $args = []): int
    {
        $id = $this->nextId++;
        $this->timers[$id] = ['duration' => $duration, 'callback' => fn () => $func(...$args), 'interval' => true];
        return $id;
    }

    public function after(int $duration, callable $func, array $args = []): int
    {
        $id = $this->nextId++;
        $this->timers[$id] = ['duration' => $duration, 'callback' => fn () => $func(...$args), 'interval' => false];
        return $id;
    }

    public function sleep(float $seconds): void
    {
    }

    public function del(int $timerId): bool
    {
        $this->deleted[] = $timerId;
        if (! isset($this->timers[$timerId])) {
            return false;
        }
        unset($this->timers[$timerId]);
        return true;
    }

    public function clear(): bool
    {
        $this->timers = [];
        return true;
    }

    /**
     * @return array<int, int>
     */
    public function activeIds(): array
    {
        return array_keys($this->timers);
    }

    public function activeCount(): int
    {
        return count($this->timers);
    }

    public function duration(int $timerId): ?int
    {
        return $this->timers[$timerId]['duration'] ?? null;
    }

    public function isInterval(int $timerId): bool
    {
        return $this->timers[$timerId]['interval'] ?? false;
    }

    public function fire(int $timerId): void
    {
        if (! isset($this->timers[$timerId])) {
            return;
        }
        $timer = $this->timers[$timerId];
        if (! $timer['interval']) {
            unset($this->timers[$timerId]);
        }
        ($timer['callback'])();
    }
}
