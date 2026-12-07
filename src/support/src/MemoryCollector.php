<?php

declare(strict_types=1);

namespace Larmias\Support;

use Larmias\Context\ApplicationContext;
use Larmias\Contracts\TimerInterface;
use Throwable;

class MemoryCollector
{
    /**
     * @var array<string, int|null>
     */
    private array $keys = [];

    /**
     * @var array<string, mixed>
     */
    private array $values = [];

    private static ?MemoryCollector $instance = null;

    protected ?int $timerId = null;

    protected array $config = [
        'loop_clear_expired' => false,
    ];

    /**
     * @throws Throwable
     */
    public function __construct(array $config = [])
    {
        $this->config = array_merge($this->config, $config);
        $this->loopClearExpired($this->config['loop_clear_expired']);
    }

    /**
     * @throws Throwable
     */
    public static function instance(array $config = []): static
    {
        if (!isset(static::$instance)) {
            static::$instance = new static($config);
        }

        return static::$instance;
    }

    public function size(): int
    {
        return count($this->keys);
    }

    public function has(string $key): bool
    {
        return isset($this->keys[$key]);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $expireTime = $this->keys[$key] ?? null;
        if ($expireTime && $expireTime < time()) {
            $this->delete($key);
            return $default;
        }

        return $this->values[$key] ?? $default;
    }

    public function set(string $key, mixed $value, ?int $ttl = null): bool
    {
        $this->keys[$key] = $ttl;
        $this->values[$key] = $value;

        return true;
    }

    public function increment(string $key, int $step = 1): ?int
    {
        $value = (int)$this->get($key, 0);
        $value += $step;
        $this->values[$key] = $value;
        return $value;
    }

    public function decrement(string $key, int $step = 1): ?int
    {
        return $this->increment($key, -$step);
    }

    public function delete(string $key): bool
    {
        unset($this->keys[$key], $this->values[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->keys = [];
        $this->values = [];

        return true;
    }

    public function clearPrefix(string $prefix): bool
    {
        foreach ($this->keys as $key => $ttl) {
            if (str_starts_with($key, $prefix)) {
                $this->delete($key);
            }
        }

        return true;
    }

    /**
     * @throws Throwable
     */
    public function loopClearExpired(bool $enabled = true): void
    {
        if (!$this->isSupportLoopClearExpired()) {
            return;
        }

        if ($enabled && !$this->timerId) {
            $this->loop();
            return;
        }

        if ($this->timerId) {
            /** @var TimerInterface $timer */
            $timer = ApplicationContext::getContainer()->get(TimerInterface::class);
            $timer->del($this->timerId);
        }
    }

    public function isSupportLoopClearExpired(): bool
    {
        return ApplicationContext::hasContainer() && ApplicationContext::getContainer()->has(TimerInterface::class);
    }

    /**
     * @throws Throwable
     */
    private function loop(): void
    {
        /** @var TimerInterface $timer */
        $timer = ApplicationContext::getContainer()->get(TimerInterface::class);
        $this->timerId = $timer->tick(1000, function () {
            foreach ($this->keys as $key => $ttl) {
                if ($ttl && $ttl < time()) {
                    $this->delete($key);
                }
            }
        });
    }
}