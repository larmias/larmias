<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Memory;

use Larmias\Contracts\CollectionInterface;
use Larmias\Database\Contracts\DbManagerInterface;
use Larmias\Database\Query\Query;
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\MessageDeserializer;
use Throwable;

use function array_reverse;
use function count;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function sprintf;
use function strtolower;
use function time;

use const JSON_THROW_ON_ERROR;

/**
 * 基于数据库的会话存储，适合需要审计、按线程查询或多机部署的场景。
 *
 * 消息顺序直接使用自增主键，不再维护额外序号；唯一键保证追加幂等。
 */
class DatabaseMessageStore implements MessageStoreInterface, MessageUsageStoreInterface
{
    public const DEFAULT_TABLE = 'ai_chat_messages';

    protected string $table;

    protected ?string $connection;

    protected string $agent;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(protected DbManagerInterface $db, array $config = [])
    {
        $this->table = (string) ($config['table'] ?? self::DEFAULT_TABLE);
        $this->connection = isset($config['connection']) ? (string) $config['connection'] : null;
        $this->agent = (string) ($config['agent'] ?? '');
    }

    public function loadActive(string $threadId): array
    {
        return $this->toMessages(
            $this->query()
                ->where('thread_id', $threadId)
                ->where('archived', 0)
                ->orderBy('id')
                ->get()
        );
    }

    public function loadAll(string $threadId, ?int $limit = null, ?string $before = null): array
    {
        $query = $this->query()->where('thread_id', $threadId);

        if ($before !== null) {
            $row = $this->query()
                ->where('thread_id', $threadId)
                ->where('message_id', $before)
                ->first();

            if (! is_array($row) || ! isset($row['id'])) {
                return [];
            }

            $query->where('id', '<', $row['id']);
        }

        if ($limit === null) {
            return $this->toMessages($query->orderBy('id')->get());
        }

        // 取最近 N 条再翻转，避免把整段历史都读进内存
        return array_reverse($this->toMessages($query->orderBy('id', 'desc')->limit($limit)->get()));
    }

    public function append(string $threadId, Message $message): void
    {
        try {
            $this->rawQuery()->insert([
                'agent' => $this->agent,
                'thread_id' => $threadId,
                'message_id' => $message->getId(),
                'role' => (string) $message->getRole(),
                'payload' => json_encode($message->jsonSerialize(), JSON_THROW_ON_ERROR),
                'archived' => 0,
                'created_at' => time(),
            ]);
        } catch (Throwable $e) {
            // 唯一键冲突说明这条消息已经写入过，保持幂等语义
            if ($this->exists($threadId, $message->getId())) {
                return;
            }

            throw $e;
        }
    }

    public function archive(string $threadId, int $count): void
    {
        if ($count <= 0) {
            return;
        }

        $rows = $this->query()
            ->field('id')
            ->where('thread_id', $threadId)
            ->where('archived', 0)
            ->orderBy('id')
            ->limit($count)
            ->get();

        $ids = [];

        foreach ($rows->all() as $row) {
            if (is_array($row) && isset($row['id'])) {
                $ids[] = $row['id'];
            }
        }

        if ($ids === []) {
            return;
        }

        $this->query()->whereIn('id', $ids)->update(['archived' => 1]);
    }

    public function clear(string $threadId): void
    {
        $this->query()->where('thread_id', $threadId)->delete();
    }

    public function usage(string $threadId): array
    {
        $connection = $this->db->connection($this->connection);
        $type = strtolower((string) $connection->getConfig('type', ''));

        try {
            $select = $this->usageSelectFields($type);

            if ($select !== null) {
                $sql = sprintf(
                    'SELECT COUNT(*) AS messages, %s FROM %s WHERE agent = ? AND thread_id = ?',
                    implode(', ', $select),
                    $this->table
                );
                $rows = $connection->query($sql, [$this->agent, $threadId])->getResultSet();

                if (isset($rows[0]) && is_array($rows[0])) {
                    return $this->normalizeUsage($rows[0]);
                }
            }
        } catch (Throwable) {
            // 驱动不支持 JSON 函数或配置未知时退回分块扫描 payload，不影响统计结果
        }

        return $this->usageByChunks($threadId);
    }

