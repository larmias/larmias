<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Support;

use Throwable;

use function array_filter;
use function array_values;
use function is_string;

/**
 * 轻量事件派发器。
 *
 * 与 Support\Traits\HasEvents 的单回调模型不同，这里允许同一事件注册多个监听器，
 * 并把监听器抛出的异常收集后交给调用方处理，避免单个监听器中断连接循环。
 */
final class Emitter
{
    /** @var array<string, array<int, callable>> */
    private array $listeners = [];

    /**
     * @param array<int, string>|string $events
     */
    public function on(array|string $events, callable $listener): void
    {
        foreach (is_string($events) ? [$events] : $events as $event) {
            $this->listeners[$event][] = $listener;
        }
    }

    public function off(string $event, ?callable $listener = null): void
    {
        if ($listener === null) {
            unset($this->listeners[$event]);

            return;
        }

        $this->listeners[$event] = array_values(array_filter(
            $this->listeners[$event] ?? [],
            static fn (callable $item): bool => $item !== $listener
        ));
    }

    public function has(string $event): bool
    {
        return ($this->listeners[$event] ?? []) !== [];
    }

    /**
     * @return array<int, Throwable> 监听器抛出的异常
     */
    public function emit(string $event, mixed ...$args): array
    {
        $errors = [];

        foreach ($this->listeners[$event] ?? [] as $listener) {
            try {
                $listener(...$args);
            } catch (Throwable $e) {
                $errors[] = $e;
            }
        }

        return $errors;
    }
}
