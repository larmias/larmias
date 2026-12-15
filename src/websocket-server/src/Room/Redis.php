<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\Room;

use InvalidArgumentException;
use Larmias\Contracts\Redis\ConnectionInterface;
use Larmias\Contracts\Redis\RedisFactoryInterface;
use Larmias\WebSocketServer\Contracts\RoomInterface;

use function array_map;
use function in_array;
use function is_string;

class Redis implements RoomInterface
{
    protected ConnectionInterface $redis;

    protected string $nsp;

    /**
     * @var string[]
     */
    protected array $config = [
        'prefix' => 'larmias_ws',
        'rooms_key' => 'rooms',
        'descriptors_key' => 'fds',
        'redis_name' => 'default',
    ];

    public function __construct(protected RedisFactoryInterface $redisFactory, string $nsp = '/')
    {
        $this->nsp = $nsp === '' ? '/' : $nsp;
        $this->redis = $this->redisFactory->get($this->config['redis_name']);
    }

    /**
     * 加入房间.
     */
    public function join(string $id, array|string $rooms): void
    {
        $rooms = is_string($rooms) ? [$rooms] : $rooms;
        $this->addValue($this->config['descriptors_key'], $id, $rooms);
        foreach ($rooms as $room) {
            $this->addValue($this->config['rooms_key'], (string) $room, $id);
        }
    }

    /**
     * 离开房间.
     */
    public function leave(string $id, array|string $rooms): void
    {
        $rooms = is_string($rooms) ? [$rooms] : $rooms;
        if (empty($rooms)) {
            $rooms = $this->getValue($this->config['descriptors_key'], $id);
        }
        if (empty($rooms)) {
            return;
        }
        $rooms = array_map(static fn ($room): string => (string) $room, $rooms);
        $this->removeValue($this->config['descriptors_key'], $id, $rooms);

        foreach ($rooms as $room) {
            $this->removeValue($this->config['rooms_key'], $room, $id);
        }
    }

    /**
     * 获取房间的所有客户端.
     */
    public function getClients(string $room): array
    {
        return $this->getValue($this->config['rooms_key'], $room);
    }

    protected function addValue(string $table, string $key, array|string $values): void
    {
        $this->checkTable($table);
        $redisKey = $this->getKey($table, $key);
        $values = is_string($values) ? [$values] : $values;
        $this->redis->multi();
        foreach ($values as $value) {
            $this->redis->sAdd($redisKey, (string) $value);
        }
        $this->redis->exec();
    }

    protected function removeValue(string $table, string $key, array|string $values): void
    {
        $this->checkTable($table);
        $redisKey = $this->getKey($table, $key);
        $values = is_string($values) ? [$values] : $values;
        $this->redis->multi();
        foreach ($values as $value) {
            $this->redis->sRem($redisKey, (string) $value);
        }
        $this->redis->exec();
    }

    protected function getValue(string $table, string $key): array
    {
        $this->checkTable($table);
        return $this->redis->sMembers($this->getKey($table, $key));
    }

    /**
     * 检查table key.
     */
    protected function checkTable(string $table): void
    {
        if (! in_array($table, [$this->config['rooms_key'], $this->config['descriptors_key']], true)) {
            throw new InvalidArgumentException("Invalid table name: `{$table}`.");
        }
    }

    /**
     * 获取redis key（命名空间隔离）.
     */
    protected function getKey(string $table, string $key): string
    {
        return "{$this->config['prefix']}:{$this->nsp}:{$table}:{$key}";
    }
}
