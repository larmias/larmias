<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Providers;

use Larmias\AsyncQueue\Commands\FlushFailedMessageCommand;
use Larmias\AsyncQueue\Commands\InfoCommand;
use Larmias\AsyncQueue\Commands\QueueWork;
use Larmias\AsyncQueue\Commands\ReloadFailedMessageCommand;
use Larmias\AsyncQueue\Contracts\QueueInterface;
use Larmias\Framework\ServiceProvider;
use Larmias\AsyncQueue\Queue;
use Throwable;

class QueueServiceProvider extends ServiceProvider
{
    /**
     * @return void
     */
    public function register(): void
    {
        $this->container->bindIf([
            QueueInterface::class => Queue::class,
        ]);

        $this->serviceDiscover?->commands([
            QueueWork::class,
            InfoCommand::class,
            FlushFailedMessageCommand::class,
            ReloadFailedMessageCommand::class,
        ]);
    }

    /**
     * @return void
     * @throws Throwable
     */
    public function boot(): void
    {
        $this->publishes(static::class, [
            __DIR__ . '/../../publish/async_queue.php' => $this->app->getConfigPath() . DIRECTORY_SEPARATOR . 'async_queue.php',
        ]);
    }
}