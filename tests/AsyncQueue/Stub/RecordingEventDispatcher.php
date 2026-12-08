<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Stub;

use Psr\EventDispatcher\EventDispatcherInterface;

class RecordingEventDispatcher implements EventDispatcherInterface
{
    /**
     * @var object[]
     */
    public array $events = [];

    public function dispatch(object $event): object
    {
        $this->events[] = $event;
        return $event;
    }

    public function has(string $class): bool
    {
        foreach ($this->events as $event) {
            if ($event instanceof $class) {
                return true;
            }
        }
        return false;
    }
}
