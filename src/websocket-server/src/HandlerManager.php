<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer;

use Larmias\Contracts\ContainerInterface;
use Larmias\WebSocketServer\Contracts\HandlerInterface;

class HandlerManager
{
    /**
     * @var HandlerInterface[]
     */
    protected array $handlers = [];

    public function __construct(protected ContainerInterface $container)
    {
    }

    /**
     * @param int $id
     * @return HandlerInterface|null
     */
    public function get(int $id): ?HandlerInterface
    {
        return $this->handlers[$id] ?? null;
    }

    /**
     * @param int $id
     * @return HandlerInterface
     */
    public function set(int $id): HandlerInterface
    {
        if (!isset($this->handlers[$id])) {
            $this->handlers[$id] = $this->container->make(HandlerInterface::class, ['id' => $id], true);
        }

        return $this->handlers[$id];
    }

    public function delete(int $id): void
    {
        unset($this->handlers[$id]);
    }

    public function close(): void
    {
        foreach ($this->handlers as $handler) {
            $handler->close();
        }
    }
}