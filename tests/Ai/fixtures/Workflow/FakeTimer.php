<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures\Workflow;

use Larmias\Contracts\TimerInterface;

/**
 * 同步定时器替身：记录 after/tick 回调并允许手动触发。
 */
class FakeTimer implements TimerInterface
{
    /**
     * @var array<int, array{duration: int, callback: callable, args: array<int, mixed>}>
     */
    public array $timers = [];

    protected int $nextId = 1;

    public function tick(int $duration, callable $func, array $args = []): int
    {
        return $this->add($duration, $func, $args);
    }

    public function after(int $duration, callable $func, array $args = []): int
    {
        return $this->add($duration, $func, $args);
    }

    public function sleep(float $seconds): void
    {
    }

    public function del(int $timerId): bool
    {
        unset($this->timers[$timerId]);

        return true;
    }

    public function clear(): bool
    {
        $this->timers = [];

        return true;
    }

    public function fire(int $timerId): void
    {
        $timer = $this->timers[$timerId] ?? null;

        if ($timer === null) {
            return;
        }

        unset($this->timers[$timerId]);

        ($timer['callback'])(...$timer['args']);
    }

    /**
     * @param array<int, mixed> $args
     */
    protected function add(int $duration, callable $func, array $args): int
    {
        $id = $this->nextId++;

        $this->timers[$id] = [
            'duration' => $duration,
            'callback' => $func,
            'args' => $args,
        ];

        return $id;
    }
}
