<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Memory;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Cache\Contracts\CacheManagerInterface;
use Larmias\Contracts\CacheInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Database\Contracts\DbManagerInterface;
use NeuronAI\Chat\History\InMemoryMessageStore;
use NeuronAI\Chat\History\MessageStoreInterface;

use function class_exists;
use function sprintf;

/**
 * 依据配置创建会话存储。
 */
class StoreFactory
{
    public function __construct(protected ContainerInterface $container, protected ConfigInterface $config)
    {
    }

    /**
     * @param string $agent 会话按 Agent 隔离，传入后同一个线程标识在不同 Agent 下互不可见
     */
    public function make(?string $name = null, string $agent = ''): MessageStoreInterface
    {
        $name = $name ?: (string) $this->config->get('ai.memory.default', 'memory');
        $config = (array) $this->config->get('ai.memory.stores.' . $name, []);

        if ($config === []) {
            throw new AiException(sprintf('AI memory store [%s] is not configured.', $name));
        }

        $config['agent'] = $agent;
        $driver = (string) ($config['driver'] ?? $name);

        if ($driver === 'memory' || $driver === InMemoryMessageStore::class) {
            return new InMemoryMessageStore();
        }

        if ($driver === 'cache' || $driver === CacheMessageStore::class) {
            return new CacheMessageStore($this->cache($config['store'] ?? null), $config);
        }

        if ($driver === 'database' || $driver === DatabaseMessageStore::class) {
            return new DatabaseMessageStore($this->db(), $config);
        }

        if (! class_exists($driver)) {
            throw new AiException(sprintf('AI memory store driver [%s] does not exist.', $driver));
        }

        $store = $this->container->make($driver, ['config' => $config]);

        if (! $store instanceof MessageStoreInterface) {
            throw new AiException(sprintf('AI memory store [%s] must implement %s.', $driver, MessageStoreInterface::class));
        }

        return $store;
    }

    /**
     * 依据会话存储创建线程索引；进程内存储或未启用索引时返回空实现.
     *
     * @param string $agent 索引按 Agent 隔离，不同 Agent 不会看到彼此的线程
     */
    public function index(?string $name = null, string $agent = ''): ThreadIndexInterface
    {
        $name = $name ?: (string) $this->config->get('ai.memory.default', 'memory');
        $config = (array) $this->config->get('ai.memory.stores.' . $name, []);

        if ($config === []) {
            throw new AiException(sprintf('AI memory store [%s] is not configured.', $name));
        }

        $driver = (string) ($config['driver'] ?? $name);
        $index = (array) ($config['index'] ?? []);
        $config['agent'] = $agent;

        if ($driver === 'cache' || $driver === CacheMessageStore::class) {
            if (! ($index['enabled'] ?? false)) {
                return new NullThreadIndex();
            }

            return new CacheThreadIndex($this->cache($config['store'] ?? null), $index + [
                'agent' => $agent,
                'ttl' => (int) ($config['ttl'] ?? CacheMessageStore::DEFAULT_TTL),
            ]);
        }

        if ($driver === 'database' || $driver === DatabaseMessageStore::class) {
            return new DatabaseThreadIndex($this->db(), $config);
        }

        return new NullThreadIndex();
    }

    public function cache(?string $name = null): CacheInterface
    {
        if ($name !== null && $name !== '') {
            if (! interface_exists(CacheManagerInterface::class) || (! $this->container->has(CacheManagerInterface::class) && ! $this->container->exists(CacheManagerInterface::class))) {
                throw new AiException(sprintf('Named cache [%s] requires a cache manager.', $name));
            }
            /** @var CacheManagerInterface $manager */
            $manager = $this->container->get(CacheManagerInterface::class);

            return $manager->get($name);
        }

        return $this->container->get(CacheInterface::class);
    }

    public function db(): DbManagerInterface
    {
        if (! interface_exists(DbManagerInterface::class) || (! $this->container->has(DbManagerInterface::class) && ! $this->container->exists(DbManagerInterface::class))) {
            throw new AiException('The database message store requires the larmias/database component.');
        }

        return $this->container->get(DbManagerInterface::class);
    }
}