    /**
     * @return null|array<int, string>
     */
    protected function usageSelectFields(string $type): ?array
    {
        $fields = ['input_tokens', 'output_tokens', 'cached_input_tokens', 'reasoning_tokens'];
        $select = [];

        if ($type === 'sqlite') {
            foreach ($fields as $field) {
                $select[] = sprintf(
                    "COALESCE(SUM(CAST(json_extract(payload, '$.usage.%s') AS INTEGER)), 0) AS %s",
                    $field,
                    $field
                );
            }

            return $select;
        }

        if (in_array($type, ['mysql', 'mariadb'], true)) {
            foreach ($fields as $field) {
                $select[] = sprintf(
                    "COALESCE(SUM(CAST(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.usage.%s')) AS SIGNED)), 0) AS %s",
                    $field,
                    $field
                );
            }

            return $select;
        }

        if (in_array($type, ['pgsql', 'postgres', 'postgresql'], true)) {
            foreach ($fields as $field) {
                $select[] = sprintf(
                    "COALESCE(SUM(COALESCE((payload::jsonb -> 'usage' ->> '%s')::bigint, 0)), 0) AS %s",
                    $field,
                    $field
                );
            }

            return $select;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{input: int, output: int, cached: int, reasoning: int, total: int, messages: int}
     */
    protected function normalizeUsage(array $row): array
    {
        $input = (int) ($row['input_tokens'] ?? 0);
        $output = (int) ($row['output_tokens'] ?? 0);

        return [
            'input' => $input,
            'output' => $output,
            'cached' => (int) ($row['cached_input_tokens'] ?? 0),
            'reasoning' => (int) ($row['reasoning_tokens'] ?? 0),
            'total' => $input + $output,
            'messages' => (int) ($row['messages'] ?? 0),
        ];
    }

    /**
     * 分块读取 payload 累加，避免一次性加载全部历史消息对象.
     *
     * @return array{input: int, output: int, cached: int, reasoning: int, total: int, messages: int}
     */
    protected function usageByChunks(string $threadId): array
    {
        $usage = ['input' => 0, 'output' => 0, 'cached' => 0, 'reasoning' => 0, 'total' => 0, 'messages' => 0];
        $lastId = 0;

        do {
            $query = $this->query()
                ->field('id')
                ->field('payload')
                ->where('thread_id', $threadId)
                ->orderBy('id')
                ->limit(500);

            if ($lastId > 0) {
                $query->where('id', '>', $lastId);
            }

            $items = $query->get()->all();

            foreach ($items as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $lastId = max($lastId, (int) ($row['id'] ?? $lastId));
                ++$usage['messages'];

                $payload = $row['payload'] ?? null;
                $data = is_string($payload) ? json_decode($payload, true) : $payload;

                if (! is_array($data) || ! is_array($data['usage'] ?? null)) {
                    continue;
                }

                $item = $data['usage'];
                $usage['input'] += (int) ($item['input_tokens'] ?? 0);
                $usage['output'] += (int) ($item['output_tokens'] ?? 0);
                $usage['cached'] += (int) ($item['cached_input_tokens'] ?? 0);
                $usage['reasoning'] += (int) ($item['reasoning_tokens'] ?? 0);
            }
        } while (count($items) === 500);

        $usage['total'] = $usage['input'] + $usage['output'];

        return $usage;
    }

    protected function exists(string $threadId, string $messageId): bool
    {
        return $this->query()
            ->where('thread_id', $threadId)
            ->where('message_id', $messageId)
            ->count() > 0;
    }

    protected function query(): Query
    {
        return $this->rawQuery()->where('agent', $this->agent);
    }

    /**
     * 不带 Agent 过滤的查询，插入时使用.
     */
    protected function rawQuery(): Query
    {
        /** @var Query $query */
        $query = $this->db->newQuery($this->db->connection($this->connection));

        return $query->table($this->table);
    }

    /**
     * @return array<Message>
     */
    protected function toMessages(mixed $rows): array
    {
        $items = $rows instanceof CollectionInterface ? $rows->all() : (array) $rows;
        $deserializer = new MessageDeserializer();
        $messages = [];

        foreach ($items as $row) {
            if (! is_array($row)) {
                continue;
            }

            $payload = $row['payload'] ?? null;
            $data = is_string($payload) ? json_decode($payload, true) : $payload;

            if (is_array($data)) {
                $messages[] = $deserializer->deserialize($data);
            }
        }

        return $messages;
    }
}
