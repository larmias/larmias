<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Memory;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Contracts\Cache\AtomicStringStoreInterface;
use Larmias\Contracts\CacheInterface;

use function array_slice;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function max;
use function mb_substr;
use function min;
use function random_int;
use function sprintf;
use function time;
use function uasort;
use function usleep;

use const JSON_THROW_ON_ERROR;

/**
 * 基于缓存原子读写的会话索引。
 *
 * 单键保存全部线程，写入走比较并交换；标题只取首次出现的值，后续只更新活跃时间。
 */
class CacheThreadIndex implements ThreadIndexInterface
{
    public const DEFAULT_PREFIX = 'ai:threads:';

    public const DEFAULT_MAX = 200;

    public const DEFAULT_TITLE_LENGTH = 40;

    public const DEFAULT_MAX_RETRIES = 32;

    protected string $prefix;

    protected int $max;

    protected int $titleLength;

    protected int $maxRetries;

    protected int $ttl;

    protected string $agent;

    private AtomicStringStoreInterface $atomic;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(CacheInterface $cache, array $config = [])
    {
        $this->atomic = AtomicStore::from($cache);
        $this->prefix = (string) ($config['prefix'] ?? self::DEFAULT_PREFIX);
        $this->max = max(1, (int) ($config['max'] ?? self::DEFAULT_MAX));
        $this->titleLength = max(1, (int) ($config['title_length'] ?? self::DEFAULT_TITLE_LENGTH));
        $this->maxRetries = max(1, (int) ($config['max_retries'] ?? self::DEFAULT_MAX_RETRIES));
        $this->ttl = (int) ($config['ttl'] ?? 0);
        $this->agent = (string) ($config['agent'] ?? '');
    }

    public function touch(string $threadId, string $title = ''): void
    {
        $key = $this->key();
        $now = time();
        $attempt = 0;

        while (true) {
            $raw = $this->atomic->readAtomic($key);
            $threads = $this->decode($raw);
            $updated = $this->touched($threads, $threadId, $title, $now);

            // 没有变化也要写一次，否则活跃线程的索引键会随 TTL 过期而从列表里消失
            if ($updated === $threads && $this->ttl <= 0) {
                return;
            }

            if ($this->atomic->compareAndSwap($key, $raw, json_encode($updated, JSON_THROW_ON_ERROR), $this->ttl)) {
                return;
            }

            if (++$attempt >= $this->maxRetries) {
                throw new AiException(sprintf(
                    'Cache thread index [%s] could not be updated after %d attempts.',
                    $this->prefix,
                    $this->maxRetries
                ));
            }

            $this->backoff($attempt);
        }
    }

    public function forget(string $threadId): void
    {
        $key = $this->key();
        $attempt = 0;

        while (true) {
            $raw = $this->atomic->readAtomic($key);
            $threads = $this->decode($raw);

            if (! isset($threads[$threadId])) {
                return;
            }

            unset($threads[$threadId]);

            if ($this->atomic->compareAndSwap($key, $raw, json_encode($threads, JSON_THROW_ON_ERROR), $this->ttl)) {
                return;
            }

            if (++$attempt >= $this->maxRetries) {
                throw new AiException(sprintf(
                    'Cache thread index [%s] could not be removed after %d attempts.',
                    $this->prefix,
                    $this->maxRetries
                ));
            }

            $this->backoff($attempt);
        }
    }

    public function all(?int $limit = null): array
    {
        $threads = $this->decode($this->atomic->readAtomic($this->key()));

        uasort($threads, static fn (array $a, array $b): int => $b['updated_at'] <=> $a['updated_at']);

        if ($limit !== null) {
            $threads = array_slice($threads, 0, max(0, $limit), true);
        }

        $items = [];

        foreach ($threads as $id => $entry) {
            $items[] = ['id' => (string) $id, 'title' => $entry['title'], 'updated_at' => $entry['updated_at']];
        }

        return $items;
    }

    /**
     * CAS 冲突后的短随机退避，避免多个 worker 同步重试.
     */
    protected function backoff(int $attempt): void
    {
        usleep(random_int(0, min(2000, $attempt * 100)));
    }

    /**
     * 写入一次活跃记录，超过上限时保留最近活跃的若干条.
     * @param array<string, array{title: string, created_at: int, updated_at: int}> $threads
     * @return array<string, array{title: string, created_at: int, updated_at: int}>
     */
    protected function touched(array $threads, string $threadId, string $title, int $now): array
    {
        $entry = $threads[$threadId] ?? ['title' => '', 'created_at' => $now, 'updated_at' => $now];

        if ($entry['title'] === '' && $title !== '') {
            $entry['title'] = mb_substr($title, 0, $this->titleLength);
        }

        $entry['updated_at'] = $now;
        $threads[$threadId] = $entry;

        uasort($threads, static fn (array $a, array $b): int => $b['updated_at'] <=> $a['updated_at']);

        return array_slice($threads, 0, $this->max, true);
    }

    /**
     * @return array<string, array{title: string, created_at: int, updated_at: int}>
     */
    protected function decode(?string $raw): array
    {
        if ($raw === null) {
            return [];
        }

        $data = json_decode($raw, true);

        if (! is_array($data)) {
            return [];
        }

        $threads = [];

        foreach ($data as $id => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            // 数字型线程 ID 经 JSON 往返会变成整型键，统一转回字符串
            $threads[(string) $id] = [
                'title' => is_string($entry['title'] ?? null) ? $entry['title'] : '',
                'created_at' => is_int($entry['created_at'] ?? null) ? $entry['created_at'] : 0,
                'updated_at' => is_int($entry['updated_at'] ?? null) ? $entry['updated_at'] : 0,
            ];
        }

        return $threads;
    }

    /**
     * 会话列表按 Agent 隔离，不同 Agent 不会看到彼此的线程.
     */
    protected function key(): string
    {
        return $this->prefix . ($this->agent === '' ? '' : $this->agent . ':') . 'index';
    }
}
