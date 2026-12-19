<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Persistence;

use Larmias\Ai\Agent\Memory\AtomicStore;
use Larmias\Contracts\Cache\AtomicStringStoreInterface;
use Larmias\Contracts\CacheInterface;
use NeuronAI\Workflow\Persistence\PersistenceInterface;
use UnexpectedValueException;

class CachePersistence implements PersistenceInterface
{
    protected AtomicStringStoreInterface $store;

    public function __construct(
        CacheInterface $cache,
        protected string $prefix = 'ai:flow:',
        protected int $ttl = 604800,
    ) {
        $this->store = AtomicStore::from($cache);
    }

    public function get(string $partition, string $key): ?string
    {
        $raw = $this->store->readAtomic($this->prefix . md5($partition));
        $records = $this->decode($raw);
        return $records[$key] ?? null;
    }

    public function initializeIfAbsent(string $partition, string $conditionKey, string $initialValue, array $records = []): bool
    {
        $records[$conditionKey] = $initialValue;
        return $this->commit($partition, $conditionKey, null, $records);
    }

    public function writeIfUnchanged(string $partition, string $conditionKey, string $expectedValue, array $records): bool
    {
        return $this->commit($partition, $conditionKey, $expectedValue, $records);
    }

    public function deleteIfUnchanged(string $partition, string $conditionKey, string $expectedValue): bool
    {
        return $this->commit($partition, $conditionKey, $expectedValue, null);
    }

    /**
     * @param null|array<string, string> $changes
     */
    private function commit(string $partition, string $conditionKey, ?string $expected, ?array $changes): bool
    {
        $key = $this->prefix . md5($partition);
        do {
            $raw = $this->store->readAtomic($key);
            $records = $this->decode($raw);
            if (($records[$conditionKey] ?? null) !== $expected) {
                return false;
            }
            $replacement = null;
            if ($changes !== null) {
                $records = array_replace($records, $changes);
                $replacement = json_encode(array_map('base64_encode', $records), JSON_THROW_ON_ERROR);
            }
        } while (! $this->store->compareAndSwap($key, $raw, $replacement, $this->ttl));
        return true;
    }

    /**
     * @return array<string, string>
     */
    private function decode(?string $raw): array
    {
        if ($raw === null) {
            return [];
        }
        $records = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($records)) {
            throw new UnexpectedValueException('Invalid workflow partition.');
        }
        foreach ($records as &$value) {
            $value = base64_decode($value, true);
            if ($value === false) {
                throw new UnexpectedValueException('Invalid workflow record encoding.');
            }
        }
        return $records;
    }
}
