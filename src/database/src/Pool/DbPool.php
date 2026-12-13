<?php

declare(strict_types=1);

namespace Larmias\Database\Pool;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Pool\ConnectionInterface;
use Larmias\Database\Connections\Connection;
use Larmias\Database\Connections\MysqlConnection;
use Larmias\Database\Connections\PgsqlConnection;
use Larmias\Database\Connections\SqliteConnection;
use Larmias\Database\Contracts\SequenceInterface;
use Larmias\Pool\Pool;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Throwable;
use function class_exists;
use function is_a;
use function str_contains;

class DbPool extends Pool
{
    /**
     * @var EventDispatcherInterface|null
     */
    protected ?EventDispatcherInterface $eventDispatcher = null;

    /**
     * @param ContainerInterface $container
     * @param array $options
     * @param array $config
     * @throws Throwable
     */
    public function __construct(ContainerInterface $container, array $options = [], protected array $config = [])
    {
        parent::__construct($container, $options);
    }

    /**
     * @param EventDispatcherInterface $eventDispatcher
     * @return void
     */
    public function setEventDispatcher(EventDispatcherInterface $eventDispatcher): void
    {
        $this->eventDispatcher = $eventDispatcher;
    }

    /**
     * @return ConnectionInterface
     */
    public function createConnection(): ConnectionInterface
    {
        $type = $this->config['type'] ?? 'mysql';

        $class = str_contains($type, '\\') ? $type : $this->connectionClass($type);

        if (!$class || !class_exists($class)) {
            throw new RuntimeException('type class not exists:' . $class);
        }

        /** @var ConnectionInterface $connection */
        $connection = new $class($this->config);

        if ($this->eventDispatcher !== null && $connection instanceof Connection) {
            $connection->setEventDispatcher($this->eventDispatcher);
        }

        return $connection;
    }

    /**
     * 连接类型对应的连接类，别名与 DbManager 的查询构造器保持一致
     * @param string $type
     * @return string
     */
    protected function connectionClass(string $type): string
    {
        return match ($type) {
            'mysql' => MysqlConnection::class,
            'sqlite' => SqliteConnection::class,
            'pgsql', 'postgres', 'postgresql' => PgsqlConnection::class,
            default => '',
        };
    }

    /**
     * 当前连接类型是否实现了序列同步能力（目前只有 PostgreSQL 需要）
     * @return bool
     */
    public function supportsSequence(): bool
    {
        $type = (string)($this->config['type'] ?? 'mysql');
        $class = str_contains($type, '\\') ? $type : $this->connectionClass($type);

        return $class !== '' && is_a($class, SequenceInterface::class, true);
    }
}