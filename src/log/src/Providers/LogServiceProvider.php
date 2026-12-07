<?php

declare(strict_types=1);

namespace Larmias\Log\Providers;

use Larmias\Contracts\Logger\LoggerFactoryInterface;
use Larmias\Contracts\LoggerInterface;
use Larmias\Log\LoggerFactory;
use Psr\Log\LoggerInterface as PsrLoggerInterface;
use Larmias\Framework\ServiceProvider;
use Throwable;

class LogServiceProvider extends ServiceProvider
{
    /**
     * @return void
     */
    public function register(): void
    {
        $this->container->bindIf([
            LoggerFactoryInterface::class => LoggerFactory::class,
            LoggerInterface::class => fn(LoggerFactoryInterface $factory) => $factory->make(),
            PsrLoggerInterface::class => LoggerInterface::class,
        ]);
    }

    /**
     * @return void
     * @throws Throwable
     */
    public function boot(): void
    {
        $this->publishes(static::class, [
            __DIR__ . '/../../publish/logger.php' => $this->app->getConfigPath() . DIRECTORY_SEPARATOR . 'logger.php',
        ]);
    }
}