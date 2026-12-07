<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\SocketIO;

use Larmias\Context\ApplicationContext;
use Larmias\Contracts\ContainerInterface;
use Larmias\WebSocketServer\Contracts\EventInterface;
use Larmias\WebSocketServer\Contracts\SidProviderInterface;
use Larmias\WebSocketServer\Emitter\Emitter;

class IO
{
    use Emitter;

    public function __construct(
        ContainerInterface       $container,
        SidProviderInterface     $sidProvider,
        protected EventInterface $event,
        protected string         $nsp = '/'
    )
    {
        $this->container = $container;
        $this->sidProvider = $sidProvider;
        $this->room = SocketIOCollector::getRoom($nsp);
    }

    public static function of(string $nsp = '/'): IO
    {
        SocketIOCollector::init(ApplicationContext::getContainer());
        return ApplicationContext::getContainer()->make(static::class, ['nsp' => $nsp], true);
    }

    public function on(string $name, mixed $handler): self
    {
        $this->event->on($name, $handler, $this->nsp);
        return $this;
    }

    /**
     * 获取当前命名空间
     * @return string
     */
    public function getNamespace(): string
    {
        return $this->nsp;
    }
}