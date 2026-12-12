<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Psr\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function array_values;

/**
 * 收集派发事件的 PSR-14 分发器，用于断言 Agent 运行事件.
 */
final class CollectingDispatcher implements EventDispatcherInterface
{
    /**
     * @var array<int, object>
     */
    public array $events = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;

        return $event;
    }

    /**
     * @return array<int, object>
     */
    public function of(string $class): array
    {
        return array_values(array_filter(
            $this->events,
            static fn (object $event): bool => $event instanceof $class
        ));
    }
}
