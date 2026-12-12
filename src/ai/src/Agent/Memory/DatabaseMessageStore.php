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
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function time;

use const JSON_THROW_ON_ERROR;

/**
 * 基于数据库的会话存储，适合需要审计、按线程查询或多机部署的场景。
 *
 * 消息顺序直接使用自增主键，不再维护额外序号；唯一键保证追加幂等。
 */
class DatabaseMessageStore implements MessageStoreInterface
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
