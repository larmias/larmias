<?php

declare(strict_types=1);

namespace Larmias\Ai\Agent\Persistence;

use Larmias\Ai\Exceptions\AiException;
use Larmias\Cache\Contracts\CacheManagerInterface;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\CacheInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use NeuronAI\Workflow\Persistence\FilePersistence;
use NeuronAI\Workflow\Persistence\InMemoryPersistence;
use NeuronAI\Workflow\Persistence\PersistenceInterface;

use function class_exists;
use function rtrim;
use function sprintf;
use function sys_get_temp_dir;

/**
 * 依据配置创建运行状态存储。
 */
class PersistenceFactory
{
    public function __construct(protected ContainerInterface $container, protected ConfigInterface $config)
    {
    }

    public function make(?string $name = null): PersistenceInterface
    {
        $name = $name ?: (string) $this->config->get('ai.workflow.persistence', 'cache');
        $config = (array) $this->config->get('ai.workflow.stores.' . $name, []);

        if ($config === []) {
            throw new AiException(sprintf('AI workflow persistence [%s] is not configured.', $name));
        }

        $driver = (string) ($config['driver'] ?? $name);

        if ($driver === 'memory' || $driver === InMemoryPersistence::class) {
            return new InMemoryPersistence();
        }

        if ($driver === 'cache' || $driver === CachePersistence::class) {
            return new CachePersistence(
                $this->cache($config['store'] ?? null),
                (string) ($config['prefix'] ?? 'ai:flow:'),
                (int) ($config['ttl'] ?? 604800)
            );
        }

        if ($driver === 'file' || $driver === FilePersistence::class) {
            return new FilePersistence((string) ($config['directory'] ?? $this->runtimePath()));
        }

        if (! class_exists($driver)) {
            throw new AiException(sprintf('AI workflow persistence driver [%s] does not exist.', $driver));
        }

        $persistence = $this->container->make($driver, ['config' => $config]);

        if (! $persistence instanceof PersistenceInterface) {
            throw new AiException(sprintf('AI workflow persistence [%s] must implement %s.', $driver, PersistenceInterface::class));
        }

        return $persistence;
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

    protected function runtimePath(): string
    {
        $path = sys_get_temp_dir();

        if ($this->container->has(ApplicationInterface::class)) {
            $path = $this->container->get(ApplicationInterface::class)->getRuntimePath() ?: $path;
        }

        return rtrim($path, '/\\') . '/ai/flow';
    }
}
