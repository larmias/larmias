<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Dispatcher\DispatcherFactoryInterface;
use Larmias\Contracts\Dispatcher\RuleInterface;
use Larmias\WebSocketServer\Contracts\EventInterface;

class Event implements EventInterface
{
    /**
     * @var callable[]
     */
    public array $events = [];

    public function __construct(protected ContainerInterface $container, protected DispatcherFactoryInterface $dispatcherFactory)
    {
    }

    /**
     * 监听事件
     * @param string $name
     * @param mixed $handler
     * @param string $nsp
     * @return EventInterface
     */
    public function on(string $name, mixed $handler, string $nsp = '/'): EventInterface
    {
        $this->events[$nsp][$name] = $handler;
        return $this;
    }

    /**
     * 是否监听事件
     * @param string $name
     * @param string $nsp
     * @return boolean
     */
    public function hasListen(string $name, string $nsp = '/'): bool
    {
        return isset($this->events[$nsp][$name]);
    }

    /**
     * 获取全部命名空间
     * @return array
     */
    public function namespaces(): array
    {
        return array_keys($this->events);
    }

    /**
     * 事件触发
     * @param string $name
     * @param string $nsp
     * @param mixed ...$args
     * @return mixed
     */
    public function trigger(string $name, string $nsp = '/', ...$args): mixed
    {
        if (!$this->hasListen($name, $nsp)) {
            return false;
        }

        return $this->dispatcherFactory->make(new class($this->events[$nsp][$name]) implements RuleInterface {
            public function __construct(protected mixed $handler)
            {

            }

            public function getHandler(): mixed
            {
                return $this->handler;
            }

            public function getOption(?string $name = null): array
            {
                return [];
            }
        })->dispatch($args);
    }
}