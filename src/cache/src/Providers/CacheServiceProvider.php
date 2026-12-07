<?php

declare(strict_types=1);

namespace Larmias\Cache\Providers;

use Larmias\Cache\CacheManager;
use Larmias\Cache\Contracts\CacheManagerInterface;
use Larmias\Contracts\Cache\CacheTagInterface;
use Larmias\Contracts\CacheInterface;
use Larmias\Contracts\ContainerInterface;
use Psr\SimpleCache\CacheInterface as PsrCacheInterface;
use Larmias\Framework\ServiceProvider;
use Throwable;

class CacheServiceProvider extends ServiceProvider
{
    /**
     * @return void
     */
    public function register(): void
    {
        $this->container->bindIf([
            CacheManagerInterface::class => CacheManager::class,
            CacheInterface::class => fn(ContainerInterface $container) => $container->get(CacheManagerInterface::class)->get(),
            CacheTagInterface::class => CacheInterface::class,
            PsrCacheInterface::class => CacheInterface::class,
        ]);
    }

    /**
     * @return void
     * @throws Throwable
     */
    public function boot(): void
    {
        $this->publishes(static::class, [
            __DIR__ . '/../../publish/cache.php' => $this->app->getConfigPath() . DIRECTORY_SEPARATOR . 'cache.php',
        ]);
    }
}