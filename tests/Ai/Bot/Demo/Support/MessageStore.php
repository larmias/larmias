<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot\Demo\Support;

use function array_merge;
use function array_slice;
use function count;
use function microtime;

/**
 * 控制台消息缓冲。
 *
 * 只保留最近 500 条，进程重启即清空；seq 自增，前端用它做去重与回复定位。
 */
final class MessageStore
{
    private const LIMIT = 500;

    /** @var list<array<string, mixed>> */
    private array $messages = [];

    private int $seq = 0;

    /**
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    public function append(array $record): array
    {
        $record = array_merge([
            'id' => '',
            'kind' => 'message',
            'direction' => 'in',
            'type' => 'text',
            'content' => '',
            'chat_id' => '',
            'chat_type' => '',
            'user_id' => '',
            'req_id' => '',
            'time' => microtime(true),
            'media' => null,
        ], $record);

        $record['seq'] = ++$this->seq;

        $this->messages[] = $record;

        if (count($this->messages) > self::LIMIT) {
            $this->messages = array_slice($this->messages, -self::LIMIT);
        }

        return $record;
    }

    /**
     * 按 seq 局部更新一条记录，用于媒体文件下载完成后回填。
     *
     * @param array<string, mixed> $patch
     * @return null|array<string, mixed>
     */
    public function update(int $seq, array $patch): ?array
    {
        foreach ($this->messages as $index => $record) {
            if (($record['seq'] ?? 0) !== $seq) {
                continue;
            }

            $this->messages[$index] = array_merge($record, $patch);

            return $this->messages[$index];
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->messages;
    }

    public function clear(): void
    {
        $this->messages = [];
    }

    public function count(): int
    {
        return count($this->messages);
    }
}
