<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Providers;

use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\ServiceProviderInterface;
use Larmias\Contracts\VendorPublishInterface;
use Larmias\SharedMemory\Auth;
use Larmias\SharedMemory\CommandExecutor;
use Larmias\SharedMemory\Contracts\AuthInterface;
use Larmias\SharedMemory\Contracts\CommandExecutorInterface;
use Larmias\SharedMemory\Contracts\LockerInterface;
use Larmias\SharedMemory\Contracts\LoggerInterface;
use Larmias\SharedMemory\Locker;
use Larmias\SharedMemory\Logger;
use Throwable;

class SharedMemoryServiceProvider implements ServiceProviderInterface
{
    /**
     * @param ContainerInterface $container
     */
    public function __construct(protected ContainerInterface $container)
    {
    }

    /**
     * @return void
     */
    public function register(): void
    {
        $this->container->bindIf([
            CommandExecutorInterface::class => CommandExecutor::class,
            AuthInterface::class => Auth::class,
            LoggerInterface::class => Logger::class,
            LockerInterface::class => Locker::class,
        ]);
    }

    /**
     * @return void
     * @throws Throwable
     */
    public function boot(): void
    {
        if (!$this->container->has(ApplicationInterface::class) || !$this->container->has(VendorPublishInterface::class)) {
            return;
        }

        /** @var ApplicationInterface $app */
        $app = $this->container->get(ApplicationInterface::class);
        /** @var VendorPublishInterface $publisher */
        $publisher = $this->container->get(VendorPublishInterface::class);
        $publisher->publishes(static::class, [
            __DIR__ . '/../../publish/shared_memory.php' => $app->getConfigPath() . DIRECTORY_SEPARATOR . 'shared_memory.php',
        ]);
    }
}