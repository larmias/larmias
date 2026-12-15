<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer;

use Larmias\Contracts\WebSocket\ConnectionInterface;
use Larmias\WebSocketServer\Contracts\ConnectionManagerInterface;

use function count;

class ConnectionManager implements ConnectionManagerInterface
{
    /**
     * @var ConnectionInterface[]
     */
    protected array $connections = [];

    public function add(ConnectionInterface $connection): void
    {
        $this->connections[$connection->getId()] = $connection;
    }

    public function get(int $id): ?ConnectionInterface
    {
        return $this->connections[$id] ?? null;
    }

    public function exists(int $id): bool
    {
        return isset($this->connections[$id]);
    }

    /**
     * 注销连接（关闭底层连接由主动关闭路径负责）.
     */
    public function remove(int $id): void
    {
        unset($this->connections[$id]);
    }

    public function removeConnection(ConnectionInterface $connection): void
    {
        static::remove($connection->getId());
    }

    public function count(): int
    {
        return count($this->connections);
    }
}
