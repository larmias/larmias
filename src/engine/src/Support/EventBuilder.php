<?php

declare(strict_types=1);

namespace Larmias\Engine\Support;

use Larmias\Contracts\Http\OnRequestInterface;
use Larmias\Contracts\Tcp\OnCloseInterface;
use Larmias\Contracts\Tcp\OnConnectInterface;
use Larmias\Contracts\Tcp\OnReceiveInterface;
use Larmias\Contracts\Udp\OnPacketInterface;
use Larmias\Contracts\WebSocket\OnMessageInterface;
use Larmias\Contracts\WebSocket\OnOpenInterface;
use Larmias\Contracts\Worker\OnWorkerHandleInterface;
use Larmias\Contracts\Worker\OnWorkerStartInterface;
use Larmias\Contracts\Worker\OnWorkerStopInterface;
use Larmias\Engine\Constants\Event;
use function Larmias\Support\class_has_implement;

class EventBuilder
{
    protected array $events = [];

    public static function make(): static
    {
        return new static();
    }

    public static function fromClass(string $class): static
    {
        $events = [
            Event::ON_WORKER_START => [
                'impl' => OnWorkerStartInterface::class,
                'method' => 'onWorkerStart',
            ],
            Event::ON_WORKER_HANDLE => [
                'impl' => OnWorkerHandleInterface::class,
                'method' => 'onWorkerHandle',
            ],
            Event::ON_WORKER_STOP => [
                'impl' => OnWorkerStopInterface::class,
                'method' => 'onWorkerStop',
            ],
            Event::ON_CONNECT => [
                'impl' => OnConnectInterface::class,
                'method' => 'onConnect',
            ],
            Event::ON_RECEIVE => [
                'impl' => OnReceiveInterface::class,
                'method' => 'onReceive',
            ],
            Event::ON_PACKET => [
                'impl' => OnPacketInterface::class,
                'method' => 'onPacket',
            ],
            Event::ON_REQUEST => [
                'impl' => OnRequestInterface::class,
                'method' => 'onRequest',
            ],
            Event::ON_OPEN => [
                'impl' => OnOpenInterface::class,
                'method' => 'onOpen',
            ],
            Event::ON_MESSAGE => [
                'impl' => OnMessageInterface::class,
                'method' => 'onMessage',
            ],
            Event::ON_CLOSE => [
                'impl' => [OnCloseInterface::class, \Larmias\Contracts\WebSocket\OnCloseInterface::class],
                'method' => 'onClose',
            ],
        ];

        $builder = static::make();
        foreach ($events as $event => $item) {
            $impls = (array)$item['impl'];
            foreach ($impls as $impl) {
                if (class_has_implement($class, $impl)) {
                    $builder->on($event, [$class, $item['method']]);
                    break;
                }
            }
        }

        return $builder;
    }

    public function on(string $name, mixed $handler): self
    {
        if (!isset($this->events[$name])) {
            $this->events[$name] = [];
        }

        $this->events[$name][] = $handler;

        return $this;
    }

    public function build(): array
    {
        return $this->events;
    }
}