<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Memory;

use Closure;
use Larmias\Contracts\Cache\AtomicStringStoreInterface;
use Larmias\Contracts\CacheInterface;
use NeuronAI\Chat\History\MessageStoreInterface;
use NeuronAI\Chat\History\PaginatesMessages;
use NeuronAI\Chat\Messages\Message;
use NeuronAI\Chat\Messages\MessageDeserializer;

class CacheMessageStore implements MessageStoreInterface
{
    use PaginatesMessages;

    public const DEFAULT_PREFIX = 'ai:chat:';

    public const DEFAULT_TTL = 604800;

    protected string $prefix;

    protected int $ttl;

    protected string $agent;

    private AtomicStringStoreInterface $atomic;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(CacheInterface $cache, array $config = [])
    {
        $this->atomic = AtomicStore::from($cache);
        $this->prefix = $config['prefix'] ?? self::DEFAULT_PREFIX;
        $this->ttl = (int) ($config['ttl'] ?? self::DEFAULT_TTL);
        $this->agent = (string) ($config['agent'] ?? '');
    }

    public function loadActive(string $threadId): array
    {
        return $this->messages($threadId, true);
    }

    public function loadAll(string $threadId, ?int $limit = null, ?string $before = null): array
    {
        return $this->paginate($this->messages($threadId, false), $limit, $before);
    }

    public function append(string $threadId, Message $message): void
    {
        $id = $message->getId();
        $payload = $message->jsonSerialize();
        $this->update($threadId, function (array &$state) use ($id, $payload): void {
            $state['entries'][$id] ??= [
                'expires' => $this->ttl === 0 ? 0 : time() + $this->ttl,
                'archived' => false,
                'data' => $payload,
            ];
        });
    }

    public function archive(string $threadId, int $count): void
    {
        if ($count <= 0) {
            return;
        }
        $this->update($threadId, static function (array &$state) use ($count): void {
            foreach ($state['entries'] as &$entry) {
                if (! $entry['archived']) {
                    $entry['archived'] = true;
                    if (--$count === 0) {
                        break;
                    }
                }
            }
        });
    }

    public function clear(string $threadId): void
    {
        $this->update($threadId, static function (array &$state): void {
            $state = ['generation' => bin2hex(random_bytes(12)), 'entries' => []];
        });
    }

    /**
     * @return array<int, Message>
     */
    private function messages(string $threadId, bool $active): array
    {
        $raw = $this->atomic->readAtomic($this->key($threadId));
        $state = $this->decode($raw);
        $deserializer = new MessageDeserializer();
        $messages = [];
        foreach ($state['entries'] as $entry) {
            if (! $active || ! $entry['archived']) {
                $messages[] = $deserializer->deserialize($entry['data']);
            }
        }
        return $messages;
    }

    private function update(string $threadId, Closure $mutation): void
    {
        $key = $this->key($threadId);
        $generation = null;
        do {
            $raw = $this->atomic->readAtomic($key);
            $state = $this->decode($raw);
            $generation ??= $state['generation'];
            if ($generation !== $state['generation']) {
                return; // A concurrent clear invalidated this write.
            }
            $before = $state;
            $mutation($state);
            if ($before === $state) {
                return;
            }
            $replacement = json_encode($state, JSON_THROW_ON_ERROR);
            $ttl = $this->retention($state['entries']);
        } while (! $this->atomic->compareAndSwap($key, $raw, $replacement, $ttl));
    }

    /**
     * @param array<string, array{expires: int, archived: bool, data: array<string, mixed>}> $entries
     */
    private function retention(array $entries): int
    {
        $expires = array_column($entries, 'expires');
        if ($this->ttl === 0 || in_array(0, $expires, true)) {
            return 0;
        }
        return $expires ? max($this->ttl, max($expires) - time()) : $this->ttl;
    }

    /**
     * 会话按 Agent 隔离：同一个线程标识在不同 Agent 下互不可见.
     */
    private function key(string $threadId): string
    {
        return $this->prefix . ($this->agent === '' ? '' : $this->agent . ':') . md5($threadId);
    }

    /**
     * @return array{generation: string, entries: array<string, array{expires: int, archived: bool, data: array<string, mixed>}>}
     */
    private function decode(?string $raw): array
    {
        if ($raw === null) {
            return ['generation' => '', 'entries' => []];
        }
        $state = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $now = time();
        foreach ($state['entries'] as $id => $entry) {
            // 只有归档消息按写入时间过期；活跃消息是当前上下文，随缓存键的空闲时间一起过期
            if (! empty($entry['archived']) && $entry['expires'] !== 0 && $entry['expires'] <= $now) {
                unset($state['entries'][$id]);
            }
        }
        return $state;
    }
}
