<?php

declare(strict_types=1);

namespace Larmias\Cache;

use Larmias\Cache\Contracts\CacheDriverInterface;
use Larmias\Cache\Contracts\CacheManagerInterface;
use Larmias\Contracts\CacheInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

class CacheManager implements CacheManagerInterface
{
    /**
     * @var CacheInterface[]
     */
    protected array $drivers = [];

    /**
     * @param ContainerInterface $container
     * @param ConfigInterface $config
     * @param EventDispatcherInterface $eventDispatcher
     */
    public function __construct(
        protected ContainerInterface       $container,
        protected ConfigInterface          $config,
        protected EventDispatcherInterface $eventDispatcher,
    )
    {
    }

    /**
     * 获取存储驱动
     * @param string|null $name
     * @return CacheInterface
     */
    public function get(?string $name = null): CacheInterface
    {
        $name = $name ?: $this->getConfig('default');
        if (isset($this->drivers[$name])) {
            return $this->drivers[$name];
        }
        $driverConfig = $this->getConfig('stores.' . $name);
        if (!is_array($driverConfig) || !isset($driverConfig['driver'])) {
            throw new \InvalidArgumentException(sprintf('Cache store [%s] is not configured.', $name));
        }
        return $this->drivers[$name] = $this->resolve($name, $driverConfig);
    }

    /**
     * @param string $name
     * @param array $driverConfig
     * @return CacheInterface
     */
    public function resolve(string $name, array $driverConfig = []): CacheInterface
    {
        /** @var CacheDriverInterface $driver */
        $driver = $this->container->make($driverConfig['driver'], ['config' => $driverConfig], true);
        return new Cache($driver, $name, $this->eventDispatcher);
    }

    /**
     * 获取配置.
     * @param string|null $name
     * @param mixed $default
     * @return mixed
     */
    public function getConfig(?string $name = null, mixed $default = null): mixed
    {
        if ($name === null) {
            return $this->config->get('cache');
        }
        return $this->config->get('cache.' . $name, $default);
    }
}