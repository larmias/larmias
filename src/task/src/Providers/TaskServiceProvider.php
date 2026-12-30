<?php

declare(strict_types=1);

namespace Larmias\Task\Providers;

use Larmias\Contracts\Coroutine\ChannelFactoryInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TaskExecutorInterface as BaseTaskExecutorInterface;
use Larmias\Framework\ServiceProvider;
use Larmias\SharedMemory\Contracts\CommandExecutorInterface;
use Larmias\Task\Client\SyncWait;
use Larmias\Task\Command\TaskCommand;
use Larmias\Task\Contracts\TaskExecutorInterface;
use Larmias\Task\TaskExecutor;
use Throwable;

class TaskServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->container->bindIf([
            BaseTaskExecutorInterface::class => TaskExecutor::class,
            TaskExecutorInterface::class => TaskExecutor::class,
        ]);

        $this->container->bindIf(SyncWait::class, function (): SyncWait {
            $timeout = (float) $this->config->get('task.sync_timeout', 10);
            if ($timeout <= 0) {
                $timeout = 10.0;
            }

            return new SyncWait(
                $this->container->get(CoroutineInterface::class),
                $this->container->get(ChannelFactoryInterface::class),
                $timeout,
            );
        });
    }

    /**
     * @throws Throwable
     */
    public function boot(): void
    {
        if ($this->app !== null) {
            $this->publishes(static::class, [
                __DIR__ . '/../../publish/task.php' => $this->app->getConfigPath() . DIRECTORY_SEPARATOR . 'task.php',
            ]);
        }

        /** @var CommandExecutorInterface $executor */
        $executor = $this->container->get(CommandExecutorInterface::class);
        $executor->addCommand(TaskCommand::COMMAND_NAME, TaskCommand::class);
    }
}
