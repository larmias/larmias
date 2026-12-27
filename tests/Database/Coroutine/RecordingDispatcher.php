<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Coroutine;

use Larmias\Database\Events\QueryExecuted;
use Psr\EventDispatcher\EventDispatcherInterface;
use Swoole\Coroutine;

use function array_filter;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function in_array;
use function property_exists;
use function spl_object_id;
use function strrchr;
use function substr;

/**
 * 只记录不转发的事件分发器：记下每条语句由哪个协程、在哪个连接对象上执行.
 */
class RecordingDispatcher implements EventDispatcherInterface
{
    /**
     * @var array<int, array{cid: int, event: string, sql: ?string, connection: int}>
     */
    public array $records = [];

    public function dispatch(object $event): object
    {
        $this->records[] = [
            'cid' => Coroutine::getCid(),
            'event' => $event::class,
            'sql' => $event instanceof QueryExecuted ? $event->sql : null,
            'connection' => property_exists($event, 'connection') ? spl_object_id($event->connection) : 0,
        ];
        return $event;
    }

    public function reset(): void
    {
        $this->records = [];
    }

    /**
     * 指定协程执行过的 SQL.
     * @return array<int, string>
     */
    public function sqlOf(int $cid): array
    {
        return array_values(array_map(static fn (array $record): string => (string) $record['sql'], array_filter(
            $this->records,
            static fn (array $record): bool => $record['cid'] === $cid && $record['sql'] !== null
        )));
    }

    /**
     * 指定协程的语句落在哪些连接对象上（去重）.
     * @return array<int, int>
     */
    public function connectionsOf(int $cid): array
    {
        $connections = [];
        foreach ($this->records as $record) {
            if ($record['cid'] === $cid && $record['sql'] !== null) {
                $connections[] = $record['connection'];
            }
        }
        return array_values(array_unique($connections));
    }

    /**
     * 指定协程最近一条语句所在的连接对象.
     */
    public function lastConnectionOf(int $cid): int
    {
        for ($i = count($this->records) - 1; $i >= 0; --$i) {
            $record = $this->records[$i];
            if ($record['cid'] === $cid && $record['sql'] !== null) {
                return $record['connection'];
            }
        }
        return 0;
    }

    /**
     * 指定协程触发过的数据库事件次数（事务开始/提交/回滚）.
     * @return array<string, int>
     */
    public function eventCountsOf(int $cid): array
    {
        $counts = [];
        foreach ($this->records as $record) {
            if ($record['cid'] !== $cid) {
                continue;
            }
            $name = substr((string) strrchr($record['event'], '\\'), 1);
            if (in_array($name, ['QueryExecuted', 'StatementPrepared'], true)) {
                continue;
            }
            $counts[$name] = ($counts[$name] ?? 0) + 1;
        }
        return $counts;
    }
}
