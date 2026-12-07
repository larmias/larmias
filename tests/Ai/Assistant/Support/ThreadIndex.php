<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Support;

use Larmias\Contracts\CacheInterface;

use function array_slice;
use function is_array;
use function mb_substr;
use function time;
use function uasort;

/**
 * 聊天会话索引：记录出现过的 thread、标题与最近活跃时间。
 *
 * 会话消息本身由 CacheMessageStore 存储；索引只负责让界面能列出历史会话。
 * 索引与消息共用同一个文件缓存，因此重启服务后依然可以找回会话。
 */
final class ThreadIndex
{
    public const KEY = 'ai:assistant:threads:index';

    /**
     * 最多保留多少个会话条目，避免演示用例无限增长。
     */
    public const MAX_THREADS = 100;

    public function __construct(protected CacheInterface $cache)
    {
    }

    /**
     * 记录或更新一个会话，首次出现时用第一条用户消息作为标题。
     */
    public function touch(string $thread, string $title = ''): void
    {
        $threads = $this->read();
        $now = time();
        $entry = $threads[$thread] ?? ['title' => '', 'created_at' => $now, 'updated_at' => $now];

        if ($entry['title'] === '' && $title !== '') {
            $entry['title'] = mb_substr($title, 0, 40);
        }

        $entry['updated_at'] = $now;
        $threads[$thread] = $entry;

        // 只保留最近活跃的 N 个会话
        uasort($threads, static fn (array $a, array $b): int => $b['updated_at'] <=> $a['updated_at']);

        $this->write(array_slice($threads, 0, self::MAX_THREADS, true));
    }

    /**
     * 从索引中移除会话。
     */
    public function forget(string $thread): void
    {
        $threads = $this->read();

        if (!isset($threads[$thread])) {
            return;
        }

        unset($threads[$thread]);
        $this->write($threads);
    }

    /**
     * 按最近活跃时间倒序返回全部会话。
     *
     * @return array<string, array{title: string, created_at: int, updated_at: int}>
     */
    public function all(): array
    {
        $threads = $this->read();

        uasort($threads, static fn (array $a, array $b): int => $b['updated_at'] <=> $a['updated_at']);

        return $threads;
    }

    /**
     * @return array<string, array{title: string, created_at: int, updated_at: int}>
     */
    protected function read(): array
    {
        $threads = $this->cache->get(self::KEY, []);

        if (!is_array($threads)) {
            return [];
        }

        return $threads;
    }

    /**
     * @param array<string, array{title: string, created_at: int, updated_at: int}> $threads
     */
    protected function write(array $threads): void
    {
        $this->cache->set(self::KEY, $threads);
    }
}
