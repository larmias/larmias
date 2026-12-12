<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Memory;

use Larmias\Database\Contracts\DbManagerInterface;
use Larmias\Database\Query\Query;

use function is_array;

/**
 * 基于消息表派生的会话索引：不额外写入，直接按 thread_id 聚合.
 */
class DatabaseThreadIndex implements ThreadIndexInterface
{
    protected string $table;

    protected ?string $connection;

    protected string $agent;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(protected DbManagerInterface $db, array $config = [])
    {
        $this->table = (string) ($config['table'] ?? DatabaseMessageStore::DEFAULT_TABLE);
        $this->connection = isset($config['connection']) ? (string) $config['connection'] : null;
        $this->agent = (string) ($config['agent'] ?? '');
    }

    public function touch(string $threadId, string $title = ''): void
    {
        // 索引由消息表实时聚合，新增消息时无需额外写入
    }

    public function forget(string $threadId): void
    {
        // 消息清空后聚合结果自然消失
    }

    public function all(?int $limit = null): array
    {
        $query = $this->query()
            ->field('thread_id')
            ->fieldRaw('MAX(created_at) AS updated_at');

        if ($limit !== null) {
            $query->limit($limit);
        }

        $rows = $query->groupBy('thread_id')->orderBy('updated_at', 'desc')->get();
        $threads = [];

        foreach ($rows->all() as $row) {
            if (! is_array($row) || ! isset($row['thread_id'])) {
                continue;
            }

            $threads[] = [
                'id' => (string) $row['thread_id'],
                'title' => '',
                'updated_at' => (int) ($row['updated_at'] ?? 0),
            ];
        }

        return $threads;
    }

    protected function query(): Query
    {
        /** @var Query $query */
        $query = $this->db->newQuery($this->db->connection($this->connection));

        return $query->table($this->table)->where('agent', $this->agent);
    }
}
